<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\GatewayOrder;
use App\Models\Panel;
use App\Services\Monitoring\CronMonitor;
use App\Services\Monitoring\FloodGuard;
use App\Services\Monitoring\HealthMonitorService;
use App\Services\Telegram\TelegramGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $floodStateFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token', 'connectix_bot.admin_ids' => ['100']]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true])]);
    }

    protected function tearDown(): void
    {
        foreach ($this->floodStateFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    private function admin(bool $primary = true): Admin
    {
        return Admin::query()->create([
            'email' => uniqid().'@monitor.test', 'password' => 'secret-pass', 'token' => 'panel-token',
            'chat_id' => '100', 'role' => AdminRole::Admin, 'is_primary' => $primary,
        ]);
    }

    public function test_health_panel_threshold_cooldown_and_recovery_are_per_problem(): void
    {
        Panel::query()->create(['name' => 'Node A', 'type' => 'marzban', 'base_url' => 'https://panel.test', 'secret' => 'encrypted', 'is_active' => true]);
        $health = app(HealthMonitorService::class);
        $health->save(['on' => true, 'interval' => 5, 'window' => 30, 'rate' => 50, 'min_orders' => 5, 'streak' => 3, 'panel_fails' => 2, 'cooldown' => 60, 'recovery' => true, 'target' => 'main']);
        $check = fn () => ['ok' => false, 'msg' => 'connection refused'];

        $first = $health->check(1_800_000_000, $check);
        $this->assertSame(0, $first['alerts']);
        $second = $health->check(1_800_000_010, $check);
        $this->assertSame(1, $second['alerts']);
        $again = $health->check(1_800_000_020, $check);
        $this->assertSame(0, $again['alerts']); // cooldown suppresses repeats

        $recovered = $health->check(1_800_000_030, fn () => ['ok' => true]);
        $this->assertSame(0, $recovered['alerts']);
        Http::assertSentCount(2); // alert + recovery notification
    }

    public function test_each_panel_failure_streak_is_retained_independently(): void
    {
        foreach (['Node A', 'Node B'] as $name) {
            Panel::query()->create(['name' => $name, 'type' => 'marzban', 'base_url' => 'https://panel.test', 'secret' => 'encrypted', 'is_active' => true]);
        }
        $health = app(HealthMonitorService::class);
        $health->save(['on' => true, 'interval' => 5, 'window' => 30, 'rate' => 50, 'min_orders' => 5, 'streak' => 3, 'panel_fails' => 2, 'cooldown' => 60, 'recovery' => true, 'target' => 'main']);
        $health->check(1_800_000_000, fn () => ['ok' => false, 'msg' => 'offline']);
        $health->check(1_800_000_010, fn () => ['ok' => false, 'msg' => 'offline']);

        $counters = json_decode((string) DB::table('panel_settings')->where('setting_key', 'health_panel_fails')->value('setting_value'), true);
        $this->assertSame([1 => 2, 2 => 2], $counters);
    }

    public function test_round_robin_budget_keeps_state_for_active_panels_not_checked_this_pass(): void
    {
        foreach (['Node A', 'Node B'] as $name) {
            Panel::query()->create(['name' => $name, 'type' => 'marzban', 'base_url' => 'https://panel.test', 'secret' => 'encrypted', 'is_active' => true]);
        }
        $health = app(HealthMonitorService::class);
        $health->save(['on' => true, 'interval' => 5, 'window' => 30, 'rate' => 50, 'min_orders' => 5, 'streak' => 3, 'panel_fails' => 1, 'cooldown' => 60, 'recovery' => true, 'target' => 'main']);
        $health->check(1_800_000_000, fn () => ['ok' => false, 'msg' => 'offline']);

        // Force the time-budget branch after the first panel. Node B remains
        // active, so its previous failure and alert state must survive this pass.
        $health->check(1_800_000_010, fn () => ['ok' => true], 0);

        $state = json_decode((string) DB::table('panel_settings')->where('setting_key', 'health_state')->value('setting_value'), true);
        $counters = json_decode((string) DB::table('panel_settings')->where('setting_key', 'health_panel_fails')->value('setting_value'), true);
        $this->assertArrayHasKey('panel:2', $state);
        $this->assertSame(1, $counters[2]);
    }

    public function test_gateway_failed_streak_alerts_and_expired_orders_do_not_inflate_failure_rate(): void
    {
        $now = 1_800_000_000;
        foreach (['FAILED', 'FAILED', 'FAILED', 'EXPIRED', 'EXPIRED', 'PAID'] as $status) {
            GatewayOrder::query()->create(['token' => bin2hex(random_bytes(8)), 'chat_id' => '900', 'kind' => 'plan', 'gateway' => 'zarinpal', 'status' => $status, 'created_at' => date('Y-m-d H:i:s', $now - 10), 'updated_at' => date('Y-m-d H:i:s', $now - 10)]);
        }
        $health = app(HealthMonitorService::class);
        $health->save(['on' => true, 'interval' => 5, 'window' => 30, 'rate' => 70, 'min_orders' => 4, 'streak' => 20, 'panel_fails' => 2, 'cooldown' => 60, 'recovery' => false, 'target' => 'main']);
        $result = $health->check($now, fn () => ['ok' => true]);

        $this->assertSame(1, $result['alerts']);
        $this->assertStringContainsString('درگاه', implode(' ', $result['lines']));
    }

    public function test_expired_gateway_orders_do_not_break_a_consecutive_failed_order_streak(): void
    {
        $now = 1_800_000_100;
        foreach (['FAILED', 'FAILED', 'FAILED', 'EXPIRED'] as $status) {
            GatewayOrder::query()->create(['token' => bin2hex(random_bytes(8)), 'chat_id' => '901', 'kind' => 'plan', 'gateway' => 'zarinpal', 'status' => $status, 'created_at' => date('Y-m-d H:i:s', $now - 10), 'updated_at' => date('Y-m-d H:i:s', $now - 10)]);
        }
        $health = app(HealthMonitorService::class);
        $health->save(['on' => true, 'interval' => 5, 'window' => 30, 'rate' => 100, 'min_orders' => 5, 'streak' => 3, 'panel_fails' => 2, 'cooldown' => 60, 'recovery' => false, 'target' => 'main']);

        $result = $health->check($now, fn () => ['ok' => true]);

        $this->assertSame(1, $result['alerts']);
        $this->assertTrue(Http::recorded()->contains(
            fn (array $record): bool => str_contains((string) ($record[0]->data()['text'] ?? ''), 'آخرین 3 سفارش پشت‌سرهم ناموفق بود'),
        ));
    }

    public function test_health_monitor_interval_claim_prevents_repeated_checks(): void
    {
        $health = app(HealthMonitorService::class);
        $health->save(['on' => true, 'interval' => 5, 'window' => 30, 'rate' => 50, 'min_orders' => 5, 'streak' => 3, 'panel_fails' => 2, 'cooldown' => 60, 'recovery' => true, 'target' => 'main']);
        $this->assertFalse($health->runIfDue(1_800_000_000)['skipped']);
        $this->assertTrue($health->runIfDue(1_800_000_100)['skipped']);
    }

    public function test_cron_monitor_records_outcomes_and_marks_stale_jobs_late(): void
    {
        $cron = app(CronMonitor::class);
        $cron->run('notifications-due', fn () => 'done');
        $all = $cron->all(time());
        $this->assertSame('ok', $all['notifications-due']['status']);
        $this->assertSame(1, $all['notifications-due']['record']['runs']);

        try {
            $cron->run('winback-queued', fn () => throw new \RuntimeException('failure'));
        } catch (\RuntimeException) {
        }
        $this->assertSame('error', $cron->all(time())['winback-queued']['status']);
        $cron->run('db-backup-due', fn () => ['ok' => false, 'error' => 'transport failed']);
        $this->assertSame('error', $cron->all(time())['db-backup-due']['status']);
        $cron->run('crypto-poll', fn () => ['skipped' => true], 'autotick');
        $this->assertSame('ok', $cron->all(time())['crypto-poll']['status']);
        $this->assertSame('autotick', $cron->all(time())['crypto-poll']['record']['via']);
        $this->assertArrayHasKey('gateway-auto-verify', $cron->all(time()));
        $this->assertArrayHasKey('gateway-expiry-sweep', $cron->all(time()));
        $this->assertArrayHasKey('autotick', $cron->all(time()));
        $this->assertSame('late', $this->statusForOldJob($cron));

        $cron->begin('prune');
        $cron->note('prune', '3 stale records removed');
        $cron->ok('prune');
        $this->assertSame('3 stale records removed', $cron->all(time())['prune']['record']['msg']);
    }

    private function statusForOldJob(CronMonitor $cron): string
    {
        // Seed a known stale record through the same PanelSetting contract.
        DB::table('panel_settings')->updateOrInsert(
            ['setting_key' => 'cronmon_db-backup-due'],
            ['setting_value' => json_encode(['state' => 'done', 'result' => 'ok', 'end' => time() - 5000])],
        );

        return $cron->all(time())['db-backup-due']['status'];
    }

    public function test_flood_guard_blocks_after_threshold_notifies_once_and_exempts_admin(): void
    {
        $guard = app(FloodGuard::class);
        $guard->save(true, 3, 10, 60);
        $base = 1_800_000_000.0;
        $userId = (string) random_int(100000, 999999999);
        $this->floodStateFiles[] = storage_path('app/private/flood-guard/u'.$userId.'.json');
        $this->assertFalse($guard->check($userId, false, $base)['blocked']);
        $this->assertFalse($guard->check($userId, false, $base + 1)['blocked']);
        $this->assertFalse($guard->check($userId, false, $base + 2)['blocked']);
        $blocked = $guard->check($userId, false, $base + 3);
        $this->assertTrue($blocked['blocked']);
        $this->assertTrue($blocked['notify']);
        $again = $guard->check($userId, false, $base + 4);
        $this->assertTrue($again['blocked']);
        $this->assertFalse($again['notify']);
        $this->assertFalse($guard->check('100', true, $base + 4)['blocked']);
    }

    public function test_webhook_drops_flooded_user_updates_before_calling_the_handler(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => 'monitoring-webhook-secret']);
        app(FloodGuard::class)->save(true, 3, 10, 60);
        $userId = (string) random_int(100000, 999999999);
        $this->floodStateFiles[] = storage_path('app/private/flood-guard/u'.$userId.'.json');
        $gateway = Mockery::mock(TelegramGateway::class);
        $gateway->shouldReceive('handle')->times(3);
        $this->swap(TelegramGateway::class, $gateway);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'monitoring-webhook-secret'];

        for ($id = 1; $id <= 4; $id++) {
            $this->postJson('/telegram/webhook', [
                'update_id' => 910000 + $id,
                'message' => ['from' => ['id' => (int) $userId], 'chat' => ['id' => (int) $userId, 'type' => 'private'], 'text' => 'hello'],
            ], $headers)->assertOk()->assertExactJson(['ok' => true]);
        }
    }

    public function test_monitoring_ui_and_mutations_are_primary_admin_only(): void
    {
        $this->actingAs($this->admin(false), 'admin')->get(route('admin.monitoring.index'))->assertForbidden();
        $this->actingAs($this->admin(false), 'admin')->post(route('admin.monitoring.store'), [
            'form' => 'flood', 'on' => '1', 'max' => 3, 'flood_window' => 10, 'block' => 60,
        ])->assertForbidden();

        $primary = $this->admin(true);
        $this->actingAs($primary, 'admin')->get(route('admin.monitoring.index'))->assertOk()->assertSee('محافظ اسپم');
        $this->actingAs($primary, 'admin')->post(route('admin.monitoring.store'), [
            'form' => 'health', 'on' => '1', 'interval' => 10, 'window' => 45, 'rate' => 65,
            'min_orders' => 6, 'streak' => 4, 'panel_fails' => 3, 'cooldown' => 90,
            'recovery' => '1', 'target' => 'all',
        ])->assertRedirect(route('admin.monitoring.index'));
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'health_interval', 'setting_value' => '10']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'health_target', 'setting_value' => 'all']);

        $this->actingAs($primary, 'admin')->post(route('admin.monitoring.store'), [
            'form' => 'flood', 'on' => '1', 'max' => 4, 'flood_window' => 8, 'block' => 90,
        ])->assertRedirect(route('admin.monitoring.index'));
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'flood_on', 'setting_value' => '1']);
    }
}
