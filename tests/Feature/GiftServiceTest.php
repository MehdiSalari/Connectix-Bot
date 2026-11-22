<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\WalletTransactionType;
use App\Models\Client;
use App\Models\GiftAttempt;
use App\Models\GiftCode;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Connectix\ConnectixService;
use App\Services\Features\GiftService;
use App\Services\Features\PostConfigService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Plan\PlanService;
use App\Services\Resellers\ResellerService;
use App\Services\Telegram\SubscriptionQrDeliveryService;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class GiftServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token', 'connectix_bot.admin_ids' => ['100']]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200)]);
    }

    private function user(string $chatId = '9001'): User
    {
        return User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => 'tg-'.$chatId,
            'name' => 'Gift User',
            'test' => false,
        ]);
    }

    private function plan(): array
    {
        return [
            'id' => 'plan-1',
            'title' => '(1x) 30GB-1M',
            'sell_price' => '100000',
            'type' => 'Premium',
            'is_displayed_in_robot' => true,
            'is_manual' => false,
            'is_cx_custom' => false,
        ];
    }

    private function payload(): array
    {
        return ['seller_plan_group' => [['seller_plans' => [$this->plan()]]]];
    }

    public function test_gift_catalog_excludes_free_custom_and_manual_plans_but_admin_can_issue_hidden_paid_plans(): void
    {
        $visible = $this->plan();
        $hidden = array_merge($this->plan(), ['id' => 'hidden-plan', 'is_displayed_in_robot' => false]);
        $free = array_merge($this->plan(), ['id' => 'free-plan', 'type' => 'Free']);
        $custom = array_merge($this->plan(), ['id' => 'custom-plan', 'is_cx_custom' => true]);
        $manual = array_merge($this->plan(), ['id' => 'manual-plan', 'is_manual' => true]);
        $missingId = array_merge($this->plan(), ['id' => '']);
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->twice()->andReturn([
            'seller_plan_group' => [['seller_plans' => [$visible, $hidden, $free, $custom, $manual, $missingId]]],
        ]);

        $service = $this->service($plans);

        $this->assertSame(['plan-1'], array_column($service->publicPlans(), 'id'));
        $this->assertSame(['plan-1', 'hidden-plan'], array_column($service->adminPlans(), 'id'));
    }

    private function service(?PlanService $plans = null, ?ConnectixService $connectix = null): GiftService
    {
        return new GiftService(
            $plans ?? Mockery::mock(PlanService::class),
            $connectix ?? Mockery::mock(ConnectixService::class),
            app(WalletService::class),
            app(ResellerService::class),
            app(TelegramService::class),
            app(SubscriptionQrDeliveryService::class),
            app(PostConfigService::class),
            app(PanelSettingsService::class),
            app(UserStateService::class),
        );
    }

    private function gift(array $overrides = []): GiftCode
    {
        return GiftCode::query()->create(array_merge([
            'code' => 'AIRO-ABCD-EFGH',
            'plan_id' => 'plan-1',
            'plan_title' => '30GB یک ماهه',
            'price' => 100000,
            'source' => 'user',
            'buyer_chat_id' => '9001',
            'status' => GiftCode::ACTIVE,
            'expires_at' => now()->addDays(30),
        ], $overrides));
    }

    public function test_wallet_purchase_creates_one_code_and_one_ledger_debit_even_when_callback_is_replayed(): void
    {
        $user = $this->user();
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '150000']);
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->twice()->andReturn($this->payload());
        $plans->shouldReceive('parsePlanTitle')->once()->andReturn(['text' => '۳۰ گیگ یک ماهه']);
        $service = $this->service($plans);

        $first = $service->callback($user, 'pay:plan-1:100000', 'same-telegram-update');
        $second = $service->callback($user, 'pay:plan-1:100000', 'same-telegram-update');

        $this->assertStringContainsString('AIRO-', $first['text']);
        $this->assertSame($first['text'], $second['text']);
        $this->assertSame(50000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(1, GiftCode::query()->count());
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransactionType::Gift->value)->count());
    }

    public function test_purchase_rejects_a_stale_price_without_debiting_wallet(): void
    {
        $user = $this->user();
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '150000']);
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->once()->andReturn($this->payload());

        $screen = $this->service($plans)->callback($user, 'pay:plan-1:90000', 'request-key');

        $this->assertStringContainsString('قیمت این پلن تغییر کرده است', $screen['text']);
        $this->assertSame(150000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(0, GiftCode::query()->count());
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_purchase_with_insufficient_wallet_does_not_create_a_code_or_ledger_entry(): void
    {
        $user = $this->user();
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '5000']);
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->once()->andReturn($this->payload());

        $screen = $this->service($plans)->callback($user, 'pay:plan-1:100000', 'request-key');

        $this->assertStringContainsString('موجودی کیف پول کافی نیست', $screen['text']);
        $this->assertSame(5000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(0, GiftCode::query()->count());
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_cancelling_an_unused_user_code_refunds_once_and_cannot_be_replayed(): void
    {
        $this->user();
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '0']);
        $gift = $this->gift();
        $service = $this->service();

        [$firstOk] = $service->cancelCode((int) $gift->id, true);
        [$secondOk] = $service->cancelCode((int) $gift->id, true);

        $this->assertTrue($firstOk);
        $this->assertFalse($secondOk);
        $this->assertSame(GiftCode::CANCELLED, $gift->fresh()->status);
        $this->assertSame(100000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransactionType::GiftRefund->value)->count());
    }

    public function test_processing_code_cannot_be_cancelled_or_refunded(): void
    {
        $this->user();
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '0']);
        $gift = $this->gift(['status' => GiftCode::PROCESSING, 'redeemed_by' => '9002']);

        [$ok] = $this->service()->cancelCode((int) $gift->id, true);

        $this->assertFalse($ok);
        $this->assertSame(GiftCode::PROCESSING, $gift->fresh()->status);
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
    }

    public function test_successful_redemption_creates_client_and_consumes_code_once(): void
    {
        $receiver = $this->user('9002');
        $gift = $this->gift();
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->once()->andReturn($this->payload());
        $plans->shouldReceive('parsePlanTitle')->once()->andReturn(['text' => '۳۰ گیگ یک ماهه']);
        $connectix = Mockery::mock(ConnectixService::class);
        $connectix->shouldReceive('createClient')->once()->andReturn(['client_id' => 'gift-client-1']);
        $connectix->shouldReceive('getClientData')->once()->andReturn([
            'username' => 'gift-user',
            'password' => 'gift-pass',
            'count_of_devices' => 2,
            'subscription_link' => '',
            'plans' => [],
        ]);

        $screen = $this->service($plans, $connectix)->callback($receiver, 'claim:'.$gift->code, 'claim-update');

        $this->assertStringContainsString('هدیه شما فعال شد', $screen['text']);
        $this->assertSame(GiftCode::REDEEMED, $gift->fresh()->status);
        $this->assertSame('9002', $gift->fresh()->redeemed_by);
        $this->assertSame('gift-client-1', $gift->fresh()->client_id);
        $this->assertDatabaseHas('clients', ['id' => 'gift-client-1', 'chat_id' => '9002', 'username' => 'gift-user']);

        // A different Telegram update cannot create a second account from a consumed code.
        $again = $this->service()->callback($receiver, 'claim:'.$gift->code, 'claim-update-2');
        $this->assertStringContainsString('قبلاً برای شما فعال شده', $again['text']);
    }

    public function test_ambiguous_create_timeout_moves_code_to_manual_review_and_never_retries_post(): void
    {
        $receiver = $this->user('9002');
        $gift = $this->gift();
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->once()->andReturn($this->payload());
        $plans->shouldReceive('parsePlanTitle')->never();
        $connectix = Mockery::mock(ConnectixService::class);
        $connectix->shouldReceive('createClient')->once()->andThrow(new \RuntimeException('ambiguous timeout'));
        $service = $this->service($plans, $connectix);

        $service->callback($receiver, 'claim:'.$gift->code, 'claim-update');
        $again = $service->callback($receiver, 'claim:'.$gift->code, 'claim-update-2');

        $this->assertSame(GiftCode::MANUAL_REVIEW, $gift->fresh()->status);
        $this->assertSame('9002', $gift->fresh()->redeemed_by);
        $this->assertStringContainsString('بررسی پشتیبانی', $again['text']);
        $this->assertSame(0, Client::query()->count());
    }

    public function test_definite_panel_rejection_reopens_code_without_refund_or_duplicate_account(): void
    {
        $receiver = $this->user('9002');
        $gift = $this->gift();
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->once()->andReturn($this->payload());
        $connectix = Mockery::mock(ConnectixService::class);
        $connectix->shouldReceive('createClient')->once()->andThrow(new PanelDriverException('invalid plan', 422, false));

        $screen = $this->service($plans, $connectix)->callback($receiver, 'claim:'.$gift->code, 'claim-update');

        $this->assertStringContainsString('کد شما سوخت نشده', $screen['text']);
        $this->assertSame(GiftCode::ACTIVE, $gift->fresh()->status);
        $this->assertNull($gift->fresh()->redeemed_by);
        $this->assertNull($gift->fresh()->redeemed_at);
        $this->assertSame(0, Client::query()->count());
    }

    public function test_stale_redemption_claim_is_frozen_for_manual_review_without_retry(): void
    {
        $this->user('9002');
        $gift = $this->gift([
            'status' => GiftCode::PROCESSING,
            'redeemed_by' => '9002',
            'redeem_token' => (string) Str::uuid(),
            'provisioning_stage' => 'creating',
            'processing_started_at' => now()->subMinutes(20),
        ]);

        $this->assertSame(1, $this->service()->reconcileStaleClaims());
        $this->assertSame(GiftCode::MANUAL_REVIEW, $gift->fresh()->status);
        $this->assertSame(0, $this->service()->reconcileStaleClaims());
    }

    public function test_manual_review_can_be_completed_without_a_new_remote_create(): void
    {
        $this->user('9002');
        $gift = $this->gift([
            'status' => GiftCode::MANUAL_REVIEW,
            'redeemed_by' => '9002',
            'redeem_token' => (string) Str::uuid(),
            'provisioning_stage' => 'manual_review',
        ]);

        [$ok] = $this->service()->resolveManualReview((int) $gift->id, 'complete', 'operator-found-client');

        $this->assertTrue($ok);
        $this->assertSame(GiftCode::REDEEMED, $gift->fresh()->status);
        $this->assertSame('operator-found-client', $gift->fresh()->client_id);
        $this->assertSame('manual_delivery', $gift->fresh()->provisioning_stage);
        $this->assertNotNull($gift->fresh()->redeemed_at);
        $this->assertSame(0, Client::query()->count());
    }

    public function test_manual_review_can_be_released_only_after_operator_confirms_no_remote_account(): void
    {
        $this->user('9002');
        $gift = $this->gift([
            'status' => GiftCode::MANUAL_REVIEW,
            'redeemed_by' => '9002',
            'client_id' => 'unknown-client',
            'redeem_token' => (string) Str::uuid(),
            'provisioning_stage' => 'manual_review',
        ]);

        [$ok] = $this->service()->resolveManualReview((int) $gift->id, 'release');

        $this->assertTrue($ok);
        $this->assertSame(GiftCode::ACTIVE, $gift->fresh()->status);
        $this->assertNull($gift->fresh()->redeemed_by);
        $this->assertNull($gift->fresh()->client_id);
        $this->assertNull($gift->fresh()->redeem_token);
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_manual_review_refund_is_atomic_and_exactly_once(): void
    {
        $this->user('9002');
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '0']);
        $gift = $this->gift([
            'status' => GiftCode::MANUAL_REVIEW,
            'redeemed_by' => '9002',
            'redeem_token' => (string) Str::uuid(),
            'provisioning_stage' => 'manual_review',
        ]);
        $service = $this->service();

        [$first] = $service->resolveManualReview((int) $gift->id, 'refund');
        [$second] = $service->resolveManualReview((int) $gift->id, 'refund');

        $this->assertTrue($first);
        $this->assertFalse($second);
        $this->assertSame(GiftCode::CANCELLED, $gift->fresh()->status);
        $this->assertNotNull($gift->fresh()->refunded_at);
        $this->assertSame(100000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransactionType::GiftRefund->value)->count());
    }

    public function test_invalid_codes_are_rate_limited_and_personal_message_is_owner_only(): void
    {
        $buyer = $this->user('9001');
        $state = app(UserStateService::class);
        $state->set($buyer, ['action' => 'gift_code']);
        $service = $this->service();
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $service->handleCodeInput($buyer, 'NOT-A-GIFT');
        }
        $blocked = $service->handleCodeInput($buyer, 'NOT-A-GIFT');
        $this->assertStringContainsString('تلاش‌های ناموفق زیاد', $blocked['text']);
        $this->assertSame(6, GiftAttempt::query()->count());

        $gift = $this->gift();
        $service->callback($buyer, 'msg:'.$gift->id, 'msg-update');
        $service->handleMessageInput($buyer, 'تولدت مبارک');
        $this->assertSame('تولدت مبارک', $gift->fresh()->message);

        $other = $this->user('9002');
        app(UserStateService::class)->set($other, ['action' => 'gift_msg', 'id' => $gift->id]);
        $service->handleMessageInput($other, 'تغییر غیرمجاز');
        $this->assertSame('تولدت مبارک', $gift->fresh()->message);
    }

    public function test_code_normalization_supports_persian_and_arabic_digits_and_expired_codes_stay_unredeemed(): void
    {
        $user = $this->user('9002');
        $service = $this->service();
        $this->assertSame('AIRO-1234-5678', $service->normalizeCode('airo ۱۲۳۴ ٥٦٧٨'));
        $gift = $this->gift(['expires_at' => now()->subMinute()]);

        $screen = $service->handleDeepLink($user, $gift->code);

        $this->assertStringContainsString('مهلت استفاده از این کد تمام شده', $screen['text']);
        $this->assertSame(GiftCode::ACTIVE, $gift->fresh()->status);
        $this->assertNull($gift->fresh()->redeemed_by);
    }

    public function test_admin_can_issue_batch_codes_and_admin_code_has_no_wallet_refund(): void
    {
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->once()->andReturn($this->payload());
        $plans->shouldReceive('parsePlanTitle')->times(3)->andReturn(['text' => '۳۰ گیگ یک ماهه']);
        $service = $this->service($plans);

        [$ok, $message, $codes] = $service->adminCreate('plan-1', 3, 'campaign-2026', 0);

        $this->assertTrue($ok);
        $this->assertCount(3, $codes);
        $this->assertSame(3, GiftCode::query()->where('source', 'admin')->count());
        $gift = GiftCode::query()->first();
        $this->assertSame(0, $gift->price);
        $this->assertNull($gift->expires_at);
        [$cancelled] = $service->cancelCode((int) $gift->id, true);
        $this->assertTrue($cancelled);
        $this->assertSame(0, WalletTransaction::query()->count());
    }
}
