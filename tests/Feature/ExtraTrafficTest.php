<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\BundleMember;
use App\Models\Client;
use App\Models\ExtraTrafficOrder;
use App\Models\Panel;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Features\ExtraTrafficService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Panels\Drivers\PanelLifecycleDriverInterface;
use App\Services\Panels\LocalPanelAccountService;
use App\Services\Panels\PanelNodeService;
use App\Services\Telegram\TelegramService;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class ExtraTrafficTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);
        config([
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.admin_ids' => ['10'],
        ]);
        Panel::query()->create([
            'name' => 'Local', 'type' => 'marzban', 'base_url' => 'https://panel.example',
            'username' => 'admin', 'secret' => Crypt::encryptString('secret'), 'extra' => [], 'is_active' => true,
        ]);
        User::query()->create(['chat_id' => '555', 'telegram_id' => 'ali', 'name' => 'Ali', 'created_at' => now()]);
        Client::query()->create(['id' => 'P1_remote-user', 'chat_id' => '555', 'username' => 'remote-user', 'count_of_devices' => 1]);
        Wallet::query()->create(['chat_id' => '555', 'balance' => '100000']);
        app(ExtraTrafficService::class)->saveSettings(true, [
            ['gb' => '5', 'price' => '25000'],
            ['gb' => '10', 'price' => '40000'],
        ]);
    }

    public function test_successful_purchase_debits_once_and_records_the_applied_order(): void
    {
        $accounts = Mockery::mock(LocalPanelAccountService::class);
        $accounts->shouldReceive('addTraffic')->once()->with('P1_remote-user', 5 * 1073741824)->andReturn(['ok' => true]);
        $service = new ExtraTrafficService($accounts, app(PanelSettingsService::class), app(TelegramService::class));

        $result = $service->purchase('555', 'P1_remote-user', 0, str_repeat('a', 64));

        $this->assertSame(ExtraTrafficOrder::APPLIED, $result['status']);
        $this->assertSame(75000, app(WalletService::class)->balance('555'));
        $this->assertDatabaseHas('extra_traffic_orders', ['id' => $result['order']->id, 'status' => 'applied', 'debit_transaction_id' => $result['order']->debit_transaction_id]);
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    public function test_ambiguous_panel_write_is_not_retried_or_refunded(): void
    {
        $accounts = Mockery::mock(LocalPanelAccountService::class);
        $accounts->shouldReceive('addTraffic')->once()->andThrow(new PanelDriverException('response lost', 500, true));
        $service = new ExtraTrafficService($accounts, app(PanelSettingsService::class), app(TelegramService::class));
        $key = str_repeat('b', 64);

        $first = $service->purchase('555', 'P1_remote-user', 0, $key);
        $second = $service->purchase('555', 'P1_remote-user', 0, $key);

        $this->assertSame(ExtraTrafficOrder::MANUAL_REVIEW, $first['status']);
        $this->assertSame(ExtraTrafficOrder::MANUAL_REVIEW, $second['status']);
        $this->assertSame(75000, app(WalletService::class)->balance('555'));
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    public function test_manual_review_refund_requires_operator_resolution_and_is_exactly_once(): void
    {
        $accounts = Mockery::mock(LocalPanelAccountService::class);
        $accounts->shouldReceive('addTraffic')->once()->andThrow(new PanelDriverException('response lost', 500, true));
        $service = new ExtraTrafficService($accounts, app(PanelSettingsService::class), app(TelegramService::class));
        $result = $service->purchase('555', 'P1_remote-user', 0, str_repeat('f', 64));

        $resolved = $service->resolveManualReview((int) $result['order']->id, 'refund');

        $this->assertSame(ExtraTrafficOrder::REFUNDED, $resolved->status);
        $this->assertSame(100000, app(WalletService::class)->balance('555'));
        $this->assertSame(2, WalletTransaction::query()->count());
        $this->expectException(\DomainException::class);
        $service->resolveManualReview((int) $result['order']->id, 'refund');
    }

    public function test_manual_review_can_be_resolved_as_applied_without_crediting_wallet(): void
    {
        $accounts = Mockery::mock(LocalPanelAccountService::class);
        $accounts->shouldReceive('addTraffic')->once()->andThrow(new PanelDriverException('response lost', 500, true));
        $service = new ExtraTrafficService($accounts, app(PanelSettingsService::class), app(TelegramService::class));
        $result = $service->purchase('555', 'P1_remote-user', 0, str_repeat('1', 64));

        $resolved = $service->resolveManualReview((int) $result['order']->id, 'applied');

        $this->assertSame(ExtraTrafficOrder::APPLIED, $resolved->status);
        $this->assertSame(75000, app(WalletService::class)->balance('555'));
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    public function test_stale_processing_order_is_frozen_for_manual_review_without_retry_or_refund(): void
    {
        $order = ExtraTrafficOrder::query()->create([
            'request_key' => str_repeat('9', 64), 'chat_id' => '555', 'client_id' => 'P1_remote-user',
            'pack_index' => 0, 'gb' => 5, 'bytes' => 5 * 1073741824, 'price' => 25000,
            'status' => ExtraTrafficOrder::PROCESSING,
            'debit_transaction_id' => WalletTransaction::query()->create([
                'wallet_id' => Wallet::query()->where('chat_id', '555')->value('id'),
                'amount' => '25000', 'operation' => 'DECREASE', 'chat_id' => '555',
                'status' => 'SUCCESS', 'type' => 'BUY', 'description' => 'extra traffic',
            ])->id,
        ]);
        ExtraTrafficOrder::query()->whereKey($order->id)->update(['created_at' => now()->subMinutes(15)]);
        Wallet::query()->where('chat_id', '555')->update(['balance' => '75000']);

        $this->assertSame(1, app(ExtraTrafficService::class)->reconcileStaleProcessing());
        $this->assertSame(ExtraTrafficOrder::MANUAL_REVIEW, $order->fresh()->status);
        $this->assertSame(75000, app(WalletService::class)->balance('555'));
        $this->assertSame(1, WalletTransaction::query()->count());
        $this->assertSame(0, app(ExtraTrafficService::class)->reconcileStaleProcessing());
    }

    public function test_definite_panel_rejection_refunds_exactly_once(): void
    {
        $accounts = Mockery::mock(LocalPanelAccountService::class);
        $accounts->shouldReceive('addTraffic')->once()->andThrow(new PanelDriverException('invalid limit', 422, false));
        $service = new ExtraTrafficService($accounts, app(PanelSettingsService::class), app(TelegramService::class));
        $key = str_repeat('c', 64);

        $first = $service->purchase('555', 'P1_remote-user', 0, $key);
        $second = $service->purchase('555', 'P1_remote-user', 0, $key);

        $this->assertSame(ExtraTrafficOrder::REFUNDED, $first['status']);
        $this->assertSame(ExtraTrafficOrder::REFUNDED, $second['status']);
        $this->assertSame(100000, app(WalletService::class)->balance('555'));
        $this->assertSame(2, WalletTransaction::query()->count());
        $this->assertDatabaseHas('extra_traffic_orders', ['id' => $first['order']->id, 'refund_transaction_id' => $second['order']->refund_transaction_id]);
    }

    public function test_insufficient_balance_and_foreign_client_do_not_create_orders_or_debits(): void
    {
        Wallet::query()->where('chat_id', '555')->update(['balance' => '100']);
        $accounts = Mockery::mock(LocalPanelAccountService::class);
        $accounts->shouldNotReceive('addTraffic');
        $service = new ExtraTrafficService($accounts, app(PanelSettingsService::class), app(TelegramService::class));

        try {
            $service->purchase('555', 'P1_remote-user', 0, str_repeat('d', 64));
            $this->fail('Insufficient balance must be rejected.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('کافی نیست', $exception->getMessage());
        }

        try {
            $service->purchase('999', 'P1_remote-user', 0, str_repeat('e', 64));
            $this->fail('Foreign ownership must be rejected.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('متصل نیست', $exception->getMessage());
        }

        $this->assertSame(0, ExtraTrafficOrder::query()->count());
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_pack_settings_reject_invalid_rows_and_limit_the_catalogue(): void
    {
        $service = app(ExtraTrafficService::class);
        $this->assertNotNull($service->saveSettings(true, [['gb' => 0, 'price' => 100]]));
        $this->assertNotNull($service->saveSettings(true, array_fill(0, 9, ['gb' => 1, 'price' => 100])));
        $this->assertNull($service->saveSettings(false, [['gb' => 5, 'price' => 25000]]));
        $this->assertFalse($service->enabled());
        $this->assertSame(1, count($service->packs()));
    }

    public function test_bundle_is_offered_only_when_all_members_are_ready_and_at_least_two_exist(): void
    {
        $bundle = Bundle::query()->create([
            'token' => str_repeat('a', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => 1, 'primary_panel_id' => 1, 'plan_title' => 'Bundle',
            'total_bytes' => 10 * 1073741824, 'expire_ts' => now()->addDays(30)->timestamp,
            'devices' => 2, 'status' => 'active',
        ]);
        BundleMember::query()->create(['bundle_id' => $bundle->id, 'panel_id' => 1, 'remote_key' => 'one', 'state' => 'ok']);

        $service = app(ExtraTrafficService::class);
        $this->assertFalse($service->offered('BN'.$bundle->id), 'A single-member bundle is not eligible.');

        BundleMember::query()->create(['bundle_id' => $bundle->id, 'panel_id' => 2, 'remote_key' => 'two', 'state' => 'ok']);
        $this->assertTrue($service->offered('BN'.$bundle->id));

        BundleMember::query()->where('bundle_id', $bundle->id)->where('panel_id', 2)->update(['state' => 'manual_review']);
        $this->assertFalse($service->offered('BN'.$bundle->id), 'A bundle with a member in review is not eligible.');
    }

    public function test_single_panel_add_traffic_increases_a_finite_limit_and_reenables_limited_accounts(): void
    {
        $panel = Panel::query()->create([
            'name' => 'Local', 'type' => 'marzban', 'base_url' => 'https://panel.example',
            'username' => 'admin', 'secret' => Crypt::encryptString('secret'), 'extra' => [], 'is_active' => true,
        ]);
        $driver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $driver->shouldReceive('get')->once()->with('remote-user')->andReturn(['limit' => 1000, 'used' => 900, 'status' => 'limited']);
        $driver->shouldReceive('setLimit')->once()->with('remote-user', 1000 + 500);
        $driver->shouldReceive('setEnabled')->once()->with('remote-user', true);
        $panels = Mockery::mock(PanelNodeService::class);
        $panels->shouldReceive('accountDriver')->once()->with((int) $panel->id)->andReturn($driver);

        $result = (new LocalPanelAccountService($panels))->addTraffic('P'.$panel->id.'_remote-user', 500);

        $this->assertSame(['ok' => true, 'limit_bytes' => 1500], $result);
    }

    public function test_reenable_rejection_after_limit_increase_is_manual_review_without_refund(): void
    {
        $driver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $driver->shouldReceive('get')->once()->with('remote-user')->andReturn([
            'limit' => 1000,
            'used' => 1000,
            'status' => 'limited',
        ]);
        $driver->shouldReceive('setLimit')->once()->with('remote-user', 1000 + 5 * 1073741824);
        $driver->shouldReceive('setEnabled')->once()->with('remote-user', true)
            ->andThrow(new PanelDriverException('explicit enable rejection', 400, false));
        $panels = Mockery::mock(PanelNodeService::class);
        $panels->shouldReceive('accountDriver')->once()->with(1)->andReturn($driver);
        $accounts = new LocalPanelAccountService($panels);
        $service = new ExtraTrafficService($accounts, app(PanelSettingsService::class), app(TelegramService::class));

        $result = $service->purchase('555', 'P1_remote-user', 0, str_repeat('2', 64));

        $this->assertSame(ExtraTrafficOrder::MANUAL_REVIEW, $result['status']);
        $this->assertSame(75000, app(WalletService::class)->balance('555'));
        $this->assertSame(1, WalletTransaction::query()->count(), 'A partial remote mutation must not be refunded automatically.');
        $this->assertStringContainsString('فعال‌سازی اکانت تأیید نشد', (string) $result['order']->review_reason);
    }

    public function test_single_panel_unlimited_account_is_rejected_without_mutation(): void
    {
        $panel = Panel::query()->create([
            'name' => 'Local', 'type' => 'marzban', 'base_url' => 'https://panel.example',
            'username' => 'admin', 'secret' => Crypt::encryptString('secret'), 'extra' => [], 'is_active' => true,
        ]);
        $driver = Mockery::mock(PanelLifecycleDriverInterface::class);
        $driver->shouldReceive('get')->once()->andReturn(['limit' => 0, 'used' => 0, 'status' => 'active']);
        $driver->shouldNotReceive('setLimit');
        $driver->shouldNotReceive('setEnabled');
        $panels = Mockery::mock(PanelNodeService::class);
        $panels->shouldReceive('accountDriver')->once()->with((int) $panel->id)->andReturn($driver);

        try {
            (new LocalPanelAccountService($panels))->addTraffic('P'.$panel->id.'_remote-user', 500);
            $this->fail('Unlimited accounts must not receive an extra traffic pack.');
        } catch (PanelDriverException $exception) {
            $this->assertSame(409, $exception->getCode());
            $this->assertFalse($exception->ambiguous);
        }
    }
}
