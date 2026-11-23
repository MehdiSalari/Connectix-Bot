<?php

use App\Console\Commands\PruneCommand;
use App\Console\Commands\SyncClientsCommand;
use App\Console\Commands\SyncUserProfilesCommand;
use App\Services\AutoTick\AutoTickService;
use App\Services\Broadcast\BroadcastService;
use App\Services\Crypto\CryptoPayService;
use App\Services\Features\AutoRenewService;
use App\Services\Features\DbBackupAdminService;
use App\Services\Features\ExtraTrafficService;
use App\Services\Features\GiftService;
use App\Services\Gateways\GatewayReportService;
use App\Services\Gateways\OnlineGatewayService;
use App\Services\Local\LocalUserService;
use App\Services\Monitoring\CronMonitor;
use App\Services\Monitoring\HealthMonitorService;
use App\Services\Notifications\NotificationBotService;
use App\Services\Panels\BundleService;
use App\Services\Telegram\TelegramService;
use App\Services\Winback\WinbackAdminService;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
|
| Everything here is safe on shared hosting: no queue worker, no daemon, no
| long-lived process. A single cron entry - `* * * * * cd /path/to/connectix &&
| php artisan schedule:run` - is enough, and the schedule works unchanged
| under `schedule:work` for anyone running a proper server.
|
| Legacy had no scheduler at all: `update/` and `functions.php` only did their
| work when a human opened a page, which is why this file is new rather than a
| port.
|
| `withoutOverlapping()` is belt and braces - each command also takes its own
| `Cache::lock()` - so a slow panel call cannot pile up runs on a 1-minute
| tick.
|
*/

Schedule::command(SyncClientsCommand::class, ['--pages' => 20])
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->before(fn () => app(CronMonitor::class)->begin('sync-clients'))
    ->onSuccess(fn () => app(CronMonitor::class)->finish('sync-clients', true))
    ->onFailure(fn () => app(CronMonitor::class)->finish('sync-clients', false, 'Scheduled command failed.'));

Schedule::command(SyncUserProfilesCommand::class, ['--limit' => 100, '--delay' => 900])
    ->hourlyAt(20)
    ->withoutOverlapping()
    ->before(fn () => app(CronMonitor::class)->begin('sync-user-profiles'))
    ->onSuccess(fn () => app(CronMonitor::class)->finish('sync-user-profiles', true))
    ->onFailure(fn () => app(CronMonitor::class)->finish('sync-user-profiles', false, 'Scheduled command failed.'));

Schedule::command(PruneCommand::class)
    ->hourly()
    ->withoutOverlapping()
    ->before(fn () => app(CronMonitor::class)->begin('prune'))
    ->onSuccess(fn () => app(CronMonitor::class)->finish('prune', true))
    ->onFailure(fn () => app(CronMonitor::class)->finish('prune', false, 'Scheduled command failed.'));

/*
|--------------------------------------------------------------------------
| Bot cron jobs (port of the fork's cron/ directory — W4.9)
|--------------------------------------------------------------------------
|
| The fork needed real crontab entries firing its PHP scripts; the rewrite
| runs the same work through this same scheduler with tests around it.
| Cadences match the fork: expiry reminders every 30 min (the fork used
| 30–60), win-back every 30 min capped at 200 recipients per run, and the
| DB backup every 15 min with isDue()'s slot check deciding whether this
| tick actually acts.
|
| FlashSale and WelcomeCredit deliberately have NO cron: both are
| event-driven (banner shown on purchase, gift granted on /start).
| Card-track reporting is admin-page driven in the fork too — there is no
| cron script for it.
|
*/

// یادآوری انقضا/مصرف (fork: cron/check_notifications.php)
Schedule::call(fn () => app(CronMonitor::class)->run('notifications-due', fn () => NotificationBotService::runDue(now('Asia/Tehran'))))
    ->name('notifications-due')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// بازگشت مشتری: ارسال پیامهای صف‌شده‌شده در کمپین، سقف ۲۰۰ در هر نوبت
// (fork: cron/winback_cron.php — هر ۳۰ دقیقه)
Schedule::call(fn () => app(CronMonitor::class)->run('winback-queued', fn () => WinbackAdminService::runAutomaticCampaign(function (array $payload): bool {
    $response = app(TelegramService::class)->sendMessage(
        (string) $payload['chat_id'],
        (string) $payload['text'],
        array_filter([
            'parse_mode' => 'HTML',
            'reply_markup' => $payload['reply_markup'] ?? null,
        ], static fn ($value): bool => $value !== null && $value !== ''),
    );

    return (bool) ($response['ok'] ?? false);
}, 200)))
    ->name('winback-queued')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// بکاپ دیتابیس خودکار (fork: cron/db_backup_cron.php — هر ۱۵ دقیقه)
