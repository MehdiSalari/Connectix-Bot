<?php

declare(strict_types=1);

namespace App\Services\Winback;

use App\Models\WinbackLog;
use App\Models\WinbackSent;
use App\Models\WinbackSetting;
use App\Services\Telegram\TicketButtonService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Admin-facing service for the win-back campaign (بازگشت مشتری).
 *
 * Mirrors the v8 WinbackService: target users whose latest successful
 * payment is older than `inactive_days`; never-purchasers are not a win-back
 * audience. The dedup cycle is the date of that user's last paid payment.
 *
 * Campaign state: startCampaign() queues one winback_logs row per eligible
 * chat with status QUEUED (the cron/bot does the actual sending later) and
 * claims the (chat_id, cycle_key) slot in winback_sent; stopCampaign()
 * cancels the QUEUED rows and releases their claims so a restart re-queues.
 */
class WinbackAdminService
{
    /** Exact v8 markers for a successful payment. */
    public const PAID_MARKERS = ['1', 'APPROVED'];

    private const PROGRESS_KEY = 'winback:queue:progress';

    private const STOP_KEY = 'winback:queue:stop';

    public static function getSettings(): array
    {
        $settings = WinbackSetting::query()->first();
        if (! $settings) {
            $settings = WinbackSetting::create([
                'is_active' => false,
                'inactive_days' => 30,
                'message_text' => "سلام {name} 👋\nمدتیه سراغی ازت نگرفتیم! دلمون براتون تنگ شده 🌹\nهمین الان با یک تخفیف ویژه برگرد و دوباره سرویس بگیر.",
                'coupon_code' => '',
                'cron_secret' => bin2hex(random_bytes(16)),
            ]);
        }

        return $settings->toArray();
    }

    public static function saveSettings(array $data): bool
    {
        $settings = WinbackSetting::query()->first();
        if (! $settings) {
            $settings = new WinbackSetting;
            $settings->cron_secret = bin2hex(random_bytes(16));
        }

        $settings->is_active = ! empty($data['is_active']);
        $settings->inactive_days = max(1, (int) ($data['inactive_days'] ?? 30));
        $settings->message_text = (string) ($data['message_text'] ?? '');
        $settings->coupon_code = trim((string) ($data['coupon_code'] ?? ''));
        $settings->updated_at = now();

        return $settings->save();
    }

    /**
     * The SQL predicate identifying a successful v8 payment.
     */
    private static function buyerCondition(string $alias = 'payments'): string
    {
        $markers = implode(',', array_map(
            static fn (string $m): string => "'".$m."'",
            self::PAID_MARKERS
        ));

        return "{$alias}.is_paid IN ({$markers})";
    }

