<?php

use App\Console\Commands\PruneCommand;
use App\Console\Commands\SyncClientsCommand;
use App\Console\Commands\SyncUserProfilesCommand;
use App\Services\Features\AutoRenewService;
use App\Services\Features\DbBackupAdminService;
use App\Services\Features\ExtraTrafficService;
use App\Services\Features\GiftService;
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
    ->withoutOverlapping();

Schedule::command(SyncUserProfilesCommand::class, ['--limit' => 100, '--delay' => 900])
    ->hourlyAt(20)
    ->withoutOverlapping();

Schedule::command(PruneCommand::class)
    ->hourly()
    ->withoutOverlapping();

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
Schedule::call(fn () => NotificationBotService::runDue(now('Asia/Tehran')))
    ->name('notifications-due')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// بازگشت مشتری: ارسال پیامهای صف‌شده‌شده در کمپین، سقف ۲۰۰ در هر نوبت
// (fork: cron/winback_cron.php — هر ۳۰ دقیقه)
Schedule::call(function (): void {
    if (! (bool) (WinbackAdminService::getSettings()['is_active'] ?? false)) {
        return;
    }

    WinbackAdminService::processQueued(function (array $payload): bool {
        $response = app(TelegramService::class)->sendMessage(
            (string) $payload['chat_id'],
            (string) $payload['text'],
            ['parse_mode' => 'HTML'],
        );

        return (bool) ($response['ok'] ?? false);
    }, 200);
})->name('winback-queued')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// بکاپ دیتابیس خودکار (fork: cron/db_backup_cron.php — هر ۱۵ دقیقه)
Schedule::call(fn () => DbBackupAdminService::runDue())
    ->name('db-backup-due')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Bundle GET reconciliation and pooled traffic/power enforcement (v8 bundles_cron.php / AutoTick).
Schedule::call(fn () => app(BundleService::class)->syncDue(50))
    ->name('bundle-sync')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn () => app(BundleService::class)->syncHotDue(30))
    ->name('bundle-hot-sync')
    ->everyTwentySeconds()
    ->withoutOverlapping();

// Freeze abandoned extra-traffic mutations for operator reconciliation; never retry them.
Schedule::call(fn () => app(ExtraTrafficService::class)->reconcileStaleProcessing())
    ->name('extra-traffic-reconcile')
    ->everyMinute()
    ->withoutOverlapping();

// Automatic wallet renewal (v8 AutoTick / AutoRenewService, ten-minute cadence).
Schedule::call(fn () => app(AutoRenewService::class)->runIfDue())
    ->name('auto-renew-due')
    ->everyTenMinutes()
    ->withoutOverlapping();

// A gift redemption POST has no seller-side idempotency guarantee; freeze stale claims for an operator, never retry them.
Schedule::call(fn () => app(GiftService::class)->reconcileStaleClaims())
    ->name('gift-redemption-reconcile')
    ->everyMinute()
    ->withoutOverlapping();
