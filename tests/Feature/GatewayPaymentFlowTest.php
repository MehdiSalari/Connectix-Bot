<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Http\Controllers\Pay\GatewayCallbackController;
use App\Models\Client;
use App\Models\GatewayOrder;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Gateways\OnlineGatewayService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Wallet\WalletService;
use App\Telegram\Handlers\GatewayHandler;
use App\Telegram\Handlers\StartHandler;
use App\Telegram\TelegramUpdate;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GatewayPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = 55555;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.connectix.token' => 'panel-token',
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'connectix_bot.connectix.panel_url' => 'https://seller.connectix.vip',
            'connectix_bot.active' => true,
            'connectix_bot.admin_ids' => ['1'],
            'connectix_bot.messages' => [],
        ]);

        Panel::query()->create([
            'name' => 'Test seller',
            'type' => 'connectix',
            'base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'secret' => Crypt::encryptString('panel-token'),
            'extra' => [],
            'is_active' => true,
            'priority' => 0,
        ]);
        \DB::table('panel_settings')->insert([
            ['setting_key' => 'gw_open_limit', 'setting_value' => '0', 'updated_at' => now()],
            ['setting_key' => 'gw_order_cooldown', 'setting_value' => '0', 'updated_at' => now()],
        ]);
        Http::preventStrayRequests();
    }

    private function makeUser(int $balance = 0): User
    {
        $user = User::query()->create([
            'chat_id' => (string) self::CHAT,
            'telegram_id' => (string) self::CHAT,
            'name' => 'Ali',
            'test' => false,
        ]);
        $this->app->make(WalletService::class)->create((string) self::CHAT, $balance);

        return $user;
    }

    private function seedZarinpal(): void
    {
        PaymentGateway::query()->create([
            'gateway_name' => 'zarinpal',
            'title' => 'درگاه زرین‌پال',
            'is_active' => true,
            'api_key' => 'test-merchant-id-36chars........',
            'merchant_id' => 'test-merchant-id-36chars........',
            'currency' => 'IRR',
            'min_amount' => 10000,
            'sort_order' => 10,
        ]);
    }

    private function seedNextpay(): void
    {
        PaymentGateway::query()->create([
            'gateway_name' => 'nextpay',
            'title' => 'درگاه نکست‌پی',
            'is_active' => true,
            'api_key' => 'np-test-key',
            'currency' => 'IRT',
            'min_amount' => 10000,
            'sort_order' => 20,
        ]);
    }

    private function seedNowpayments(): void
    {
        PaymentGateway::query()->create([
            'gateway_name' => 'nowpayments',
            'title' => 'درگاه NOWPayments (کریپتو)',
            'is_active' => true,
            'api_key' => 'np-key-test',
            'config_json' => json_encode(['usd_rate_toman' => 98000]),
            'currency' => 'IRT',
            'min_amount' => 10000,
            'sort_order' => 30,
        ]);
    }

    private function seedTetraminator(): void
    {
        PaymentGateway::query()->create([
            'gateway_name' => 'tetraminator',
            'title' => 'درگاه تترامینیتور',
            'is_active' => true,
            'api_key' => 'tetra-test-key',
            'currency' => 'IRT',
            'min_amount' => 50000,
            'sort_order' => 40,
        ]);
    }

    private function seedTetrapay(array $config = ['mode' => 'site', 'webhook_secret' => '', 'send_phone' => '0']): void
    {
        PaymentGateway::query()->create([
            'gateway_name' => 'tetrapay',
            'title' => 'درگاه تتراپی',
            'is_active' => true,
            'api_key' => 'tetrapay-test-key',
            'config_json' => json_encode($config),
            'currency' => 'IRR',
            'min_amount' => 10000,
            'sort_order' => 50,
        ]);
    }

    public function test_button_rows_empty_when_no_active_driver(): void
    {
        $rows = OnlineGatewayService::buttonRows('buy');
        $this->assertSame([], $rows);
    }

    public function test_button_rows_returns_active_zarinpal(): void
    {
        $this->seedZarinpal();
        $rows = OnlineGatewayService::buttonRows('buy');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('زرین‌پال', $rows[0][0]['text']);
        $this->assertStringContainsString('gw_go:zarinpal:buy', $rows[0][0]['callback_data']);
    }

    public function test_zarinpal_is_listed_when_only_its_required_merchant_id_is_configured(): void
    {
        PaymentGateway::query()->create([
            'gateway_name' => 'zarinpal',
            'title' => 'درگاه زرین‌پال',
            'is_active' => true,
            'merchant_id' => 'merchant-only-key',
            'currency' => 'IRR',
            'min_amount' => 10000,
            'sort_order' => 10,
        ]);

        $rows = OnlineGatewayService::buttonRows('buy');

        $this->assertCount(1, $rows);
        $this->assertStringContainsString('زرین‌پال', $rows[0][0]['text']);
    }

    public function test_button_rows_wallet_mode(): void
    {
        $this->seedZarinpal();
        $rows = OnlineGatewayService::buttonRows('wallet');
        $this->assertStringContainsString('gw_go:zarinpal:wallet', $rows[0][0]['callback_data']);
    }

    public function test_create_order_zarinpal_persists_order_and_pay_url(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $service = $this->app->make(OnlineGatewayService::class);
        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/plans*' => Http::response([
                'groups' => [['name' => 'default']],
                'seller_plan_group' => [[
                    'name' => 'default',
                    'seller_plans' => [[
                        'id' => 11, 'type' => 'Premium', 'is_displayed_in_robot' => true,
                        'group_name_translations' => ['en' => 'default'], 'title' => '(1x) Unlimited-1M',
                        'count_of_devices' => 1, 'sell_price' => '25000',
                    ]],
                ]],
            ], 200),
            'https://id.zarinpal.com/pg/v4/PaymentRequest' => Http::response([
                'data' => ['code' => 100, 'authority' => 'test-authority-123', 'pay_url' => 'https://id.zarinpal.com/pg/StartPay/test-authority-123'],
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);
        $result = $service->createOrder((string) self::CHAT, 'zarinpal', 'buy', ['price' => '25000', 'plan' => '11', 'action' => 'buy', 'acc' => 'new'], 25000);
        $this->assertTrue($result['ok']);
        $this->assertNotNull($result['order']);
        $this->assertStringContainsString('test-authority-123', $result['order']->pay_url);
        $this->assertNotNull($result['order']->token);
        $this->assertSame('WAITING', $result['order']->status);
        $this->assertNotNull($result['order']->payment_id);
        $this->assertDatabaseHas('payments', [
            'id' => $result['order']->payment_id,
            'method' => 'gateway',
            'plan_id' => '11',
            'client_id' => 'new',
            'is_paid' => null,
        ]);
    }

    public function test_create_order_nextpay_fake_path(): void
    {
        $this->seedNextpay();
        $this->makeUser();
        $service = $this->app->make(OnlineGatewayService::class);
        Http::fake([
            'https://api.nextpay.ir/np/gateway/token' => Http::response([
                'code' => -1, 'token' => 'nextpay-trans-456',
            ], 200),
        ]);
        $result = $service->createOrder((string) self::CHAT, 'nextpay', 'wallet', ['amount' => 50000], 50000);
        $this->assertTrue($result['ok']);
        $this->assertNotNull($result['order']);
        $this->assertStringContainsString('nextpay-trans-456', $result['order']->pay_url);
        $this->assertSame('wallet', $result['order']->kind);
    }

    public function test_default_open_invoice_limit_lists_existing_invoices_without_creating_a_new_ledger_row(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        app(PanelSettingsService::class)->saveOverrides([
            'gw_open_limit' => null,
            'gw_order_cooldown' => null,
        ]);

        foreach (range(1, 3) as $index) {
            GatewayOrder::query()->create([
                'token' => 'open-limit-order-'.str_pad((string) $index, 8, '0', STR_PAD_LEFT),
                'chat_id' => (string) self::CHAT,
                'kind' => 'wallet',
                'gateway' => 'zarinpal',
                'amount_toman' => 25000,
                'amount_sent' => 250000,
                'status' => 'WAITING',
                'authority' => 'open-authority-'.$index,
                'pay_url' => 'https://id.zarinpal.com/pg/StartPay/open-'.$index,
                'created_at' => Carbon::now('Asia/Tehran')->subMinute(),
                'updated_at' => Carbon::now('Asia/Tehran')->subMinute(),
            ]);
        }

        $result = $this->app->make(OnlineGatewayService::class)->createOrder(
            (string) self::CHAT,
            'zarinpal',
            'wallet',
            ['amount' => 50000],
            50000,
        );

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('3 فاکتور', $result['text']);
        $this->assertCount(6, $result['kb']);
        $this->assertSame(3, GatewayOrder::query()->count());
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_order_cooldown_blocks_new_invoice_even_when_no_open_invoice_remains(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        app(PanelSettingsService::class)->saveOverrides([
            'gw_open_limit' => '3',
            'gw_order_cooldown' => '10',
        ]);
        GatewayOrder::query()->create([
            'token' => 'cooldown-completed-order-123456',
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'gateway' => 'zarinpal',
            'amount_toman' => 25000,
            'amount_sent' => 250000,
            'status' => 'COMPLETED',
            'authority' => 'cooldown-authority',
            'pay_url' => 'https://id.zarinpal.com/pg/StartPay/cooldown',
            'created_at' => Carbon::now('Asia/Tehran')->subSeconds(5),
            'updated_at' => Carbon::now('Asia/Tehran')->subSeconds(5),
        ]);
        $this->assertDatabaseHas('payment_gateways', ['gateway_name' => 'zarinpal', 'is_active' => true]);
        $options = $this->app->make(OnlineGatewayService::class)->gatewayOptions();
        $this->assertSame(3, $options['open_limit']);
        $this->assertSame(10, $options['order_cooldown']);
        $this->assertNotNull(GatewayOrder::query()->where('chat_id', (string) self::CHAT)->max('created_at'));

        $result = $this->app->make(OnlineGatewayService::class)->createOrder(
            (string) self::CHAT,
            'zarinpal',
            'wallet',
            ['amount' => 50000],
            50000,
        );

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('ثانیه', $result['text']);
        $this->assertSame(1, GatewayOrder::query()->count());
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_zero_open_limit_cancels_previous_invoices_before_creating_the_next_one(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit(
            (string) self::CHAT,
            25000,
            WalletTransactionType::Gateway,
        );
        $previous = GatewayOrder::query()->create([
            'token' => 'superseded-wallet-order-123456',
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'wallet_tx_id' => $transaction->id,
            'gateway' => 'zarinpal',
            'amount_toman' => 25000,
            'amount_sent' => 250000,
            'status' => 'PENDING',
            'authority' => 'superseded-authority',
            'pay_url' => 'https://id.zarinpal.com/pg/StartPay/superseded',
            'created_at' => Carbon::now('Asia/Tehran')->subMinute(),
            'updated_at' => Carbon::now('Asia/Tehran')->subMinute(),
        ]);
        Http::fake([
            'https://id.zarinpal.com/pg/v4/PaymentRequest' => Http::response([
                'data' => ['code' => 100, 'authority' => 'new-authority', 'pay_url' => 'https://id.zarinpal.com/pg/StartPay/new-authority'],
            ], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->createOrder(
            (string) self::CHAT,
            'zarinpal',
            'wallet',
            ['amount' => 50000],
            50000,
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('CANCELED', $previous->fresh()->status);
        $this->assertSame(WalletTransactionStatus::CanceledByUser, $transaction->fresh()->status);
        $this->assertSame('WAITING', $result['order']->status);
    }

    public function test_gateway_create_lock_prevents_duplicate_provider_requests(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $lock = Cache::lock('connectix:gateway-create:'.self::CHAT, 120);
        $this->assertTrue($lock->get());

        try {
            $result = $this->app->make(OnlineGatewayService::class)->createOrder(
                (string) self::CHAT,
                'zarinpal',
                'wallet',
                ['amount' => 50000],
                50000,
            );
            $this->assertFalse($result['ok']);
            $this->assertStringContainsString('در حال ثبت', $result['text']);
            $this->assertSame(0, GatewayOrder::query()->count());
            $this->assertSame(0, WalletTransaction::query()->count());
        } finally {
            $lock->release();
        }
    }

    public function test_create_order_nowpayments_fake_path(): void
    {
        $this->seedNowpayments();
        $this->makeUser();
        $service = $this->app->make(OnlineGatewayService::class);
        Http::fake([
            'https://api.nowpayments.io/v1/invoice' => Http::response([
                'id' => 'np-invoice-789', 'invoice_url' => 'https://nowpayments.io/pay/np-invoice-789',
            ], 201),
        ]);
        $result = $service->createOrder((string) self::CHAT, 'nowpayments', 'wallet', ['amount' => 200000], 200000);
        $this->assertTrue($result['ok']);
        $this->assertNotNull($result['order']);
        $this->assertStringContainsString('np-invoice-789', $result['order']->pay_url);
        $this->assertSame('wallet', $result['order']->kind);
        $this->assertNotNull($result['order']->usd_amount);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/v1/invoice')
            && $request['order_id'] === 'GW'.$result['order']->token
        );
    }

    public function test_min_amount_refusal(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $service = $this->app->make(OnlineGatewayService::class);
        $result = $service->createOrder((string) self::CHAT, 'zarinpal', 'buy', ['price' => '5000'], 5000);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('حداقل مبلغ', $result['text']);
    }

    public function test_verify_and_finalize_zarinpal_paid_credits_wallet(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $transaction = WalletTransaction::query()->create([
            'wallet_id' => Wallet::query()->where('chat_id', (string) self::CHAT)->first()->id,
            'amount' => '25000',
            'operation' => 'INCREASE',
            'chat_id' => (string) self::CHAT,
            'status' => 'PENDING',
            'type' => 'GATEWAY',
            'created_at' => now(),
        ]);
        $order = GatewayOrder::query()->create([
            'token' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'wallet_tx_id' => $transaction->id,
            'gateway' => 'zarinpal',
            'amount_toman' => 25000,
            'amount_sent' => 250000,
            'status' => 'WAITING',
            'authority' => 'test-authority',
            'pay_url' => 'https://id.zarinpal.com/pg/StartPay/test-authority',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \DB::table('panel_settings')->insert([
            ['setting_key' => 'gw_pub_on', 'setting_value' => '1', 'updated_at' => now()],
            ['setting_key' => 'gw_pub_chat', 'setting_value' => '@saleschannel', 'updated_at' => now()],
            ['setting_key' => 'gw_pub_wallet', 'setting_value' => '1', 'updated_at' => now()],
            ['setting_key' => 'gw_pub_footer', 'setting_value' => '0', 'updated_at' => now()],
        ]);
        $service = $this->app->make(OnlineGatewayService::class);
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
            'https://id.zarinpal.com/pg/v4/PaymentVerify' => Http::response([
                'data' => ['code' => 100, 'ref_id' => 'zp-ref-123'],
            ], 200),
        ]);
        $result = $service->verifyAndFinalize($order->id);
        $this->assertSame('PAID', $result['status']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('wallet_transactions', ['status' => 'SUCCESS']);

        $second = $service->verifyAndFinalize($order->id);
        $this->assertSame('PAID', $second['status']);
        $this->assertSame(25000, $this->app->make(WalletService::class)->balance((string) self::CHAT));
        $this->assertDatabaseHas('public_sales_announcements', ['gateway_order_id' => $order->id, 'status' => 'sent']);
        $announcements = Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/sendMessage')
            && $pair[0]['chat_id'] === '@saleschannel');
        $this->assertCount(1, $announcements, 'A duplicate paid callback must not send a second public announcement.');
    }

    public function test_verified_custom_gateway_order_uses_shared_manual_delivery_and_admin_notification(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
            'https://api.zarinpal.com/pg/v4/paymentRequest.json' => Http::response([
                'data' => ['code' => 100, 'authority' => 'custom-gateway-authority'],
            ], 200),
            'https://id.zarinpal.com/pg/v4/PaymentRequest' => Http::response([
                'data' => ['code' => 100, 'authority' => 'custom-gateway-authority'],
            ], 200),
            'https://id.zarinpal.com/pg/v4/PaymentVerify' => Http::response([
                'data' => ['code' => 100, 'ref_id' => 'custom-gateway-ref'],
            ], 200),
        ]);

        $service = $this->app->make(OnlineGatewayService::class);
        $created = $service->createOrder((string) self::CHAT, 'zarinpal', 'buy', [
            'custom_plan' => true,
            'gb' => 10,
            'days' => 30,
            'tier' => 'default',
            'price' => '56000',
            'final_price' => '56000',
        ]);

        $this->assertTrue($created['ok']);
        $payment = Payment::query()->findOrFail((int) $created['order']->payment_id);
        $this->assertSame(10.0, (float) $payment->custom_gb);
        $this->assertSame(30, (int) $payment->custom_days);

        $verified = $service->verifyAndFinalize((int) $created['order']->id);

        $payment->refresh();
        $this->assertSame('PAID', $verified['status']);
        $this->assertSame(PaymentStatus::Paid, $payment->is_paid);
        $this->assertSame(Payment::PROVISIONING_MANUAL_DELIVERY, $payment->provisioning_status);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendMessage')
            && (string) $request['chat_id'] === '1'
            && str_contains((string) $request['reply_markup'], 'customplan_take:'.$payment->id));
    }

    public function test_autotick_sends_late_gateway_payment_to_review_without_crediting_wallet(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit(
            (string) self::CHAT,
            25000,
            WalletTransactionType::Gateway,
        );
        $order = GatewayOrder::query()->create([
            'token' => 'late-autotick-order-1234567890',
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'wallet_tx_id' => $transaction->id,
            'gateway' => 'zarinpal',
            'amount_toman' => 25000,
            'amount_sent' => 250000,
            'status' => 'PENDING',
            'authority' => 'late-autotick-authority',
            'created_at' => now()->subMinutes(50),
            'updated_at' => now()->subMinutes(50),
        ]);
        Http::fake([
            'https://id.zarinpal.com/pg/v4/PaymentVerify' => Http::response([
                'data' => ['code' => 100, 'ref_id' => 'late-autotick-ref'],
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->sweepExpired();

        $this->assertSame(1, $result['review']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'REVIEW', 'ref_id' => 'late-autotick-ref']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'PENDING']);
        $this->assertSame(0, $this->app->make(WalletService::class)->balance((string) self::CHAT));
    }

    public function test_autotick_routes_late_paid_orders_from_all_supported_gateways_to_review(): void
    {
        $this->seedZarinpal();
        $this->seedNextpay();
        $this->seedTetraminator();
        $this->seedTetrapay();
        $this->makeUser();

        $fixtures = [
            ['gateway' => 'zarinpal', 'token' => 'late-zarinpal-autotick-123456', 'authority' => 'late-zp-authority', 'age' => 50],
            ['gateway' => 'nextpay', 'token' => 'late-nextpay-autotick-123456', 'authority' => 'late-np-authority', 'age' => 50],
            ['gateway' => 'tetraminator', 'token' => 'late-tetraminator-autotick-12345', 'authority' => 'late-tetra-payid', 'age' => 70],
            ['gateway' => 'tetrapay', 'token' => 'late-tetrapay-autotick-1234567', 'authority' => 'late-tetrapay-token', 'age' => 50],
        ];
        $orders = [];
        foreach ($fixtures as $fixture) {
            $transaction = $this->app->make(WalletService::class)->createPendingDeposit(
                (string) self::CHAT,
                25000,
                WalletTransactionType::Gateway,
            );
            $orders[$fixture['gateway']] = GatewayOrder::query()->create([
                'token' => $fixture['token'],
                'chat_id' => (string) self::CHAT,
                'kind' => 'wallet',
                'wallet_tx_id' => $transaction->id,
                'gateway' => $fixture['gateway'],
                'amount_toman' => 25000,
                'amount_sent' => 250000,
                'status' => 'PENDING',
                'authority' => $fixture['authority'],
                'created_at' => now()->subMinutes($fixture['age']),
                'updated_at' => now()->subMinutes($fixture['age']),
            ]);
        }

        Http::fake(function (HttpRequest $request) use ($orders) {
            if (str_contains($request->url(), 'PaymentVerify')) {
                return Http::response(['data' => ['code' => 100, 'ref_id' => 'late-zp-ref']], 200);
            }
            if (str_contains($request->url(), 'api.nextpay.ir')) {
                return Http::response(['code' => 0, 'Shaparak_Ref_Id' => 'late-np-ref'], 200);
            }
            if (str_contains($request->url(), 'api.tetraminator.com')) {
                return Http::response(['status' => true, 'payment_status' => 'paid', 'pay_id' => 'late-tetra-payid', 'amount' => 250000], 200);
            }
            if (str_contains($request->url(), 'api.tetra98.com')) {
                $token = $orders['tetrapay']->authority;

                return Http::response(['status' => 'paid', 'token' => $token, 'order_id' => 'GW'.$orders['tetrapay']->token, 'amount' => '250000'], 200);
            }

            return Http::response(['ok' => true, 'result' => true], 200);
        });

        $result = $this->app->make(OnlineGatewayService::class)->sweepExpired(10);

        $this->assertSame(4, $result['review']);
        foreach ($orders as $order) {
            $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'REVIEW']);
            $this->assertDatabaseHas('wallet_transactions', ['id' => $order->wallet_tx_id, 'status' => 'PENDING']);
        }
        $this->assertSame(0, $this->app->make(WalletService::class)->balance((string) self::CHAT));
    }

    public function test_late_payment_add_credits_once_and_notifies_the_customer_once(): void
    {
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit((string) self::CHAT, 25000, WalletTransactionType::Gateway);
        $order = GatewayOrder::query()->create([
            'token' => 'late-credit-idempotent-order-123', 'chat_id' => (string) self::CHAT,
            'kind' => 'wallet', 'wallet_tx_id' => $transaction->id, 'gateway' => 'zarinpal',
            'amount_toman' => 25000, 'amount_sent' => 250000, 'status' => 'REVIEW',
            'authority' => 'late-credit-authority', 'ref_id' => 'late-credit-ref', 'note' => 'late_payment',
            'created_at' => now()->subMinutes(50), 'updated_at' => now(),
        ]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200)]);

        $service = $this->app->make(OnlineGatewayService::class);
        $first = $service->resolveLatePayment((int) $order->id, 'add');
        $second = $service->resolveLatePayment((int) $order->id, 'add');

        $this->assertSame('credited', $first['status']);
        $this->assertSame('already', $second['status']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'CREDITED']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'SUCCESS']);
        $this->assertSame(25000, $this->app->make(WalletService::class)->balance((string) self::CHAT));
        $customerMessages = Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/sendMessage') && (string) $pair[0]['chat_id'] === (string) self::CHAT);
        $this->assertCount(1, $customerMessages);
    }

    public function test_late_payment_skip_closes_finance_without_customer_notification(): void
    {
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit((string) self::CHAT, 25000, WalletTransactionType::Gateway);
        $order = GatewayOrder::query()->create([
            'token' => 'late-skip-order-123456789012', 'chat_id' => (string) self::CHAT,
            'kind' => 'wallet', 'wallet_tx_id' => $transaction->id, 'gateway' => 'zarinpal',
            'amount_toman' => 25000, 'amount_sent' => 250000, 'status' => 'REVIEW',
            'authority' => 'late-skip-authority', 'note' => 'late_payment',
            'created_at' => now()->subMinutes(50), 'updated_at' => now(),
        ]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200)]);

        $result = $this->app->make(OnlineGatewayService::class)->resolveLatePayment((int) $order->id, 'skip');

        $this->assertSame('skipped', $result['status']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'DISMISSED']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'CANCLED_BY_USER']);
        $this->assertCount(0, Http::recorded(), 'Skip is deliberately silent to the customer.');
    }

    public function test_late_payment_callback_is_restricted_to_configured_bot_admins(): void
    {
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit((string) self::CHAT, 25000, WalletTransactionType::Gateway);
        $order = GatewayOrder::query()->create([
            'token' => 'late-unauthorized-order-123456', 'chat_id' => (string) self::CHAT,
            'kind' => 'wallet', 'wallet_tx_id' => $transaction->id, 'gateway' => 'zarinpal',
            'amount_toman' => 25000, 'amount_sent' => 250000, 'status' => 'REVIEW',
            'authority' => 'late-unauthorized-authority', 'note' => 'late_payment',
            'created_at' => now()->subMinutes(50), 'updated_at' => now(),
        ]);
        $update = TelegramUpdate::fromArray([
            'update_id' => 999,
            'callback_query' => [
                'id' => 'late-unauthorized-callback',
                'from' => ['id' => self::CHAT, 'is_bot' => false, 'first_name' => 'Customer'],
                'message' => ['message_id' => 42, 'chat' => ['id' => self::CHAT], 'text' => 'late payment'],
                'data' => 'gw_late:'.$order->id.':add',
            ],
        ]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200)]);

        app(GatewayHandler::class)->handle($update, User::query()->where('chat_id', (string) self::CHAT)->firstOrFail());

        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'REVIEW']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'PENDING']);
    }

    public function test_expiry_sweep_closes_a_definitively_unpaid_invoice_at_the_first_due_sweep(): void
    {
        $this->seedTetraminator();
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit((string) self::CHAT, 25000, WalletTransactionType::Gateway);
        $order = GatewayOrder::query()->create([
            'token' => 'tetra-definitive-unpaid-123456', 'chat_id' => (string) self::CHAT,
            'kind' => 'wallet', 'wallet_tx_id' => $transaction->id, 'gateway' => 'tetraminator',
            'amount_toman' => 25000, 'amount_sent' => 250000, 'status' => 'PENDING',
            'authority' => 'tetra-unpaid-payid', 'created_at' => now()->subMinutes(63), 'updated_at' => now()->subMinutes(63),
        ]);
        Http::fake([
            'https://api.tetraminator.com/v1/payment/inquiry/*' => Http::response(['status' => true, 'payment_status' => 'pending'], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->sweepExpired();

        $this->assertSame(1, $result['expired']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'EXPIRED']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'CANCLED_BY_USER']);
    }

    public function test_expiry_sweep_retries_an_ambiguous_provider_error_for_the_v8_grace_window(): void
    {
        $this->seedTetraminator();
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit((string) self::CHAT, 25000, WalletTransactionType::Gateway);
        $order = GatewayOrder::query()->create([
            'token' => 'tetra-ambiguous-error-123456', 'chat_id' => (string) self::CHAT,
            'kind' => 'wallet', 'wallet_tx_id' => $transaction->id, 'gateway' => 'tetraminator',
            'amount_toman' => 25000, 'amount_sent' => 250000, 'status' => 'PENDING',
            'authority' => 'tetra-error-payid', 'created_at' => now()->subMinutes(65), 'updated_at' => now()->subMinutes(65),
        ]);
        Http::fake([
            'https://api.tetraminator.com/v1/payment/inquiry/*' => Http::response(['status' => false], 503),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->sweepExpired();

        $this->assertSame(0, $result['expired']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'PENDING']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'PENDING']);
    }

    public function test_stale_late_payment_is_reported_to_admin_but_not_messaged_to_customer(): void
    {
        $this->seedTetraminator();
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit((string) self::CHAT, 25000, WalletTransactionType::Gateway);
        $order = GatewayOrder::query()->create([
            'token' => 'tetra-stale-late-payment-12345', 'chat_id' => (string) self::CHAT,
            'kind' => 'wallet', 'wallet_tx_id' => $transaction->id, 'gateway' => 'tetraminator',
            'amount_toman' => 25000, 'amount_sent' => 250000, 'status' => 'PENDING',
            'authority' => 'tetra-stale-payid', 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3),
        ]);
        Http::fake([
            'https://api.tetraminator.com/v1/payment/inquiry/*' => Http::response(['status' => true, 'payment_status' => 'paid', 'pay_id' => 'tetra-stale-payid', 'amount' => 250000], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->sweepExpired();

        $this->assertSame(1, $result['review']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'REVIEW']);
        $customerMessages = Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/sendMessage') && (string) $pair[0]['chat_id'] === (string) self::CHAT);
        $this->assertCount(0, $customerMessages);
    }

    public function test_autotick_recovers_a_missed_paid_admin_notification_once(): void
    {
        $this->makeUser();
        $order = GatewayOrder::query()->create([
            'token' => 'missed-paid-notice-order-123456', 'chat_id' => (string) self::CHAT,
            'kind' => 'wallet', 'gateway' => 'zarinpal', 'amount_toman' => 25000, 'amount_sent' => 250000,
            'status' => 'COMPLETED', 'authority' => 'missed-paid-authority', 'ref_id' => 'missed-paid-ref',
            'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(4), 'paid_at' => now()->subMinutes(4),
        ]);
        Cache::put('connectix:gateway-paid-notify:epoch', now()->subHour()->format('Y-m-d H:i:s'), now()->addDay());
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200)]);

        $service = $this->app->make(OnlineGatewayService::class);
        $service->autoVerifyPending();
        Cache::forget('connectix:gateway-auto-verify:cadence');
        $service->autoVerifyPending();

        $adminMessages = Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/sendMessage') && (string) $pair[0]['chat_id'] === '1');
        $this->assertCount(1, $adminMessages);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'COMPLETED']);
    }

    public function test_public_sales_telegram_failure_never_changes_paid_wallet_settlement(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $transaction = WalletTransaction::query()->create([
            'wallet_id' => Wallet::query()->where('chat_id', (string) self::CHAT)->first()->id,
            'amount' => '25000', 'operation' => 'INCREASE', 'chat_id' => (string) self::CHAT,
            'status' => 'PENDING', 'type' => 'GATEWAY', 'created_at' => now(),
        ]);
        $order = GatewayOrder::query()->create([
            'token' => 'public-failure-order-1234567890', 'chat_id' => (string) self::CHAT,
            'kind' => 'wallet', 'wallet_tx_id' => $transaction->id, 'gateway' => 'zarinpal',
            'amount_toman' => 25000, 'amount_sent' => 250000, 'status' => 'WAITING',
            'authority' => 'public-failure-authority', 'pay_url' => 'https://id.zarinpal.com/pg/StartPay/public-failure-authority',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \DB::table('panel_settings')->insert([
            ['setting_key' => 'gw_pub_on', 'setting_value' => '1', 'updated_at' => now()],
            ['setting_key' => 'gw_pub_chat', 'setting_value' => '@saleschannel', 'updated_at' => now()],
            ['setting_key' => 'gw_pub_wallet', 'setting_value' => '1', 'updated_at' => now()],
            ['setting_key' => 'gw_pub_footer', 'setting_value' => '0', 'updated_at' => now()],
        ]);
        Http::fake([
            'https://id.zarinpal.com/pg/v4/PaymentVerify' => Http::response(['data' => ['code' => 100, 'ref_id' => 'paid-ref']], 200),
            'https://api.telegram.org/*/sendMessage' => Http::response(['ok' => false, 'description' => 'Forbidden'], 403),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->verifyAndFinalize((int) $order->id);

        $this->assertSame('PAID', $result['status']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'SUCCESS']);
        $this->assertSame(25000, $this->app->make(WalletService::class)->balance((string) self::CHAT));
        $this->assertDatabaseHas('public_sales_announcements', ['gateway_order_id' => $order->id, 'status' => 'failed']);
    }

    public function test_verify_and_finalize_unknown_status_returns_failed(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $order = GatewayOrder::query()->create([
            'token' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
            'chat_id' => (string) self::CHAT,
            'kind' => 'buy',
            'gateway' => 'zarinpal',
            'amount_toman' => 25000,
            'amount_sent' => 250000,
            'status' => 'WAITING',
            'authority' => 'test-authority',
            'pay_url' => 'https://id.zarinpal.com/pg/StartPay/test-authority',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $service = $this->app->make(OnlineGatewayService::class);
        Http::fake([
            'https://id.zarinpal.com/pg/v4/PaymentVerify' => Http::response([
                'data' => ['code' => 111],
            ], 200),
        ]);
        $result = $service->verifyAndFinalize($order->id);
        $this->assertSame('PENDING', $result['status']);
    }

    public function test_create_order_links_a_real_pending_payment_for_kind_buy(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $service = $this->app->make(OnlineGatewayService::class);
        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/plans*' => Http::response([
                'groups' => [['name' => 'default']],
                'seller_plan_group' => [[
                    'name' => 'default',
                    'seller_plans' => [[
                        'id' => 11, 'type' => 'Premium', 'is_displayed_in_robot' => true,
                        'group_name_translations' => ['en' => 'default'], 'title' => '(1x) Unlimited-1M',
                        'count_of_devices' => 1, 'sell_price' => '25000',
                    ]],
                ]],
            ], 200),
            'https://id.zarinpal.com/pg/v4/PaymentRequest' => Http::response([
                'data' => ['code' => 100, 'authority' => 'test-authority', 'pay_url' => 'https://id.zarinpal.com/pg/StartPay/test-authority'],
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);
        $result = $service->createOrder((string) self::CHAT, 'zarinpal', 'buy', [
            'price' => '25000',
            'plan' => '11',
            'action' => 'buy',
            'acc' => 'new',
        ], 25000);
        $this->assertTrue($result['ok']);
        $this->assertSame('buy', $result['order']->kind);
        $this->assertNotNull($result['order']->payment_id);
        $this->assertDatabaseHas('payments', [
            'id' => $result['order']->payment_id,
            'method' => 'gateway',
            'plan_id' => '11',
            'is_paid' => null,
        ]);
    }

    public function test_a_verified_gateway_purchase_provisions_the_linked_plan_and_completes_once(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $this->app->make(PanelSettingsService::class)->saveOverrides([
            'gw_pub_on' => '1', 'gw_pub_chat' => '@saleschannel', 'gw_pub_wallet' => '0',
            'gw_pub_amount' => '0', 'gw_pub_footer' => '0',
        ]);
        $service = $this->app->make(OnlineGatewayService::class);

        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/plans*' => Http::response([
                'groups' => [['name' => 'default']],
                'seller_plan_group' => [[
                    'name' => 'default',
                    'seller_plans' => [[
                        'id' => 11, 'type' => 'Premium', 'is_displayed_in_robot' => true,
                        'group_name_translations' => ['en' => 'default'], 'title' => '(1x) Unlimited-1M',
                        'count_of_devices' => 1, 'sell_price' => '25000',
                    ]],
                ]],
            ], 200),
            'https://id.zarinpal.com/pg/v4/PaymentRequest' => Http::response([
                'data' => ['code' => 100, 'authority' => 'purchase-authority', 'pay_url' => 'https://id.zarinpal.com/pg/StartPay/purchase-authority'],
            ], 200),
            'https://id.zarinpal.com/pg/v4/PaymentVerify' => Http::response([
                'data' => ['code' => 100, 'ref_id' => 'purchase-ref-123'],
            ], 200),
            'https://seller-api.connectix.vip/externel/v1/clients/store' => Http::response(['client_id' => 'client-uuid-11'], 200),
            'https://seller-api.connectix.vip/externel/v1/clients/show?id=*' => Http::response([
                'client' => [
                    'id' => 'client-uuid-11',
                    'username' => 'buyer-user',
                    'password' => 'test-pass',
                    'count_of_devices' => 1,
                    'subscription_link' => 'https://sub.example/abc',
                    'plans' => [['name' => '(1x) Unlimited-1M', 'is_active' => true, 'is_in_queue' => false]],
                ],
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $created = $service->createOrder((string) self::CHAT, 'zarinpal', 'buy', [
            'price' => '25000',
            'plan' => '11',
            'action' => 'buy',
            'acc' => 'new',
        ], 25000);

        $this->assertTrue($created['ok']);
        $paymentId = (int) $created['order']->payment_id;
        $settled = $service->verifyAndFinalize((int) $created['order']->id);

        $this->assertSame('PAID', $settled['status']);
        $this->assertDatabaseHas('gateway_orders', [
            'id' => $created['order']->id,
            'status' => 'COMPLETED',
            'payment_id' => $paymentId,
        ]);
        $this->assertDatabaseHas('payments', [
            'id' => $paymentId,
            'method' => 'gateway',
            'plan_id' => '11',
            'client_id' => 'client-uuid-11',
            'is_paid' => '1',
        ]);
        $this->assertDatabaseHas('clients', [
            'id' => 'client-uuid-11',
            'chat_id' => (string) self::CHAT,
        ]);
        $this->assertDatabaseHas('public_sales_announcements', [
            'gateway_order_id' => $created['order']->id,
            'status' => 'sent',
        ]);

        $again = $service->verifyAndFinalize((int) $created['order']->id);
        $this->assertSame('PAID', $again['status']);
        $this->assertSame(1, Client::query()->whereKey('client-uuid-11')->count());
        $salesMessages = Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/sendMessage')
            && ($pair[0]['chat_id'] ?? null) === '@saleschannel');
        $this->assertCount(1, $salesMessages, 'A duplicate paid callback must not publish the same sale twice.');
    }

    public function test_a_failed_gateway_creation_marks_its_pending_wallet_ledger_failed(): void
    {
        $this->seedNextpay();
        $this->makeUser();
        $service = $this->app->make(OnlineGatewayService::class);
        Http::fake([
            'https://api.nextpay.ir/np/gateway/token' => Http::response(['code' => -2], 200),
        ]);

        $result = $service->createOrder((string) self::CHAT, 'nextpay', 'wallet', ['amount' => 50000], 50000);

        $this->assertFalse($result['ok']);
        $this->assertDatabaseHas('wallet_transactions', [
            'chat_id' => (string) self::CHAT,
            'amount' => '50000',
            'type' => 'GATEWAY',
            'status' => 'FAILED',
        ]);
        $this->assertSame(0, GatewayOrder::query()->count());
    }

    public function test_nowpayments_ipn_rechecks_provider_payment_and_recovers_a_stale_processing_order(): void
    {
        $this->seedNowpayments();
        $this->makeUser();
        $wallet = Wallet::query()->where('chat_id', (string) self::CHAT)->firstOrFail();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit(
            (string) self::CHAT,
            200000,
            WalletTransactionType::Gateway,
        );
        $token = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
        $order = GatewayOrder::query()->create([
            'token' => $token,
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'wallet_tx_id' => $transaction->id,
            'gateway' => 'nowpayments',
            'amount_toman' => 200000,
            'amount_sent' => 5.25,
            'usd_amount' => '5.25',
            'authority' => 'invoice-123',
            'status' => 'PROCESSING',
            'created_at' => now(),
            'updated_at' => now()->subMinutes(6),
        ]);

        Http::fake([
            'https://api.nowpayments.io/v1/payment/123456' => Http::response([
                'payment_id' => 123456,
                'payment_status' => 'finished',
                'order_id' => 'GW'.$token,
                'price_currency' => 'usd',
                'price_amount' => 5.25,
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->handleNowPaymentsIpn(
            (int) $order->id,
            $token,
            ['payment_id' => '123456', 'payment_status' => 'finished'],
        );

        $this->assertSame(200, $result['http']);
        $this->assertDatabaseHas('gateway_orders', [
            'id' => $order->id,
            'status' => 'COMPLETED',
            'ref_id' => 'NP123456',
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'id' => $transaction->id,
            'status' => 'SUCCESS',
        ]);
        $this->assertSame(200000, $wallet->fresh()->balanceAmount());
    }

    public function test_nowpayments_ipn_does_not_reclaim_a_recent_processing_order(): void
    {
        $this->seedNowpayments();
        $this->makeUser();
        $wallet = Wallet::query()->where('chat_id', (string) self::CHAT)->firstOrFail();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit(
            (string) self::CHAT,
            200000,
            WalletTransactionType::Gateway,
        );
        $token = 'c1b2c3d4e5f60718293a4b5c6d7e8f90';
        $order = GatewayOrder::query()->create([
            'token' => $token,
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'wallet_tx_id' => $transaction->id,
            'gateway' => 'nowpayments',
            'amount_toman' => 200000,
            'amount_sent' => 5.25,
            'usd_amount' => '5.25',
            'authority' => 'invoice-processing',
            'status' => 'PROCESSING',
            'created_at' => now(),
            'updated_at' => now()->subMinute(),
        ]);

        Http::fake([
            'https://api.nowpayments.io/v1/payment/987654' => Http::response([
                'payment_id' => 987654,
                'payment_status' => 'finished',
                'order_id' => 'GW'.$token,
                'price_currency' => 'usd',
                'price_amount' => 5.25,
            ], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->handleNowPaymentsIpn(
            (int) $order->id,
            $token,
            ['payment_id' => '987654', 'payment_status' => 'finished'],
        );

        $this->assertSame(200, $result['http']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'PROCESSING']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'PENDING']);
        $this->assertSame(0, $wallet->fresh()->balanceAmount());
    }

    public function test_nowpayments_partial_payment_is_sent_to_review_without_wallet_credit(): void
    {
        $this->seedNowpayments();
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit(
            (string) self::CHAT,
            200000,
            WalletTransactionType::Gateway,
        );
        $token = 'b1b2c3d4e5f60718293a4b5c6d7e8f90';
        $order = GatewayOrder::query()->create([
            'token' => $token,
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'wallet_tx_id' => $transaction->id,
            'gateway' => 'nowpayments',
            'amount_toman' => 200000,
            'amount_sent' => 5.25,
            'usd_amount' => '5.25',
            'authority' => 'invoice-456',
            'status' => 'WAITING',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::fake([
            'https://api.nowpayments.io/v1/payment/456789' => Http::response([
                'payment_id' => 456789,
                'payment_status' => 'partially_paid',
                'order_id' => 'GW'.$token,
                'price_currency' => 'usd',
                'price_amount' => 5.25,
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->handleNowPaymentsIpn(
            (int) $order->id,
            $token,
            ['payment_id' => '456789', 'payment_status' => 'partially_paid'],
        );

        $this->assertSame(200, $result['http']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'REVIEW']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'PENDING']);
        $this->assertSame(0, Wallet::query()->where('chat_id', (string) self::CHAT)->firstOrFail()->balanceAmount());
    }

    public function test_nowpayments_ipn_rejects_a_provider_payment_for_another_order(): void
    {
        $this->seedNowpayments();
        $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit(
            (string) self::CHAT,
            200000,
            WalletTransactionType::Gateway,
        );
        $token = 'c1b2c3d4e5f60718293a4b5c6d7e8f90';
        $order = GatewayOrder::query()->create([
            'token' => $token,
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'wallet_tx_id' => $transaction->id,
            'gateway' => 'nowpayments',
            'amount_toman' => 200000,
            'amount_sent' => 5.25,
            'usd_amount' => '5.25',
            'authority' => 'invoice-789',
            'status' => 'WAITING',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::fake([
            'https://api.nowpayments.io/v1/payment/987654' => Http::response([
                'payment_id' => 987654,
                'payment_status' => 'finished',
                'order_id' => 'GWsome-other-order',
                'price_currency' => 'usd',
                'price_amount' => 5.25,
            ], 200),
        ]);

        $result = $this->app->make(OnlineGatewayService::class)->handleNowPaymentsIpn(
            (int) $order->id,
            $token,
            ['payment_id' => '987654'],
        );

        $this->assertSame(400, $result['http']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'WAITING']);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $transaction->id, 'status' => 'PENDING']);
        $this->assertSame(0, Wallet::query()->where('chat_id', (string) self::CHAT)->firstOrFail()->balanceAmount());
    }

    public function test_tetraminator_creates_and_verifies_a_toman_invoice_before_wallet_credit(): void
    {
        config(['app.url' => 'https://connectix.test']);
        $this->seedTetraminator();
        $this->makeUser();

        Http::fake([
            'https://api.tetraminator.com/v1/invoice/create' => Http::response([
                'status' => true,
                'pay_id' => 'pay_123456',
                'payment_link' => 'https://pay.tetraminator.com/pay_123456',
                'mini_app_link' => 'https://t.me/connectixbot?start=tm123456',
            ], 200),
            'https://api.tetraminator.com/v1/payment/inquiry/pay_123456' => Http::response([
                'status' => true,
                'payment_status' => 'paid',
                'pay_id' => 'pay_123456',
                'amount' => 100000,
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $service = $this->app->make(OnlineGatewayService::class);
        $created = $service->createOrder((string) self::CHAT, 'tetraminator', 'wallet', ['amount' => 100000], 100000);

        $this->assertTrue($created['ok']);
        $this->assertSame('pay_123456', $created['order']->authority);
        $this->assertSame(100000, $created['order']->amount_sent);
        $this->assertSame(100000, $created['order']->payable_toman);
        $this->assertSame('https://t.me/connectixbot?start=tm123456', $created['order']->extra_url);
        $expiresAt = Carbon::parse((string) $created['order']->getRawOriginal('gateway_expires_at'), 'Asia/Tehran');
        $createdAt = Carbon::parse((string) $created['order']->getRawOriginal('created_at'), 'Asia/Tehran');
        $this->assertEqualsWithDelta(3600, abs($expiresAt->diffInSeconds($createdAt)), 1);

        $settled = $service->verifyAndFinalize((int) $created['order']->id);

        $this->assertSame('PAID', $settled['status']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $created['order']->id, 'status' => 'COMPLETED']);
        $this->assertSame(100000, $this->app->make(WalletService::class)->balance((string) self::CHAT));
    }

    public function test_tetrapay_creates_a_rial_invoice_and_signed_webhook_triggers_server_verify(): void
    {
        config(['app.url' => 'https://connectix.test']);
        $this->seedTetrapay(['mode' => 'site', 'webhook_secret' => 'tetrapay-hook-secret', 'send_phone' => '0']);
        $this->makeUser();

        Http::fake([
            'https://api.tetra98.com/api/v1/payments' => Http::response([
                'token' => 'tp_token_123456',
                'payment_url' => 'https://pay.tetra98.com/tp_token_123456',
                'bot_payment_url' => 'https://mini.tetra98.com/tp_token_123456',
                'amount' => '500000',
                'payable_amount' => 503000,
                'expires_at' => now()->addMinutes(20)->toIso8601String(),
            ], 201),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $service = $this->app->make(OnlineGatewayService::class);
        $created = $service->createOrder((string) self::CHAT, 'tetrapay', 'wallet', ['amount' => 50000], 50000);

        $this->assertTrue($created['ok']);
        $order = $created['order'];
        $this->assertSame(500000, $order->amount_sent);
        $this->assertSame(50300, $order->payable_toman);
        $this->assertSame('https://mini.tetra98.com/tp_token_123456', $order->extra_url);

        Http::fake([
            'https://api.tetra98.com/api/v1/payments/tp_token_123456/verify' => Http::response([
                'status' => 'paid',
                'token' => 'tp_token_123456',
                'order_id' => 'GW'.$order->token,
                'amount' => '500000',
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $timestamp = (string) time();
        $rawBody = json_encode(['event' => 'payment.paid', 'order_id' => 'GW'.$order->token], JSON_UNESCAPED_SLASHES);
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$rawBody, 'tetrapay-hook-secret');
        $webhook = $service->handleTetraPayWebhook((int) $order->id, (string) $order->token, $rawBody, $signature);

        $this->assertSame(200, $webhook['http']);
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'COMPLETED']);
        $this->assertSame(50000, $this->app->make(WalletService::class)->balance((string) self::CHAT));
    }

    public function test_tetrapay_bot_return_deep_link_is_owned_and_verified_by_start_handler(): void
    {
        $this->seedTetrapay();
        $user = $this->makeUser();
        $transaction = $this->app->make(WalletService::class)->createPendingDeposit(
            (string) self::CHAT,
            50000,
            WalletTransactionType::Gateway,
        );
        $token = 'd1b2c3d4e5f60718293a4b5c6d7e8f90';
        $order = GatewayOrder::query()->create([
            'token' => $token,
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'wallet_tx_id' => $transaction->id,
            'gateway' => 'tetrapay',
            'amount_toman' => 50000,
            'amount_sent' => 500000,
            'status' => 'WAITING',
            'authority' => 'tp_token_987654',
            'pay_url' => 'https://pay.tetra98.com/tp_token_987654',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::fake([
            'https://api.tetra98.com/api/v1/payments/tp_token_987654/verify' => Http::response([
                'status' => 'paid',
                'token' => 'tp_token_987654',
                'order_id' => 'GW'.$token,
                'amount' => '500000',
            ], 200),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $update = TelegramUpdate::fromArray([
            'update_id' => 99001,
            'message' => [
                'message_id' => 7,
                'from' => ['id' => self::CHAT, 'is_bot' => false, 'first_name' => 'Ali'],
                'chat' => ['id' => self::CHAT, 'type' => 'private'],
                'text' => '/start gwpaid-'.$token,
            ],
        ]);
        $handler = $this->app->make(StartHandler::class);

        $this->assertTrue($handler->supports($update, $user));
        $handler->handle($update, $user);

        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'COMPLETED']);
        $this->assertSame(50000, $this->app->make(WalletService::class)->balance((string) self::CHAT));
    }

    public function test_callback_success_path_via_controller(): void
    {
        $this->seedZarinpal();
        $this->makeUser();
        $order = GatewayOrder::query()->create([
            'token' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
            'chat_id' => (string) self::CHAT,
            'kind' => 'wallet',
            'wallet_tx_id' => null,
            'gateway' => 'zarinpal',
            'amount_toman' => 25000,
            'amount_sent' => 250000,
            'status' => 'WAITING',
            'authority' => 'test-authority',
            'pay_url' => 'https://id.zarinpal.com/pg/StartPay/test-authority',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $transaction = WalletTransaction::query()->create([
            'wallet_id' => Wallet::query()->where('chat_id', (string) self::CHAT)->first()->id,
            'amount' => '25000',
            'operation' => 'INCREASE',
            'chat_id' => (string) self::CHAT,
            'status' => 'PENDING',
            'type' => 'GATEWAY',
            'created_at' => now(),
        ]);
        $order->forceFill(['wallet_tx_id' => $transaction->id])->save();
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
            'https://id.zarinpal.com/pg/v4/PaymentVerify' => Http::response([
                'data' => ['code' => 100, 'ref_id' => 'zp-ref-123'],
            ], 200),
        ]);
        $controller = $this->app->make(GatewayCallbackController::class);
        $request = new Request;
        $request->query->set('gw', 'zarinpal');
        $request->query->set('t', 'a1b2c3d4e5f60718293a4b5c6d7e8f90');
        $request->query->set('Authority', 'test-authority');
        $request->query->set('Status', 'OK');
        $request->server->set('QUERY_STRING', 'gw=zarinpal&t=a1b2c3d4e5f60718293a4b5c6d7e8f90&Authority=test-authority&Status=OK');
        $response = $controller($request, $this->app->make(OnlineGatewayService::class));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('پرداخت موفق', $response->getContent());
        $this->assertDatabaseHas('gateway_orders', ['id' => $order->id, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('wallet_transactions', ['status' => 'SUCCESS']);
    }
}
