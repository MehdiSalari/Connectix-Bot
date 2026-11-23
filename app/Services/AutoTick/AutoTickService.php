<?php

declare(strict_types=1);

namespace App\Services\AutoTick;

use App\Services\Broadcast\BroadcastService;
use App\Services\Crypto\CryptoPayService;
use App\Services\Features\AutoRenewService;
use App\Services\Features\DbBackupAdminService;
use App\Services\Gateways\GatewayReportService;
use App\Services\Gateways\OnlineGatewayService;
use App\Services\Monitoring\CronMonitor;
use App\Services\Monitoring\HealthMonitorService;
use App\Services\Panels\BundleService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Safe request-termination fallback for due-gated maintenance work. */
final class AutoTickService
{
    private static bool $registered = false;

    private static bool $running = false;

    /** Webhook requests must be flushable before any background work starts. */
    public function registerForWebhook(?callable $finishRequest = null, ?callable $runner = null, ?bool $canFlush = null): bool
    {
        if ($canFlush === false) {
            return false;
        }
        if ($finishRequest === null) {
            if (function_exists('fastcgi_finish_request')) {
                $finishRequest = static fn () => fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                $finishRequest = static fn () => litespeed_finish_request();
            } else {
                return false;
            }
        }

        return $this->register($finishRequest, true, $runner);
    }

    /** Browser/panel requests may run work in Laravel's post-send termination phase. */
    public function registerForPanel(?callable $runner = null): bool
    {
        $finishRequest = null;
        if (function_exists('fastcgi_finish_request')) {
            $finishRequest = static fn () => fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            $finishRequest = static fn () => litespeed_finish_request();
        }

        return $this->register($finishRequest, false, $runner);
    }

    private function register(?callable $finishRequest, bool $flushRequired, ?callable $runner): bool
    {
        if (self::$registered) {
            return false;
        }

        self::$registered = true;
        app()->terminating(function () use ($finishRequest, $flushRequired, $runner): void {
            try {
                if ($flushRequired && $finishRequest === null) {
                    return;
                }
                if ($finishRequest !== null) {
                    $flushed = $finishRequest();
                    if ($flushRequired && $flushed === false) {
                        return;
                    }
                }
                if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                    @session_write_close();
                }
                @ignore_user_abort(true);
                ($runner ?? fn () => $this->run())();
            } catch (Throwable $exception) {
                Log::warning('AutoTick termination callback failed.', ['exception' => $exception::class]);
            }
        });

        return true;
    }

    /**
     * Same distributed job lock is used by Scheduler and this request fallback.
     * A service's own due marker remains the cadence authority.
     */
    public static function runShared(string $job, callable $callback, int $lockSeconds = 600): mixed
    {
        $lock = Cache::lock('connectix:scheduled-job:'.$job, max(15, $lockSeconds));
        if (! $lock->get()) {
            return null;
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /** Minimum 15-second tick, one process reentrancy guard, and isolated jobs. */
    public function run(): void
    {
        if (self::$running) {
            return;
        }
        self::$running = true;

        $runLock = null;
        try {
            @set_time_limit(120);
            if (! $this->claimTickSlot()) {
                return;
            }
            $runLock = Cache::lock('connectix:autotick:run', 600);
            if (! $runLock->get()) {
                return;
            }

            $jobs = [
                'db-backup-due' => fn () => app(CronMonitor::class)->run('db-backup-due', fn () => DbBackupAdminService::runDue()),
                'broadcast-lifecycle' => fn () => app(CronMonitor::class)->run('broadcast-lifecycle', fn () => app(BroadcastService::class)->runLifecycleTick(), 'autotick'),
                'crypto-poll' => fn () => app(CronMonitor::class)->run('crypto-poll', fn () => app(CryptoPayService::class)->pollPending(15), 'autotick'),
                'gateway-auto-verify' => fn () => app(CronMonitor::class)->run('gateway-auto-verify', fn () => app(OnlineGatewayService::class)->autoVerifyPending(6), 'autotick'),
                'gateway-expiry-sweep' => fn () => app(CronMonitor::class)->run('gateway-expiry-sweep', fn () => app(OnlineGatewayService::class)->sweepExpired(10), 'autotick'),
                'bundle-sync' => fn () => app(CronMonitor::class)->run('bundle-sync', fn () => app(BundleService::class)->syncDue(50)),
                'bundle-hot-sync' => fn () => app(CronMonitor::class)->run('bundle-hot-sync', fn () => app(BundleService::class)->syncHotDue(30)),
                'auto-renew-due' => fn () => app(CronMonitor::class)->run('auto-renew-due', fn () => app(AutoRenewService::class)->runIfDue()),
                'gateway-report-due' => fn () => app(CronMonitor::class)->run('gateway-report-due', fn () => app(GatewayReportService::class)->runIfDue()),
                'health-monitor' => fn () => app(CronMonitor::class)->run('health-monitor', fn () => app(HealthMonitorService::class)->runIfDue()),
            ];

            app(CronMonitor::class)->run('autotick', fn () => $this->runJobs($jobs), 'autotick');
        } catch (Throwable $exception) {
            Log::warning('AutoTick runner failed.', ['exception' => $exception::class]);
        } finally {
            $runLock?->release();
            self::$running = false;
        }
    }

    /** Atomic process-wide minimum cadence shared by webhook and panel triggers. */
    public function claimTickSlot(): bool
    {
        return Cache::add('connectix:autotick:last-run', 1, now()->addSeconds(15));
    }

    /** @param array<string, callable(): mixed> $jobs */
    public function runJobs(array $jobs): array
    {
        $results = [];
        $failed = 0;

        foreach ($jobs as $name => $job) {
            try {
                $wrapped = self::runShared((string) $name, fn () => ['__autotick_ran' => true, 'result' => $job()]);
                if (! is_array($wrapped) || ($wrapped['__autotick_ran'] ?? false) !== true) {
                    $results[(string) $name] = ['skipped' => true];

                    continue;
                }

                $result = $wrapped['result'] ?? null;
                $results[(string) $name] = $result;
                if (is_array($result) && (($result['ok'] ?? true) === false || (int) ($result['failed'] ?? 0) > 0)) {
                    $failed++;
                }
            } catch (Throwable $exception) {
                $failed++;
                $results[(string) $name] = ['ok' => false, 'error' => $exception->getMessage()];
                Log::warning('AutoTick job failed; remaining jobs will continue.', [
                    'job' => (string) $name,
                    'exception' => $exception::class,
                ]);
            }
        }

        return ['ok' => $failed === 0, 'failed' => $failed, 'jobs' => $results];
    }
}
