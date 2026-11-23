<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Models\PanelSetting;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Small, fail-safe scheduler heartbeat and job outcome ledger. */
class CronMonitor
{
    /** @var array<string,float> */
    private static array $startedAt = [];

    /** @var array<string,string> */
    private static array $notes = [];

    public const JOBS = [
        'sync-clients' => ['label' => 'همگام‌سازی مشتریان', 'every' => 86400],
        'sync-user-profiles' => ['label' => 'همگام‌سازی پروفایل‌ها', 'every' => 3600],
        'prune' => ['label' => 'پاک‌سازی داده‌های منقضی', 'every' => 3600],
        'notifications-due' => ['label' => 'یادآورها', 'every' => 1800],
        'winback-queued' => ['label' => 'بازگشت مشتری', 'every' => 1800],
        'db-backup-due' => ['label' => 'بکاپ دیتابیس', 'every' => 900],
        'bundle-sync' => ['label' => 'همگام‌سازی سرویس‌ها', 'every' => 60],
        'bundle-hot-sync' => ['label' => 'همگام‌سازی سریع سرویس‌ها', 'every' => 20],
        'extra-traffic-reconcile' => ['label' => 'بازبینی ترافیک اضافه', 'every' => 60],
        'admin-local-service-reconcile' => ['label' => 'بازبینی سرویس محلی', 'every' => 60],
        'auto-renew-due' => ['label' => 'تمدید خودکار', 'every' => 600],
        'gift-redemption-reconcile' => ['label' => 'بازبینی هدیه', 'every' => 60],
        'gateway-report-due' => ['label' => 'گزارش درگاه', 'every' => 60],
        'health-monitor' => ['label' => 'پایش سلامت', 'every' => 300],
        'autotick' => ['label' => 'اجرای پس از پاسخ', 'every' => 15],
        'crypto-poll' => ['label' => 'بررسی پرداخت رمزارزی', 'every' => 20],
        'gateway-auto-verify' => ['label' => 'تأیید خودکار درگاه', 'every' => 20],
        'gateway-expiry-sweep' => ['label' => 'انقضای فاکتورهای درگاه', 'every' => 60],
    ];

    public function run(string $job, callable $callback, string $via = 'laravel-scheduler'): mixed
    {
        $this->begin($job, $via);

        try {
            $result = $callback();
            $failed = is_array($result) && (($result['ok'] ?? true) === false || (int) ($result['failed'] ?? 0) > 0);
            $this->finish($job, ! $failed, $failed ? (string) ($result['error'] ?? 'One or more items failed.') : '');

            return $result;
        } catch (Throwable $e) {
            $this->finish($job, false, $e->getMessage());
            throw $e;
        }
    }

    public function begin(string $job, string $via = 'laravel-scheduler'): void
    {
        if (array_key_exists($job, self::$startedAt)) {
            return;
        }
        self::$startedAt[$job] = microtime(true);
        $this->record($job, ['state' => 'running', 'start' => time(), 'via' => $via]);
    }

    public function finish(string $job, bool $ok, string $message = ''): void
    {
        if (! array_key_exists($job, self::$startedAt)) {
            return;
        }
        $started = self::$startedAt[$job];
        $message = $message !== '' ? $message : (self::$notes[$job] ?? '');
        unset(self::$startedAt[$job]);
        unset(self::$notes[$job]);
        $this->record($job, [
            'state' => 'done', 'result' => $ok ? 'ok' : 'error', 'end' => time(),
            'ms' => (int) round((microtime(true) - $started) * 1000),
            ...($message !== '' ? ['msg' => mb_substr($message, 0, 300)] : []),
        ], true);
    }

    public function note(string $job, string $message): void
    {
        self::$notes[$job] = mb_substr(trim($message), 0, 300);
    }

    public function fail(string $job, string $message): void
    {
        $this->finish($job, false, $message);
    }

    public function ok(string $job, string $message = ''): void
    {
        $this->finish($job, true, $message);
    }

    public function heartbeat(string $job = 'laravel-scheduler'): void
    {
        $record = $this->read($job);
        if (! empty($record['end']) && time() - (int) $record['end'] < 60) {
            return;
        }
        $this->record($job, ['state' => 'done', 'result' => 'ok', 'start' => time(), 'end' => time(), 'via' => 'scheduler-heartbeat'], true);
    }

    public function all(?int $now = null): array
    {
        $now ??= time();
        $out = [];
        foreach (self::JOBS as $key => $meta) {
            $rec = $this->read($key);
            $age = $now - (int) ($rec['end'] ?? $rec['start'] ?? 0);
            $status = ! $rec ? 'never' : (($rec['state'] ?? '') === 'running' && $age < 900 ? 'running' : (($rec['result'] ?? '') === 'error' || (($rec['state'] ?? '') === 'running' && $age >= 900) ? 'error' : ($age > ($meta['every'] * 2.5 + 60) ? 'late' : 'ok')));
            $out[$key] = $meta + ['key' => $key, 'record' => $rec, 'status' => $status];
        }
        $heartbeat = $this->read('laravel-scheduler');
        $age = $now - (int) ($heartbeat['end'] ?? 0);
        $out['laravel-scheduler'] = ['label' => 'ضربان زمان‌بند لاراول', 'every' => 60, 'key' => 'laravel-scheduler', 'record' => $heartbeat, 'status' => ! $heartbeat ? 'never' : ($age > 180 ? 'late' : 'ok')];

        return $out;
    }

    private function read(string $job): array
    {
        try {
            $raw = PanelSetting::query()->where('setting_key', 'cronmon_'.$job)->value('setting_value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;

            return is_array($decoded) ? $decoded : [];
        } catch (Throwable $e) {
            Log::debug('Cron monitor read failed.', ['exception' => $e::class]);

            return [];
        }
    }

    private function record(string $job, array $patch, bool $incrementRuns = false): void
    {
        try {
            $record = $this->read($job);
            $record = array_merge($record, $patch);
            if ($incrementRuns) {
                $record['runs'] = (int) ($record['runs'] ?? 0) + 1;
                if (($record['result'] ?? '') === 'ok') {
                    $record['last_ok'] = (int) ($record['end'] ?? time());
                } else {
                    $record['fails'] = (int) ($record['fails'] ?? 0) + 1;
                    $record['last_err'] = (int) ($record['end'] ?? time());
                }
            }
            PanelSetting::query()->updateOrInsert(['setting_key' => 'cronmon_'.$job], ['setting_value' => json_encode($record, JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) {
            Log::debug('Cron monitor write failed.', ['job' => $job, 'exception' => $e::class]);
        }
    }
}
