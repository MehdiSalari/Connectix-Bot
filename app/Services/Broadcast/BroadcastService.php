<?php

declare(strict_types=1);

namespace App\Services\Broadcast;

use App\Exceptions\TelegramApiException;
use App\Models\User;
use App\Services\Telegram\TelegramService;
use App\Services\Telegram\TicketButtonService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Fan-out messaging to every bot user.
 *
 * Port of the v8 broadcast service and its admin/cron callers. Job metadata,
 * audience snapshots, worker ownership and progress live in database tables;
 * only uploaded media bytes live in private storage. SSE is a progress surface,
 * not the durable source of truth or the only recovery mechanism.
 */
class BroadcastService
{
    private const STALE_AFTER = 120;

    public function __construct(
        private readonly TelegramService $telegram,
    ) {}

    /**
     * Every recipient Telegram chat id, newest last.
     *
     * @return list<string>
     */
    public function targets(): array
    {
        return User::query()
            ->whereNotNull('chat_id')
            ->pluck('chat_id')
            ->map(static fn ($id): string => trim((string) $id))
            ->filter(static fn (string $id): bool => $id !== '')
            ->values()
            ->all();
    }

    /**
     * Create a durable v8-style job and snapshot its audience before returning.
     * The database, not the browser/SSE connection or a local file, is the source
     * of truth for ownership, progress and recovery.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function createJob(string $type, ?string $content, string|int|null $adminId, array $options = []): array
    {
        $type = in_array($type, ['SEND', 'FORWARD', 'COPY'], true) ? $type : 'SEND';
        if ($type === 'SEND' && trim((string) $content) === '') {
            return ['success' => false, 'message' => 'متن پیام خالی است.'];
        }
        if ($type !== 'SEND' && (blank($options['from_chat_id'] ?? null) || blank($options['message_id'] ?? null))) {
            return ['success' => false, 'message' => 'شناسه چت مبدأ و پیام الزامی است.'];
        }

        $segment = in_array($options['segment'] ?? 'all', ['all', 'buyers', 'non_buyers', 'inactive_days', 'test_users', 'joined_between'], true)
            ? (string) ($options['segment'] ?? 'all') : 'all';
        $params = $options['segment_params'] ?? [];
        $targets = $this->segmentTargets($segment, is_array($params) ? $params : []);
        if ($targets === []) {
            return ['success' => false, 'message' => 'هیچ کاربری با این معیار هدف‌گذاری یافت نشد.'];
        }

        $token = bin2hex(random_bytes(16));
        $payload = [
            'type' => $type,
            'content' => $content,
            'pin' => (bool) ($options['pin'] ?? false),
            'from_chat_id' => $options['from_chat_id'] ?? null,
            'message_id' => $options['message_id'] ?? null,
            'media' => $options['media'] ?? null,
            'reply_markup' => $options['reply_markup'] ?? null,
        ];
        $lock = Cache::lock('connectix:broadcast:create', 15);
        if (! $lock->get()) {
            return ['success' => false, 'message' => 'در حال ثبت ارسال دیگری هستیم؛ کمی بعد تلاش کنید.'];
        }

        try {
            $active = DB::table('broadcast_logs')->whereIn('status', ['PREPARING', 'RUNNING'])->orderByDesc('id')->first();
            if ($active) {
                return ['success' => false, 'running_id' => (int) $active->id, 'message' => 'یک ارسال همگانی دیگر در حال اجراست.'];
            }

            $id = DB::table('broadcast_logs')->insertGetId([
                'admin_id' => $adminId,
                'type' => $type,
                'content' => $content,
                'is_pinned' => $payload['pin'],
                'total_count' => count($targets),
                'status' => 'PREPARING',
                'segment' => $segment,
                'segment_label' => $this->segmentLabel($segment, $params),
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'cursor_idx' => 0,
                'heartbeat_at' => now(),
                'worker_token' => $token,
                'stop_requested' => false,
                'notify_chat_id' => isset($options['notify_chat_id']) ? (string) $options['notify_chat_id'] : null,
                'notify_title' => $options['notify_title'] ?? null,
                'notified' => false,
                'created_at' => now(),
            ]);

            DB::transaction(function () use ($id, $targets): void {
                foreach (array_chunk($targets, 400) as $chunkIndex => $chunk) {
                    $offset = $chunkIndex * 400;
                    DB::table('broadcast_recipients')->insert(array_map(
                        static fn (string $chatId, int $index): array => [
                            'broadcast_id' => $id,
                            'seq' => $offset + $index,
                            'chat_id' => $chatId,
                        ],
                        $chunk,
                        array_keys($chunk),
                    ));
                }
                DB::table('broadcast_logs')->where('id', $id)->update(['status' => 'RUNNING', 'heartbeat_at' => now()]);
            });

            return ['success' => true, 'id' => $id, 'token' => $token, 'total' => count($targets)];
        } catch (Throwable $exception) {
            Log::error('Broadcast job creation failed.', ['exception' => class_basename($exception)]);

            return ['success' => false, 'message' => 'ثبت ارسال همگانی انجام نشد.'];
        } finally {
            $lock->release();
        }
    }

    /** @return list<string> */
    private function segmentTargets(string $segment, array $params): array
    {
        $query = User::query()->whereNotNull('chat_id')->where('chat_id', '<>', '');
        if (Schema::hasColumn('users', 'is_blocked')) {
            $query->where(function ($q): void {
                $q->whereNull('is_blocked')->orWhere('is_blocked', false);
            });
        }
        if ($segment === 'test_users') {
            $query->where('test', true);
        } elseif ($segment === 'buyers') {
            $query->whereExists(function ($q): void {
                $q->selectRaw('1')->from('payments')->whereColumn('payments.chat_id', 'users.chat_id')->whereIn('payments.is_paid', ['1', 'APPROVED']);
            });
        } elseif ($segment === 'non_buyers') {
            $query->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('payments')->whereColumn('payments.chat_id', 'users.chat_id')->whereIn('payments.is_paid', ['1', 'APPROVED']);
            });
        } elseif ($segment === 'inactive_days') {
            $days = max(1, min(3650, (int) ($params['days'] ?? 30)));
            $query->whereExists(function ($q) use ($days): void {
                $q->selectRaw('1')->from('payments')->whereColumn('payments.chat_id', 'users.chat_id')->whereIn('payments.is_paid', ['1', 'APPROVED'])
                    ->whereRaw('payments.created_at < ?', [now()->subDays($days)]);
            })->whereNotExists(function ($q) use ($days): void {
                $q->selectRaw('1')->from('payments')->whereColumn('payments.chat_id', 'users.chat_id')->whereIn('payments.is_paid', ['1', 'APPROVED'])
                    ->where('payments.created_at', '>=', now()->subDays($days));
            });
        } elseif ($segment === 'joined_between') {
            foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
                $date = trim((string) ($params[$key] ?? ''));
                if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    $query->where('created_at', $operator, $date.($key === 'from' ? ' 00:00:00' : ' 23:59:59'));
                }
            }
        }

        return $query->distinct()->orderBy('id')->pluck('chat_id')->map(static fn ($id): string => (string) $id)->all();
    }

    private function segmentLabel(string $segment, array $params): string
    {
        return match ($segment) {
            'buyers' => 'مشتریانی که حداقل یک خرید موفق داشته‌اند',
            'non_buyers' => 'کاربرانی که هرگز خرید موفق نداشته‌اند',
            'inactive_days' => 'غیرفعال بیش از '.max(1, (int) ($params['days'] ?? 30)).' روز',
            'test_users' => 'کاربران با اکانت تست',
            'joined_between' => 'عضو شده بین '.($params['from'] ?? '—').' تا '.($params['to'] ?? '—'),
            default => 'همه کاربران',
        };
    }

    public function countSegmentTargets(string $segment, array $params = []): int
    {
        return count($this->segmentTargets($segment, $params));
    }

    /** @return list<object> */
    public function history(int $limit = 20): array
    {
        return DB::table('broadcast_logs')->orderByDesc('id')->limit(max(1, min(100, $limit)))->get()->all();
    }

    /** Process an owned job; a null token only takes over a stale worker. */
    public function processJob(int $id, ?string $token = null, ?callable $onProgress = null): array
    {
        $job = DB::table('broadcast_logs')->where('id', $id)->first();
        if (! $job || $job->status !== 'RUNNING') {
            return ['success' => false, 'status' => 'SKIPPED', 'broadcast_log_id' => $id];
        }
        if ($token === null) {
            $token = bin2hex(random_bytes(16));
            $claimed = DB::table('broadcast_logs')->where('id', $id)->where('status', 'RUNNING')
                ->where(function ($q): void {
                    $q->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', now()->subSeconds(self::STALE_AFTER));
                })
                ->update(['worker_token' => $token, 'heartbeat_at' => now()]);
            if ($claimed !== 1) {
                return ['success' => false, 'status' => 'SKIPPED', 'broadcast_log_id' => $id];
            }
            $job = DB::table('broadcast_logs')->where('id', $id)->first();
        }
        if (! hash_equals((string) $job->worker_token, $token)) {
            return ['success' => false, 'status' => 'LOST', 'broadcast_log_id' => $id];
        }

        @ignore_user_abort(true);
        @set_time_limit(0);
        $payload = json_decode((string) $job->payload, true) ?: [];
        $cursor = (int) $job->cursor_idx;
        $success = (int) $job->success_count;
        $failed = (int) $job->failed_count;
        $blocked = (int) $job->blocked_count;
        $total = (int) $job->total_count;

        while ($recipient = DB::table('broadcast_recipients')->where('broadcast_id', $id)->where('seq', '>=', $cursor)->orderBy('seq')->first()) {
            $fresh = DB::table('broadcast_logs')->where('id', $id)->first();
            if (! $fresh || $fresh->status !== 'RUNNING' || ! hash_equals((string) $fresh->worker_token, $token)) {
                return ['success' => true, 'status' => 'LOST', 'broadcast_log_id' => $id];
            }
            if ((bool) $fresh->stop_requested) {
                return $this->finishJob($id, $token, 'STOPPED', $cursor, $success, $failed, $blocked);
            }

            // At-most-once: persist the next cursor before calling Telegram, matching v8.
            $next = (int) $recipient->seq + 1;
            DB::table('broadcast_logs')->where('id', $id)->where('worker_token', $token)->update(['cursor_idx' => $next, 'heartbeat_at' => now()]);
            [$state, $error, $messageId] = $this->deliverJobRecipient((string) $recipient->chat_id, $payload);
            if ($state === 'ok') {
                $success++;
                if (! empty($payload['pin']) && $messageId) {
                    try {
                        $this->telegram->call('pinChatMessage', ['chat_id' => $recipient->chat_id, 'message_id' => $messageId]);
                    } catch (Throwable) {
                    }
                }
            } elseif ($state === 'blocked') {
                $blocked++;
                if (Schema::hasColumn('users', 'is_blocked')) {
                    User::query()->where('chat_id', $recipient->chat_id)->update(['is_blocked' => true]);
                }
            } else {
                $failed++;
            }
            $cursor = $next;
            DB::table('broadcast_logs')->where('id', $id)->where('worker_token', $token)->update([
                'cursor_idx' => $cursor, 'success_count' => $success, 'failed_count' => $failed,
                'blocked_count' => $blocked, 'heartbeat_at' => now(),
            ]);
            if ($onProgress) {
                $onProgress((string) $recipient->chat_id, $state === 'ok', $error, $success + $failed + $blocked, $total);
            }
            usleep(max(0, (int) config('connectix_bot.broadcast.delay_us', 40000)));
        }

        return $this->finishJob($id, $token, 'COMPLETED', $cursor, $success, $failed, $blocked);
    }

    /** @return array{0:string,1:string,2:int|null} */
    private function deliverJobRecipient(string $chatId, array $payload): array
    {
        $type = $payload['type'] ?? 'SEND';
        $markup = $type === 'FORWARD' ? null : app(TicketButtonService::class)->append($payload['reply_markup'] ?? null);
        $params = array_filter(['reply_markup' => $markup, 'parse_mode' => 'HTML'], static fn ($v) => $v !== null && $v !== '');
        $attempt = 0;
        $floodRetries = max(0, min(5, (int) config('connectix_bot.broadcast.flood_retries', 1)));
        $transientRetries = max(0, min(5, (int) config('connectix_bot.broadcast.transient_retries', 3)));
        $floodWaitCap = max(0, min(30, (int) config('connectix_bot.broadcast.flood_retry_after_cap', 10)));
        while (true) {
            try {
                if ($type === 'FORWARD') {
                    $response = $this->telegram->call('forwardMessage', ['chat_id' => $chatId, 'from_chat_id' => $payload['from_chat_id'], 'message_id' => $payload['message_id']]);
                } elseif ($type === 'COPY') {
                    $copyParams = ['chat_id' => $chatId, 'from_chat_id' => $payload['from_chat_id'], 'message_id' => $payload['message_id']];
                    if ($markup) {
                        $copyParams['reply_markup'] = $markup;
                    }
                    $response = $this->telegram->call('copyMessage', $copyParams);
                } elseif (! empty($payload['media']) && File::exists($payload['media'])) {
                    $path = $payload['media'];
                    $mime = (string) (File::mimeType($path) ?? '');
                    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                    [$method, $field] = str_starts_with($mime, 'image/') && $ext !== 'gif' ? ['sendPhoto', 'photo']
                        : (($ext === 'gif' || $mime === 'image/gif') ? ['sendAnimation', 'animation']
                            : (str_starts_with($mime, 'video/') ? ['sendVideo', 'video']
                                : ((str_starts_with($mime, 'audio/') || $ext === 'ogg') ? ['sendVoice', 'voice'] : ['sendDocument', 'document'])));
                    if (! empty($payload['content'])) {
                        $params['caption'] = $payload['content'];
                    }
                    $response = $this->telegram->sendMultipart($method, $chatId, $field, $path, $params);
                } else {
                    $response = $this->telegram->sendMessage($chatId, (string) ($payload['content'] ?? ' '), $params);
                }

                return ['ok', '', isset($response['result']['message_id']) ? (int) $response['result']['message_id'] : null];
            } catch (TelegramApiException $exception) {
                if ($type === 'SEND' && str_contains(strtolower((string) $exception->description()), "can't parse entities")) {
                    try {
                        unset($params['parse_mode']);
                        if (! empty($payload['media']) && File::exists($payload['media'])) {
                            $path = $payload['media'];
                            $mime = (string) (File::mimeType($path) ?? '');
                            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                            [$method, $field] = str_starts_with($mime, 'image/') && $ext !== 'gif' ? ['sendPhoto', 'photo']
                                : (($ext === 'gif' || $mime === 'image/gif') ? ['sendAnimation', 'animation']
                                    : (str_starts_with($mime, 'video/') ? ['sendVideo', 'video']
                                        : ((str_starts_with($mime, 'audio/') || $ext === 'ogg') ? ['sendVoice', 'voice'] : ['sendDocument', 'document'])));
                            if (! empty($payload['content'])) {
                                $params['caption'] = $payload['content'];
                            }
                            $fallback = $this->telegram->sendMultipart($method, $chatId, $field, $path, $params);
                        } else {
                            $fallback = $this->telegram->sendMessage($chatId, (string) ($payload['content'] ?? ' '), $params);
                        }

                        return ['ok', '', isset($fallback['result']['message_id']) ? (int) $fallback['result']['message_id'] : null];
                    } catch (Throwable $fallbackException) {
                        return ['fail', $fallbackException->getMessage(), null];
                    }
                }
                if ($exception->errorCode() === 403 || str_contains(strtolower((string) $exception->description()), 'blocked')) {
                    return ['blocked', (string) $exception->description(), null];
                }
                if ($exception->errorCode() === 429 && $attempt < $floodRetries) {
                    $wait = min($floodWaitCap, max(0, $exception->retryAfter() ?? $floodWaitCap));
                    if ($wait > 0) {
                        sleep($wait);
                    }
                    $attempt++;

                    continue;
                }
                if (($exception->errorCode() ?? 0) >= 500 && $attempt < $transientRetries) {
                    sleep(min(5, $attempt + 1));
                    $attempt++;

                    continue;
                }
                if ($exception->errorCode() === null && str_contains(strtolower($exception->getMessage().' '.(string) $exception->description()), 'failed to reach the server') && $attempt < $transientRetries) {
                    sleep(min(5, $attempt + 1));
                    $attempt++;

                    continue;
                }

                return ['fail', (string) ($exception->description() ?: $exception->getMessage()), null];
            } catch (Throwable $exception) {
                return ['fail', $exception->getMessage(), null];
            }
        }

        return ['fail', 'ارسال پس از چند تلاش ناموفق بود.', null];
    }

    private function finishJob(int $id, string $token, string $status, int $cursor, int $success, int $failed, int $blocked): array
    {
        $updated = DB::table('broadcast_logs')->where('id', $id)->where('worker_token', $token)->where('status', 'RUNNING')->update([
            'status' => $status, 'cursor_idx' => $cursor, 'success_count' => $success,
            'failed_count' => $failed, 'blocked_count' => $blocked, 'completed_at' => now(), 'worker_token' => null,
        ]);
        if ($updated !== 1) {
            return ['success' => false, 'status' => 'LOST', 'broadcast_log_id' => $id];
        }
        DB::table('broadcast_recipients')->where('broadcast_id', $id)->delete();
        $result = ['success' => true, 'status' => $status, 'broadcast_log_id' => $id, 'total' => (int) DB::table('broadcast_logs')->where('id', $id)->value('total_count'), 'success_count' => $success, 'failed_count' => $failed, 'blocked_count' => $blocked];
        $this->sendJobReport($id, $result);
        $payload = json_decode((string) DB::table('broadcast_logs')->where('id', $id)->value('payload'), true) ?: [];
        if (! empty($payload['media']) && File::exists($payload['media'])) {
            File::delete($payload['media']);
        }

        return $result;
    }

    private function sendJobReport(int $id, array $result): void
    {
        $claimed = DB::table('broadcast_logs')->where('id', $id)->where('notified', false)->update(['notified' => true]);
        if ($claimed !== 1) {
            return;
        }
        $row = DB::table('broadcast_logs')->where('id', $id)->first();
        if (! $row || blank($row->notify_chat_id)) {
            return;
        }
        try {
            $title = $result['status'] === 'STOPPED' ? '⏹ <b>ارسال همگانی متوقف شد</b>' : ($row->notify_title ?: '✅ <b>ارسال همگانی پایان یافت</b>');
            $this->telegram->sendMessage($row->notify_chat_id, $title."\n\n👥 مجموع: {$result['total']}\n✅ موفق: {$result['success_count']}\n❌ ناموفق: {$result['failed_count']}\n🚫 بلاک‌شده: {$result['blocked_count']}", ['parse_mode' => 'HTML']);
        } catch (Throwable $exception) {
            Log::warning('Broadcast completion report could not be delivered.', ['broadcast_id' => $id, 'exception' => class_basename($exception)]);
        }
    }

    public function progressJob(?int $id = null): array
    {
        $query = DB::table('broadcast_logs');
        if ($id !== null) {
            $query->where('id', $id);
        }
        $row = $query->whereIn('status', ['PREPARING', 'RUNNING'])->orderByDesc('id')->first()
            ?? ($id === null ? DB::table('broadcast_logs')->orderByDesc('id')->first() : null);
        if (! $row) {
            return ['status' => 'IDLE'];
        }
        $done = (int) $row->success_count + (int) $row->failed_count + (int) $row->blocked_count;
        $active = in_array($row->status, ['PREPARING', 'RUNNING'], true);

        return ['id' => (int) $row->id, 'status' => $active ? 'RUNNING' : $row->status, 'total' => (int) $row->total_count,
            'current' => $done, 'success' => (int) $row->success_count, 'failed' => (int) $row->failed_count,
            'blocked' => (int) $row->blocked_count, 'percentage' => $row->status === 'COMPLETED' ? 100 : ((int) $row->total_count > 0 ? (int) floor(min($done, (int) $row->total_count) / (int) $row->total_count * 100) : 0),
            'stalled' => $active && (! $row->heartbeat_at || abs((int) now()->diffInSeconds($row->heartbeat_at)) > self::STALE_AFTER)];
    }

    public function requestStop(): bool
    {
        $updated = DB::table('broadcast_logs')->whereIn('status', ['PREPARING', 'RUNNING'])->update(['stop_requested' => true]);
        $staleIds = DB::table('broadcast_logs')->where('status', 'RUNNING')
            ->where(function ($query): void {
                $query->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', now()->subSeconds(self::STALE_AFTER));
            })->orderBy('id')->pluck('id');
        foreach ($staleIds as $id) {
            $this->processJob((int) $id);
        }

        return $updated > 0;
    }

    public function resumeStale(): int
    {
        $ids = DB::table('broadcast_logs')->where('status', 'RUNNING')
            ->where(function ($q): void {
                $q->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', now()->subSeconds(self::STALE_AFTER));
            })
            ->orderBy('id')->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $result = $this->processJob((int) $id);
            if (($result['status'] ?? '') !== 'SKIPPED') {
                $count++;
            }
        }

        return $count;
    }

    public function scheduleCopy(string|int $adminChatId, string|int $sourceChatId, string|int $messageId, \DateTimeInterface $scheduledAt): int
    {
        if ($scheduledAt <= now()) {
            throw new \InvalidArgumentException('زمان ارسال باید در آینده باشد.');
        }

        return (int) DB::table('scheduled_broadcasts')->insertGetId([
            'admin_chat_id' => (string) $adminChatId, 'source_chat_id' => (string) $sourceChatId,
            'source_message_id' => (string) $messageId, 'scheduled_at' => $scheduledAt,
            'status' => 'PENDING', 'created_at' => now(),
        ]);
    }

    /** Resume interrupted jobs and atomically claim due scheduled copies. */
    public function runLifecycleTick(): array
    {
        $resumed = $this->resumeStale();
        $preparing = DB::table('broadcast_logs')->where('status', 'PREPARING')
            ->where(function ($query): void {
                $query->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', now()->subSeconds(self::STALE_AFTER));
            })->pluck('id');
        foreach ($preparing as $staleId) {
            $payload = json_decode((string) DB::table('broadcast_logs')->where('id', $staleId)->value('payload'), true) ?: [];
            DB::table('broadcast_logs')->where('id', $staleId)->where('status', 'PREPARING')->update(['status' => 'FAILED', 'completed_at' => now(), 'worker_token' => null]);
            DB::table('broadcast_recipients')->where('broadcast_id', $staleId)->delete();
            if (! empty($payload['media']) && File::exists($payload['media'])) {
                File::delete($payload['media']);
            }
        }
        DB::table('scheduled_broadcasts')->where('status', 'RUNNING')->whereNull('broadcast_log_id')
            ->where('claimed_at', '<', now()->subMinutes(10))->update(['status' => 'PENDING', 'claimed_at' => null]);
        $due = DB::table('scheduled_broadcasts')->where('status', 'PENDING')->where('scheduled_at', '<=', now())->orderBy('scheduled_at')->limit(20)->pluck('id');
        $started = 0;
        foreach ($due as $scheduledId) {
            $claimed = DB::table('scheduled_broadcasts')->where('id', $scheduledId)->where('status', 'PENDING')->update(['status' => 'RUNNING', 'claimed_at' => now()]);
            if ($claimed !== 1) {
                continue;
            }
            $scheduled = DB::table('scheduled_broadcasts')->where('id', $scheduledId)->first();
            try {
                // The durable job and its schedule link must commit together. If
                // the process dies between two independent commits, recovery can
                // otherwise resume an unlinked job and later enqueue the same
                // scheduled copy again after the ten-minute orphan timeout.
                $job = DB::transaction(function () use ($scheduledId, $scheduled): array {
                    $created = $this->createJob('COPY', null, $scheduled->admin_chat_id, [
                        'from_chat_id' => $scheduled->source_chat_id, 'message_id' => $scheduled->source_message_id,
                        'notify_chat_id' => $scheduled->admin_chat_id, 'notify_title' => '✅ <b>ارسال زمان‌بندی‌شده انجام شد</b>',
                    ]);

                    if (empty($created['success'])) {
                        if (! empty($created['running_id'])) {
                            return $created;
                        }

                        throw new \RuntimeException((string) ($created['message'] ?? 'Scheduled broadcast job creation failed.'));
                    }

                    $linked = DB::table('scheduled_broadcasts')->where('id', $scheduledId)
                        ->where('status', 'RUNNING')->whereNull('broadcast_log_id')
                        ->update(['broadcast_log_id' => $created['id']]);

                    if ($linked !== 1) {
                        throw new \RuntimeException('Scheduled broadcast job could not be linked to its schedule.');
                    }

                    return $created;
                });
            } catch (Throwable $exception) {
                Log::warning('Scheduled broadcast job creation/link failed.', [
                    'scheduled_id' => $scheduledId,
                    'exception' => class_basename($exception),
                ]);
                $job = ['success' => false, 'message' => 'ثبت کار ارسال زمان‌بندی‌شده انجام نشد.'];
            }
            if (empty($job['success'])) {
                DB::table('scheduled_broadcasts')->where('id', $scheduledId)->update([
                    'status' => ! empty($job['running_id']) ? 'PENDING' : 'FAILED', 'claimed_at' => null,
                    'executed_at' => empty($job['running_id']) ? now() : null,
                ]);
                if (empty($job['running_id']) && ! blank($scheduled->admin_chat_id)) {
                    try {
                        $this->telegram->sendMessage((string) $scheduled->admin_chat_id, '❌ ارسال زمان‌بندی‌شده با خطا مواجه شد: '.($job['message'] ?? 'خطای نامشخص'));
                    } catch (Throwable $exception) {
                        Log::warning('Scheduled broadcast failure notice could not be delivered.', ['scheduled_id' => $scheduledId, 'exception' => class_basename($exception)]);
                    }
                }

                continue;
            }
            $result = $this->processJob((int) $job['id'], $job['token']);
            if (in_array($result['status'] ?? '', ['COMPLETED', 'STOPPED'], true)) {
                DB::table('scheduled_broadcasts')->where('id', $scheduledId)->update(['status' => 'DONE', 'executed_at' => now()]);
            } elseif (($result['status'] ?? '') === 'FAILED') {
                DB::table('scheduled_broadcasts')->where('id', $scheduledId)->update(['status' => 'FAILED', 'executed_at' => now()]);
            }
            $started++;
        }
        // Close scheduled records whose linked job completed after a prior tick died.
        $finishedSchedules = DB::table('scheduled_broadcasts')
            ->join('broadcast_logs', 'broadcast_logs.id', '=', 'scheduled_broadcasts.broadcast_log_id')
            ->where('scheduled_broadcasts.status', 'RUNNING')
            ->whereIn('broadcast_logs.status', ['COMPLETED', 'STOPPED', 'FAILED'])
            ->get(['scheduled_broadcasts.id', 'broadcast_logs.status as job_status']);
        foreach ($finishedSchedules as $finished) {
            DB::table('scheduled_broadcasts')->where('id', $finished->id)->where('status', 'RUNNING')->update([
                'status' => $finished->job_status === 'FAILED' ? 'FAILED' : 'DONE',
                'executed_at' => now(),
            ]);
        }

        return ['resumed' => $resumed, 'scheduled' => $started];
    }

    /**
     * Send the message to one chat right now, without touching the job state.
     *
     * Port of the test branch of `broadcast_start.php`: the reseller's own chat
     * receives the message (or a fallback text) and the answer is reported
     * immediately, so a mistake is caught before a real fan-out starts. The
     * media is deleted afterwards, exactly as legacy did.
     *
     * @return array{0: bool, 1: string} Whether Telegram accepted the send, and the error when it did not.
     */
    public function sendTest(string $message, ?string $mediaPath, string $adminChatId): array
    {
        [$state, $error] = $this->deliverJobRecipient($adminChatId, [
            'type' => 'SEND',
            'content' => $message,
            'media' => $mediaPath,
        ]);

        if ($mediaPath !== null && File::exists($mediaPath)) {
            File::delete($mediaPath);
        }

        return [$state === 'ok', $error];
    }

    /** Test a COPY/FORWARD against the administrator without creating a job. */
    public function sendCopyTest(string $type, string $sourceChatId, string $messageId, string $adminChatId): array
    {
        $method = $type === 'FORWARD' ? 'forwardMessage' : 'copyMessage';
        $params = ['chat_id' => $adminChatId, 'from_chat_id' => $sourceChatId, 'message_id' => $messageId];
        if ($method === 'copyMessage') {
            $markup = app(TicketButtonService::class)->append(null);
            if ($markup) {
                $params['reply_markup'] = $markup;
            }
        }

        return $this->telegram->call($method, $params);
    }

    /** Private directory for uploaded media bytes referenced by DB jobs. */
    public function mediaStoragePath(): string
    {
        File::ensureDirectoryExists(storage_path('app/private/broadcast-media'));

        return storage_path('app/private/broadcast-media');
    }

    // -----------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------

}