    /**
     * Past-paying users whose last successful payment is older than
     * $inactiveDays and whose last-payment cycle has not been sent.
     *
     * @return array<int, object>
     */
    public static function getEligibleUsers(int $inactiveDays, ?int $limit = null): array
    {
        $cutoff = now('Asia/Tehran')->subDays($inactiveDays)->format('Y-m-d H:i:s');
        $buyer = self::buyerCondition('p');

        $sql = "
            SELECT u.chat_id, u.name, p.last_paid_at
            FROM users u
            INNER JOIN (
                SELECT p.chat_id, MAX(p.created_at) AS last_paid_at
                FROM payments p
                WHERE {$buyer}
                GROUP BY p.chat_id
            ) p ON p.chat_id = u.chat_id
            WHERE COALESCE(u.is_blocked, 0) = 0
              AND u.chat_id IS NOT NULL
              AND u.chat_id <> ''
              AND p.last_paid_at < :cutoff
              AND NOT EXISTS (
                  SELECT 1 FROM clients c
                  WHERE (c.chat_id = u.chat_id OR c.user_id = u.id)
                    AND COALESCE(c.is_deleted, 0) = 0
                    AND c.plan_status IN ('active', 'queued')
              )
              AND NOT EXISTS (
                  SELECT 1 FROM winback_sent w
                  WHERE w.chat_id = u.chat_id AND w.cycle_key = DATE(p.last_paid_at)
              )
            ORDER BY p.last_paid_at ASC
        ";

        $bindings = [
            'cutoff' => $cutoff,
        ];

        if ($limit !== null) {
            $sql .= ' LIMIT '.(int) $limit;
        }

        try {
            return DB::select($sql, $bindings);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function countEligibleUsers(int $inactiveDays): int
    {
        return count(self::getEligibleUsers($inactiveDays));
    }

    /** Discover and durably queue newly eligible recipients for automatic runs. */
    public static function discoverEligibleRecipients(?int $limit = 200): int
    {
        $lock = Cache::lock('winback:queue:discover', 3600);
        if (! $lock->get()) {
            return 0;
        }

        try {
            $settings = self::getSettings();
            if (! (bool) ($settings['is_active'] ?? false)) {
                return 0;
            }

            $recipients = self::getEligibleUsers((int) ($settings['inactive_days'] ?? 30), $limit);
            $queued = 0;

            DB::transaction(function () use ($recipients, $settings, &$queued): void {
                foreach ($recipients as $row) {
                    $cycle = self::cycleKey((string) $row->last_paid_at);
                    $claim = WinbackSent::query()->firstOrCreate(
                        ['chat_id' => $row->chat_id, 'cycle_key' => $cycle],
                        ['created_at' => now()],
                    );
                    if (! $claim->wasRecentlyCreated) {
                        continue;
                    }

                    $log = WinbackLog::query()->create([
                        'chat_id' => $row->chat_id,
                        'message' => str_replace(
                            ['{name}', '{نام}'],
                            e((string) ($row->name ?: 'دوست عزیز')),
                            (string) ($settings['message_text'] ?? ''),
                        ),
                        'coupon_code' => ($settings['coupon_code'] ?? '') ?: null,
                        'status' => 'QUEUED',
                        'cycle_key' => $cycle,
                        'created_at' => now(),
                    ]);
                    $claim->update(['winback_log_id' => $log->id]);
                    $queued++;
                }
            });

            return $queued;
        } finally {
            $lock->release();
        }
    }

    /** Scheduled automatic campaign: discover first, then drain the durable queue. */
    public static function runAutomaticCampaign(callable $sender, int $limit = 200): array
    {
        if (! (bool) (self::getSettings()['is_active'] ?? false)) {
            return ['discovered' => 0, 'sent' => 0, 'failed' => 0, 'total' => 0];
        }

        $discovered = self::discoverEligibleRecipients($limit);
        $result = self::processQueued($sender, $limit);

        return ['discovered' => $discovered] + $result;
    }

    /**
     * Queue the campaign: one winback_logs row per eligible chat with status
     * QUEUED. The sender (cron/bot) picks them up later.
     *
     * @return array{success: bool, status: string, total: int, queued: int, message: string}
     */
    public static function startCampaign(?int $adminId = null, ?int $limitPerRun = null): array
    {
        $settings = self::getSettings();
        $inactiveDays = (int) $settings['inactive_days'];

        $recipients = self::getEligibleUsers($inactiveDays, $limitPerRun);
        $totalUsers = count($recipients);

        if ($totalUsers === 0) {
            return [
                'success' => true,
                'status' => 'COMPLETED',
                'total' => 0,
                'queued' => 0,
                'message' => 'در حال حاضر مشتری واجد شرایطی برای این کمپین یافت نشد',
            ];
        }

        $queuedCount = 0;
        DB::transaction(function () use ($recipients, $settings, &$queuedCount): void {
            foreach ($recipients as $row) {
                $cycle = self::cycleKey((string) $row->last_paid_at);
                $claim = WinbackSent::query()->firstOrCreate(
                    ['chat_id' => $row->chat_id, 'cycle_key' => $cycle],
                    ['created_at' => now()]
                );
                if (! $claim->wasRecentlyCreated) {
                    continue;
                }

                $log = WinbackLog::create([
                    'chat_id' => $row->chat_id,
                    'message' => str_replace(
                        ['{name}', '{نام}'],
                        e((string) ($row->name ?: 'دوست عزیز')),
                        (string) $settings['message_text'],
                    ),
                    'coupon_code' => $settings['coupon_code'] ?: null,
                    'status' => 'QUEUED',
                    'cycle_key' => $cycle,
                    'created_at' => now(),
                ]);
                $claim->update(['winback_log_id' => $log->id]);
                $queuedCount++;
            }
        });

        Cache::forget(self::STOP_KEY);
        Cache::put(self::PROGRESS_KEY, [
            'status' => $queuedCount > 0 ? 'QUEUED' : 'COMPLETED',
            'total' => $queuedCount,
            'current' => 0,
            'sent' => 0,
            'failed' => 0,
            'queued' => $queuedCount,
            'percentage' => 0,
            'started_at' => null,
            'finished_at' => $queuedCount > 0 ? null : now()->toIso8601String(),
        ], now()->addHours(2));

        if ($queuedCount === 0) {
            return [
                'success' => true,
                'status' => 'COMPLETED',
                'total' => $totalUsers,
                'queued' => 0,
                'message' => 'مشتری واجد شرایط جدیدی برای این چرخه وجود ندارد.',
            ];
        }

        return [
            'success' => true,
            'status' => 'QUEUED',
            'total' => $queuedCount,
            'queued' => $queuedCount,
            'message' => number_format($queuedCount).' پیام در صف ارسال قرار گرفت.',
        ];
    }

    /** Cancel every queued message and release the dedup claims they hold. */
    public static function stopCampaign(): int
    {
        Cache::put(self::STOP_KEY, true, now()->addHours(2));

        $cancelled = DB::transaction(function (): int {
            $inactiveDays = (int) (self::getSettings()['inactive_days'] ?? 30);
            $legacyCycle = self::cycleKey(now('Asia/Tehran')->subDays($inactiveDays)->format('Y-m-d H:i:s'));

            $queued = WinbackLog::query()->where('status', 'QUEUED')->get();

            foreach ($queued as $log) {
                WinbackSent::query()
                    ->where('chat_id', $log->chat_id)
                    ->where('cycle_key', $log->cycle_key ?: $legacyCycle)
                    ->delete();
            }

            return WinbackLog::query()
                ->where('status', 'QUEUED')
                ->update(['status' => 'CANCELLED']);
        });

        $progress = self::progress();
        $progress['queued'] = 0;
        $progress['status'] = $progress['status'] === 'RUNNING' ? 'STOPPING' : 'STOPPED';
        if ($progress['status'] === 'STOPPED') {
            $progress['finished_at'] = now()->toIso8601String();
        }
        Cache::put(self::PROGRESS_KEY, $progress, now()->addHours(2));

        return $cancelled;
    }

    /** Live state for the admin progress display. */
    public static function progress(): array
    {
        return Cache::get(self::PROGRESS_KEY, [
            'status' => 'IDLE',
            'total' => 0,
            'current' => 0,
            'sent' => 0,
            'failed' => 0,
            'queued' => self::getQueuedCount(),
            'percentage' => 0,
            'started_at' => null,
            'finished_at' => null,
        ]);
    }

    public static function getRecentLogs(int $limit = 10): array
    {
        return WinbackLog::query()
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get()
            ->toArray();
    }

    public static function getQueuedCount(): int
    {
        return WinbackLog::query()->where('status', 'QUEUED')->count();
    }

    /**
     * Hand every queued message to $sender as a plain array payload. No
     * Telegram call happens here: the caller injects the transport (the
     * cron/bot wires the real sender, tests wire a counter).
     *
     * @return array{sent: int, failed: int, total: int}
     */
    public static function processQueued(?callable $sender = null, ?int $limit = null): array
    {
        $lock = Cache::lock('winback:queue:process', 3600);
        if (! $lock->get()) {
            return ['sent' => 0, 'failed' => 0, 'total' => 0];
        }

        try {
            return self::processQueuedLocked($sender, $limit);
        } finally {
            $lock->release();
        }
    }

    /** @return array{sent: int, failed: int, total: int} */
    private static function processQueuedLocked(?callable $sender = null, ?int $limit = null): array
    {
        if (Cache::get(self::STOP_KEY, false)) {
            return ['sent' => 0, 'failed' => 0, 'total' => 0];
        }

        $totalQueued = WinbackLog::query()->where('status', 'QUEUED')->count();
        $queued = WinbackLog::query()
            ->where('status', 'QUEUED')
            ->orderBy('id')
            ->when($limit !== null, fn ($query) => $query->limit($limit))
            ->get();

        $sent = 0;
        $failed = 0;
        $progress = self::progress();
        if (! in_array($progress['status'] ?? 'IDLE', ['QUEUED', 'RUNNING', 'STOPPING'], true)) {
            $progress = ['total' => $totalQueued, 'current' => 0, 'sent' => 0, 'failed' => 0];
        }
        $progress['status'] = 'RUNNING';
        $progress['total'] = max((int) ($progress['total'] ?? 0), $totalQueued);
        $progress['started_at'] ??= now()->toIso8601String();
        $progress['finished_at'] = null;
        Cache::put(self::PROGRESS_KEY, $progress, now()->addHours(2));
        $ticketMarkup = app(TicketButtonService::class)->append(null);

        foreach ($queued as $log) {
            if (Cache::get(self::STOP_KEY, false)) {
                break;
            }

            // Claim this row before sending. A concurrent stop can cancel every
            // still-queued row while allowing the one in flight to finish.
            $claimed = WinbackLog::query()
                ->whereKey($log->id)
                ->where('status', 'QUEUED')
                ->update(['status' => 'SENDING']);
            if ($claimed !== 1) {
                continue;
            }

            $progress['current'] = (int) ($progress['current'] ?? 0) + 1;
            $progress['queued'] = max(0, $totalQueued - (int) $progress['current']);
            $progress['percentage'] = (int) round(((int) $progress['current'] / max(1, (int) $progress['total'])) * 100);
            Cache::put(self::PROGRESS_KEY, $progress, now()->addHours(2));

            $payload = [
                'chat_id' => $log->chat_id,
                // New queue rows are personalized at enqueue time; retain a
                // safe fallback for old rows created before cycle_key existed.
                'text' => str_replace(['{name}', '{نام}'], 'دوست عزیز', (string) $log->message),
            ];

            if ($ticketMarkup !== null && $ticketMarkup !== '') {
                $payload['reply_markup'] = $ticketMarkup;
            }

            if ($payload['text'] !== '' && $log->coupon_code) {
                $payload['text'] .= "\n\n🎁 کد تخفیف بازگشت شما: <code>".e((string) $log->coupon_code).'</code>';
            }

            $ok = false;
            if ($sender !== null) {
                try {
                    $ok = (bool) $sender($payload);
                } catch (\Throwable $e) {
                    $ok = false;
                }
            }

            WinbackLog::query()->whereKey($log->id)->where('status', 'SENDING')->update([
                'status' => $ok ? 'SENT' : 'FAILED',
            ]);

            if ($ok) {
                WinbackSent::query()->where('chat_id', $log->chat_id)
                    ->where('cycle_key', $log->cycle_key)
                    ->update(['sent_at' => now()]);
            } else {
                $inactiveDays = (int) (self::getSettings()['inactive_days'] ?? 30);
                WinbackSent::query()
                    ->where('chat_id', $log->chat_id)
                    ->where('cycle_key', $log->cycle_key ?: self::cycleKey(now('Asia/Tehran')->subDays($inactiveDays)->format('Y-m-d H:i:s')))
                    ->delete();
            }

            $ok ? $sent++ : $failed++;
            $progress['sent'] = (int) ($progress['sent'] ?? 0) + ($ok ? 1 : 0);
            $progress['failed'] = (int) ($progress['failed'] ?? 0) + ($ok ? 0 : 1);
            Cache::put(self::PROGRESS_KEY, $progress, now()->addHours(2));
        }

        $remaining = self::getQueuedCount();
        $stopped = (bool) Cache::get(self::STOP_KEY, false);
        $progress['queued'] = $remaining;
        $progress['status'] = $stopped ? 'STOPPED' : ($remaining > 0 ? 'QUEUED' : 'COMPLETED');
        $progress['percentage'] = $progress['status'] === 'COMPLETED' ? 100 : (int) ($progress['percentage'] ?? 0);
        if (in_array($progress['status'], ['STOPPED', 'COMPLETED'], true)) {
            $progress['finished_at'] = now()->toIso8601String();
        }
        Cache::put(self::PROGRESS_KEY, $progress, now()->addHours(2));

        return ['sent' => $sent, 'failed' => $failed, 'total' => $queued->count()];
    }

    /**
     * The dedup key of a churn window: the date part of the user's last paid
     * timestamp, exactly as the v8 service does.
     */
    private static function cycleKey(string $cutoff): string
    {
        return substr($cutoff, 0, 10);
    }
}
