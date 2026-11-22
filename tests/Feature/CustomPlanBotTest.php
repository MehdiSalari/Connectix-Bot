<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\CustomPlanSetting;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\User;
use App\Services\Connectix\ConnectixPlanBuilder;
use App\Services\Connectix\ConnectixService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\ReceiptService;
use App\Services\Purchase\ClientProvisioner;
use App\Services\Purchase\CustomPlanProvisioningService;
use App\Services\Shop\CustomPlanBotService;
use App\Services\User\UserStateService;
use App\Telegram\Handlers\CustomPlanHandler;
use App\Telegram\TelegramUpdate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CustomPlanBotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        config([
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.connectix.token' => 'panel-token',
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'connectix_bot.admin_ids' => ['123'],
        ]);
    }

    private function createCustomPlanSettings(array $overrides = []): void
    {
        if (! Schema::hasTable('custom_plan_settings')) {
            \Schema::create('custom_plan_settings', function (Blueprint $table) {
                $table->id();
                $table->boolean('is_active')->default(true);
                $table->integer('price_per_gb')->default(5000);
                $table->integer('price_per_day')->default(1000);
                $table->decimal('min_gb', 8, 2)->default(1);
                $table->decimal('max_gb', 8, 2)->default(1000);
                $table->integer('min_days')->default(1);
                $table->integer('max_days')->default(365);
                $table->integer('default_devices')->default(1);
                $table->timestamp('updated_at')->nullable();
            });
        }

        if (Schema::hasTable('payments')) {
            if (! Schema::hasColumn('payments', 'custom_gb')) {
                \Schema::table('payments', function (Blueprint $table) {
                    $table->decimal('custom_gb', 8, 2)->nullable();
                });
            }
            if (! Schema::hasColumn('payments', 'custom_days')) {
                \Schema::table('payments', function (Blueprint $table) {
                    $table->integer('custom_days')->nullable();
                });
            }
        }

        CustomPlanSetting::query()->updateOrCreate(
            ['id' => 1],
            array_merge([
                'is_active' => true,
                'price_per_gb' => 5000,
                'price_per_day' => 1000,
                'min_gb' => 1,
                'max_gb' => 1000,
                'min_days' => 1,
                'max_days' => 365,
                'default_devices' => 1,
            ], $overrides)
        );
    }

    public function test_pricefor_math(): void
    {
        $this->createCustomPlanSettings([
            'price_per_gb' => 5000,
            'price_per_day' => 1000,
            'min_gb' => 1,
            'max_gb' => 1000,
            'min_days' => 1,
            'max_days' => 365,
        ]);

        $result = CustomPlanBotService::priceFor(10, 30);
        $this->assertTrue($result['ok']);
        $this->assertSame(10 * 5000 + 30 * 1000, $result['total']);
    }

    public function test_fractional_gb_and_tier_prices_match_v8_rounding(): void
    {
        $this->createCustomPlanSettings([
            'price_per_gb' => 5000,
            'price_per_day' => 1000,
            'price_per_gb_eco' => 3500,
            'price_per_day_eco' => 700,
        ]);

        $special = CustomPlanBotService::priceFor(2.5, 30, 'default');
        $economic = CustomPlanBotService::priceFor(2.5, 30, 'Economic');

        $this->assertTrue($special['ok']);
        $this->assertSame(43000, $special['total']);
        $this->assertTrue($economic['ok']);
        $this->assertSame(30000, $economic['total']);
        $this->assertSame(2.5, $special['gb']);
    }

    public function test_days_must_be_one_of_the_configured_presets(): void
    {
        $this->createCustomPlanSettings([
            'min_days' => 1,
            'max_days' => 365,
            'days_options' => [7, 14, 30],
        ]);

        $result = CustomPlanBotService::priceFor(10, 13);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('از ابتدا شروع کنید', $result['error']);
    }

    public function test_disabled_tier_is_not_sellable(): void
    {
        $this->createCustomPlanSettings(['eco_active' => false]);

        $result = CustomPlanBotService::priceFor(10, 30, 'Economic');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('در دسترس نیست', $result['error']);
    }

    public function test_validation_rejects_gb_below_min_gb_with_fork_error(): void
    {
        $this->createCustomPlanSettings([
            'min_gb' => 5,
            'max_gb' => 100,
            'min_days' => 1,
            'max_days' => 365,
        ]);

        $result = CustomPlanBotService::priceFor(1, 30);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('حداقل حجم', $result['error']);
    }

    public function test_validation_rejects_gb_above_max_gb(): void
    {
        $this->createCustomPlanSettings([
            'min_gb' => 1,
            'max_gb' => 10,
            'min_days' => 1,
            'max_days' => 365,
        ]);

        $result = CustomPlanBotService::priceFor(20, 30);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('حداکثر حجم', $result['error']);
    }

    public function test_validation_rejects_days_above_max_days(): void
    {
        $this->createCustomPlanSettings([
            'min_gb' => 1,
            'max_gb' => 100,
            'min_days' => 1,
            'max_days' => 30,
        ]);

        $result = CustomPlanBotService::priceFor(10, 60);
        $this->assertFalse($result['ok']);
        $this->assertNotNull($result['error']);
    }

    public function test_settings_disabled_returns_fork_refusal(): void
    {
        $this->createCustomPlanSettings([
            'is_active' => false,
        ]);

        $result = CustomPlanBotService::priceFor(10, 30);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('غیرفعال', $result['error']);
    }

    public function test_custom_plan_gb_text_moves_the_user_to_configured_day_choices(): void
    {
        $this->createCustomPlanSettings();
        $this->makeUser('1001', 'Test');
        $user = User::where('chat_id', '1001')->first();
        $state = app(UserStateService::class);
        $state->set($user, [
            'action' => 'custom_plan_gb',
            'tier' => 'default',
        ]);
        $handler = app(CustomPlanHandler::class);
        $update = TelegramUpdate::fromArray([
            'message' => [
                'chat' => ['id' => 1001, 'type' => 'private'],
                'from' => ['id' => 1001],
                'text' => '10',
            ],
        ]);
        $handler->handle($update, $user);
        $user->refresh();
        $st = $state->get($user);
        $this->assertNotNull($st);
        $this->assertSame('custom_plan_days_pick', $st['action']);
        $this->assertSame(10, $st['gb']);
        $this->assertSame('default', $st['tier']);
    }

    public function test_custom_plan_summary_offers_payment_methods_and_card_receipt_creates_custom_payment(): void
    {
        $this->createCustomPlanSettings();
        $this->makeUser('1002', 'Test2');
        $user = User::where('chat_id', '1002')->first();
        $state = app(UserStateService::class);
        $state->set($user, [
            'action' => 'custom_plan_confirm',
            'custom_plan' => true,
            'acc' => 'new',
            'plan' => 'custom',
            'gb' => 10,
            'days' => 30,
            'final_price' => 56000,
            'tier' => 'Economic',
        ]);
        $handler = app(CustomPlanHandler::class);
        $update = TelegramUpdate::fromArray([
            'callback_query' => [
                'id' => 'cb2',
                'data' => 'customplan_confirm',
                'message' => [
                    'chat' => ['id' => 1002],
                    'message_id' => 124,
                    'text' => 'test',
                ],
                'from' => ['id' => 1002],
            ],
        ]);
        $handler->handle($update, $user);
        $this->assertDatabaseCount('payments', 0);

        $cardUpdate = TelegramUpdate::fromArray([
            'callback_query' => [
                'id' => 'cb-card',
                'data' => 'customplan_card',
                'message' => ['chat' => ['id' => 1002], 'message_id' => 125, 'text' => 'test'],
                'from' => ['id' => 1002],
            ],
        ]);
        $handler->handle($cardUpdate, $user);
        $user->refresh();
        $receiptState = $state->get($user);
        $this->assertSame('card', $receiptState['pay']);
        $this->assertTrue($receiptState['custom_plan']);

        $payment = app(ReceiptService::class)->submitPurchase($user, $receiptState, 'telegram-file-id');
        $this->assertNotNull($payment);
        $paymentRow = DB::table('payments')->where('id', $payment->id)->first();
        $this->assertNotNull($paymentRow);
        $this->assertSame('card', $paymentRow->method);
        $this->assertNull($paymentRow->is_paid);
        $this->assertSame('Economic', $paymentRow->custom_group);
        $this->assertSame(10.0, (float) $paymentRow->custom_gb);
        $this->assertSame(30, (int) $paymentRow->custom_days);
    }

    public function test_cancel_clears_state(): void
    {
        $this->createCustomPlanSettings();
        $this->makeUser('1003', 'Test3');
        $user = User::where('chat_id', '1003')->first();
        $state = app(UserStateService::class);
        $state->set($user, [
            'action' => 'customplan_pending',
            'gb' => 5,
            'days' => 10,
        ]);
        $handler = app(CustomPlanHandler::class);
        $update = TelegramUpdate::fromArray([
            'callback_query' => [
                'id' => 'cb3',
                'data' => 'customplan_cancel',
                'message' => [
                    'chat' => ['id' => 1003],
                    'message_id' => 125,
                    'text' => 'test',
                ],
                'from' => ['id' => 1003],
            ],
        ]);
        $handler->handle($update, $user);
        $user->refresh();
        $st = $state->get($user);
        $this->assertNull($st);
    }

    public function test_custom_plan_falls_back_to_paid_manual_delivery_and_cannot_be_reprovisioned(): void
    {
        $this->createCustomPlanSettings();
        $user = $this->makeUser('1004', 'Manual buyer');
        $payment = app(PaymentService::class)->create(
            chatId: $user->chat_id,
            clientId: Payment::NEW_CLIENT,
            planId: 'custom',
            price: '56000',
            method: PaymentMethod::Wallet,
            status: PaymentStatus::Pending,
        );
        $payment->forceFill(['custom_gb' => 10, 'custom_days' => 30, 'custom_group' => 'default'])->save();

        $resolver = $this->mock(CustomPlanProvisioningService::class);
        $resolver->shouldReceive('resolve')->once()->andReturn([
            'status' => 'manual',
            'reason' => 'No supported automatic panel is selected.',
        ]);

        $result = app(ClientProvisioner::class)->provision($payment->fresh());

        $this->assertTrue($result->awaitsManualDelivery());
        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->is_paid);
        $this->assertSame(Payment::PROVISIONING_MANUAL_DELIVERY, $payment->provisioning_status);
        $this->assertSame(Payment::PROVISIONING_STAGE_AWAITING_MANUAL_DELIVERY, $payment->provisioning_stage);

        $again = app(ClientProvisioner::class)->provision($payment->fresh());
        $this->assertTrue($again->isAlreadyDecided());
        $this->assertSame(Payment::PROVISIONING_MANUAL_DELIVERY, $payment->fresh()->provisioning_status);
    }

    public function test_connectix_plan_builder_creates_and_persists_a_seller_pinned_plan(): void
    {
        $seller = $this->addConnectixSeller();
        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/plans?is_archived=false' => Http::response([
                'seller_plan_group' => [['name' => 'default', 'seller_plans' => []]],
            ], 200),
            'https://seller-api.connectix.vip/externel/v1/plans/options' => Http::response([
                'groups' => [['id' => 5, 'name' => 'default']],
                'credit_times' => [[
                    'id' => 9,
                    'period' => 1,
                    'period_unit' => 'month',
                    'days_count' => 30,
                    'max_traffic_amount' => 100,
                    'gift_days' => 0,
                ]],
            ], 200),
            'https://seller-api.connectix.vip/externel/v1/plans/check-price' => Http::response(['price' => 10, 'title' => 'Custom 10GB'], 200),
            'https://seller-api.connectix.vip/externel/v1/plans/store' => Http::response([
                'plan' => ['id' => 'seller-plan-10', 'title' => 'Custom 10GB'],
            ], 200),
        ]);

        $result = app(ConnectixPlanBuilder::class)->create('default', 10, 30, 1);

        $this->assertSame('ready', $result['status']);
        $this->assertSame('seller-plan-10', $result['plan']['id']);
        $this->assertSame($seller->id, $result['plan']['_panel_id']);
        $this->assertDatabaseHas('custom_plan_plan_registry', [
            'seller_panel_id' => $seller->id,
            'seller_plan_id' => 'seller-plan-10',
            'created_by_builder' => true,
            'status' => 'ready',
        ]);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/plans/store')
            && $request->data()['credit_time_id'] === 9
            && $request->data()['traffic_amount'] === 10.0
            && $request->data()['sell_price'] === 120
            && $request->data()['net_profit'] === 120);
    }

    public function test_ambiguous_seller_plan_store_is_reconciled_once_then_paused_for_review(): void
    {
        $this->addConnectixSeller();
        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/plans?is_archived=false' => Http::response([
                'seller_plan_group' => [['name' => 'default', 'seller_plans' => []]],
            ], 200),
            'https://seller-api.connectix.vip/externel/v1/plans/options' => Http::response([
                'groups' => [['id' => 5, 'name' => 'default']],
                'credit_times' => [[
                    'id' => 9,
                    'period' => 1,
                    'period_unit' => 'month',
                    'days_count' => 30,
                    'max_traffic_amount' => 100,
                    'gift_days' => 0,
                ]],
            ], 200),
            'https://seller-api.connectix.vip/externel/v1/plans/check-price' => Http::response(['price' => 10], 200),
            'https://seller-api.connectix.vip/externel/v1/plans/store' => Http::response(['error' => 'upstream unavailable'], 500),
        ]);

        $result = app(ConnectixPlanBuilder::class)->create('default', 10, 30, 1);

        $this->assertSame('manual_review', $result['status']);
        $this->assertDatabaseHas('custom_plan_plan_registry', [
            'request_key' => hash('sha256', 'default|10.00|30|1'),
            'status' => 'manual_review',
        ]);
        $storeRequests = Http::recorded()->filter(fn ($pair): bool => str_ends_with($pair[0]->url(), '/plans/store'));
        $this->assertCount(1, $storeRequests, 'an ambiguous seller-plan POST must never be retried');
    }

    public function test_custom_plan_client_creation_stays_on_the_seller_that_owns_the_plan(): void
    {
        $seller = $this->addConnectixSeller();
        Panel::query()->create([
            'name' => 'Second seller',
            'type' => 'connectix',
            'base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'secret' => Crypt::encryptString('second-seller-token'),
            'extra' => [],
            'is_active' => true,
            'priority' => 1,
        ]);
        Http::fake(['*' => Http::response(['client_id' => 'custom-client-1'], 200)]);

        $result = app(ConnectixService::class)->createClient(
            name: 'Custom buyer',
            chatId: '1005',
            telegramUsername: null,
            planId: 'seller-plan-10',
            originPanelId: (int) $seller->id,
            planTitle: 'Custom 10GB',
            pinOriginSeller: true,
        );

        $this->assertSame('custom-client-1', $result['client_id']);
        $writes = Http::recorded()->filter(fn ($pair): bool => str_ends_with($pair[0]->url(), '/clients/store'));
        $this->assertCount(1, $writes, 'custom plans are not portable to another seller by title alone');
        $this->assertSame(['Bearer custom-plan-test-token'], $writes->first()[0]->header('Authorization'));
        $this->assertDatabaseHas('connectix_owner', ['client_id' => 'custom-client-1', 'panel_id' => $seller->id]);
    }

    private function addConnectixSeller(): Panel
    {
        return Panel::query()->create([
            'name' => 'Custom-plan seller',
            'type' => 'connectix',
            'base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'secret' => Crypt::encryptString('custom-plan-test-token'),
            'extra' => [],
            'is_active' => true,
            'priority' => 0,
        ]);
    }

    private function makeUser(string $chatId, ?string $name = 'Test'): User
    {
        return User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => 'tg_'.$chatId,
            'name' => $name,
            'created_at' => now(),
        ]);
    }
}