Schedule::call(fn () => AutoTickService::runShared('db-backup-due', fn () => app(CronMonitor::class)->run('db-backup-due', fn () => DbBackupAdminService::runDue())))
    ->name('db-backup-due')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Crypto chain polling and gateway verification share the exact same locks
// with AutoTick's request-termination fallback; service-level cadences remain
// authoritative (20s crypto/gateway, 60s expiry sweep).
Schedule::call(fn () => AutoTickService::runShared('crypto-poll', fn () => app(CronMonitor::class)->run('crypto-poll', fn () => app(CryptoPayService::class)->pollPending(15))))
    ->name('crypto-poll')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn () => AutoTickService::runShared('gateway-auto-verify', fn () => app(CronMonitor::class)->run('gateway-auto-verify', fn () => app(OnlineGatewayService::class)->autoVerifyPending(6))))
    ->name('gateway-auto-verify')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn () => AutoTickService::runShared('gateway-expiry-sweep', fn () => app(CronMonitor::class)->run('gateway-expiry-sweep', fn () => app(OnlineGatewayService::class)->sweepExpired(10))))
    ->name('gateway-expiry-sweep')
    ->everyMinute()
    ->withoutOverlapping();

// Bundle GET reconciliation and pooled traffic/power enforcement (v8 bundles_cron.php / AutoTick).
Schedule::call(fn () => AutoTickService::runShared('bundle-sync', fn () => app(CronMonitor::class)->run('bundle-sync', fn () => app(BundleService::class)->syncDue(50))))
    ->name('bundle-sync')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn () => AutoTickService::runShared('bundle-hot-sync', fn () => app(CronMonitor::class)->run('bundle-hot-sync', fn () => app(BundleService::class)->syncHotDue(30))))
    ->name('bundle-hot-sync')
    ->everyTwentySeconds()
    ->withoutOverlapping();

// Freeze abandoned extra-traffic mutations for operator reconciliation; never retry them.
Schedule::call(fn () => app(CronMonitor::class)->run('extra-traffic-reconcile', fn () => app(ExtraTrafficService::class)->reconcileStaleProcessing()))
    ->name('extra-traffic-reconcile')
    ->everyMinute()
    ->withoutOverlapping();

// Freeze abandoned admin local-panel operations without retrying or refunding.
Schedule::call(fn () => app(CronMonitor::class)->run('admin-local-service-reconcile', fn () => app(LocalUserService::class)->reconcileStaleProcessing()))
    ->name('admin-local-service-reconcile')
    ->everyMinute()
    ->withoutOverlapping();

// Automatic wallet renewal (v8 AutoTick / AutoRenewService, ten-minute cadence).
Schedule::call(fn () => AutoTickService::runShared('auto-renew-due', fn () => app(CronMonitor::class)->run('auto-renew-due', fn () => app(AutoRenewService::class)->runIfDue())))
    ->name('auto-renew-due')
    ->everyTenMinutes()
    ->withoutOverlapping();

// A gift redemption POST has no seller-side idempotency guarantee; freeze stale claims for an operator, never retry them.
Schedule::call(fn () => app(CronMonitor::class)->run('gift-redemption-reconcile', fn () => app(GiftService::class)->reconcileStaleClaims()))
    ->name('gift-redemption-reconcile')
    ->everyMinute()
    ->withoutOverlapping();

// Daily sales/gateway report (v8 GatewayReportService / AutoTick).
Schedule::call(fn () => AutoTickService::runShared('gateway-report-due', fn () => app(CronMonitor::class)->run('gateway-report-due', fn () => app(GatewayReportService::class)->runIfDue())))
    ->name('gateway-report-due')
    ->everyMinute()
    ->withoutOverlapping();

// v8 HealthMonitorService equivalent: throttled checks of active panels and
// recent gateway outcomes. The heartbeat proves schedule:run itself is firing.
Schedule::call(fn () => AutoTickService::runShared('health-monitor', fn () => app(CronMonitor::class)->run('health-monitor', fn () => app(HealthMonitorService::class)->runIfDue())))
    ->name('health-monitor')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::call(fn () => app(CronMonitor::class)->heartbeat())
    ->name('laravel-scheduler-heartbeat')
    ->everyMinute()
    ->withoutOverlapping();

// Durable broadcast recovery and scheduled COPY jobs (v8 broadcast_cron.php).
Schedule::call(fn () => AutoTickService::runShared('broadcast-lifecycle', fn () => app(CronMonitor::class)->run('broadcast-lifecycle', fn () => app(BroadcastService::class)->runLifecycleTick())))
    ->name('broadcast-lifecycle')
    ->everyMinute()
    ->withoutOverlapping();
