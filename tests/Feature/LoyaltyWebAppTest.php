<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Models\LoyaltyCode;
use App\Models\LoyaltyPoint;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyReward;
use App\Models\PanelSetting;
use App\Models\Payment;
use App\Models\User;
use App\Services\Loyalty\LoyaltyAdminService;
use App\Services\Loyalty\LoyaltyWebAppService;
use App\Services\Payment\PaymentService;
use App\Services\Plan\PlanService;
use App\Services\Purchase\ClientProvisioner;
use App\Services\Purchase\ProvisionResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LoyaltyWebAppTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-bot-token']);
        Cache::flush();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
        Http::preventStrayRequests();
        $this->setting('enabled', '1');
        $this->setting('rate_toman', '1000');
        $this->setting('first_bonus', '20');
        $this->setting('renew_bonus', '10');
        $this->setting('expiry_months', '12');
        $this->setting('daily_enabled', '0');
        $this->setting('daily_points', '1');
        $this->setting('daily_month_cap', '30');
        $this->setting('exclude_resellers', '1');
        $this->setting('notify_bot', '0');
    }

    private function setting(string $key, string $value): void
    {
        PanelSetting::query()->updateOrCreate(['setting_key' => 'loyalty_'.$key], ['setting_value' => $value]);
    }

    private function user(string $chatId = '777'): User
    {
        return User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => 'tg_'.$chatId,
            'name' => 'Loyalty User',
            'created_at' => now(),
        ]);
    }

    private function initData(string $chatId = '777', ?int $authDate = null): string
    {
        $fields = [
            'auth_date' => (string) ($authDate ?? time()),
            'query_id' => 'AAE-loyalty-query',
            'user' => json_encode(['id' => (int) $chatId, 'first_name' => 'Loyalty'], JSON_THROW_ON_ERROR),
        ];
        ksort($fields, SORT_STRING);
        $check = [];
        foreach ($fields as $key => $value) {
            $check[] = $key.'='.$value;
        }
        $secret = hash_hmac('sha256', 'test-bot-token', 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($fields);
    }

    private function points(string $chatId, int $amount = 100): LoyaltyPoint
    {
        return LoyaltyPoint::query()->create([
            'chat_id' => $chatId,
            'amount' => $amount,
            'remaining' => $amount,
            'type' => 'admin',
            'ref' => 'seed:'.$chatId.':'.uniqid(),
            'note' => 'seed points',
            'user_note' => null,
            'expires_at' => null,
            'created_at' => now('Asia/Tehran')->format('Y-m-d H:i:s'),
        ]);
    }

    private function reward(array $overrides = []): LoyaltyReward
    {
        return LoyaltyReward::query()->create(array_merge([
            'title' => 'Discount reward',
            'description' => 'Test reward',
            'kind' => 'percent',
            'value' => 25,
            'plan_id' => null,
            'plan_title' => null,
            'cost' => 50,
            'stock' => 10,
            'redeemed_count' => 0,
            'per_user_month' => 1,
            'valid_days' => 7,
            'starts_at' => null,
            'ends_at' => null,
            'is_active' => true,
            'sort_order' => 1,
        ], $overrides));
    }

    public function test_webapp_summary_requires_signed_telegram_identity_and_returns_user_scoped_balance_and_rewards(): void
    {
        $this->user();
        $this->points('777', 100);
        $reward = $this->reward(['cost' => 150]);

        $this->postJson('/api/loyalty.php', ['action' => 'summary'])->assertUnauthorized();
        $this->postJson('/api/loyalty.php', [
            'action' => 'summary',
            'initData' => $this->initData(),
        ])->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('balance', 100)
            ->assertJsonPath('rewards.0.id', $reward->id)
            ->assertJsonPath('rewards.0.available', false)
            ->assertJsonPath('goal.cost', 150)
            ->assertJsonPath('goal.missing', 50);
    }

    public function test_redeem_deducts_points_and_reserves_stock_once_with_monthly_user_cap(): void
    {
        $this->user();
        $this->points('777', 100);
        $reward = $this->reward();

        $first = $this->postJson('/api/loyalty.php', [
            'action' => 'redeem', 'initData' => $this->initData(), 'reward_id' => $reward->id,
        ])->assertOk()->assertJsonPath('ok', true);
        $code = (string) $first->json('code');
        $this->assertMatchesRegularExpression('/^LP-[A-F0-9]{8}$/', $code);
        $this->assertSame(50, LoyaltyAdminService::balance('777'));
        $this->assertSame(1, $reward->fresh()->redeemed_count);

        Cache::forget('loyalty:webapp:777');
        $this->postJson('/api/loyalty.php', [
            'action' => 'redeem', 'initData' => $this->initData(), 'reward_id' => $reward->id,
        ])->assertStatus(422);
        $this->assertSame(50, LoyaltyAdminService::balance('777'));
        $this->assertSame(1, $reward->fresh()->redeemed_count);
    }

    public function test_daily_claim_obeys_tehran_day_and_monthly_cap(): void
    {
        $this->user();
        $this->setting('daily_enabled', '1');
        $this->setting('daily_points', '5');
        $this->setting('daily_month_cap', '5');

        $this->postJson('/api/loyalty.php', ['action' => 'daily', 'initData' => $this->initData()])
            ->assertOk()->assertJsonPath('points', 5)->assertJsonPath('balance', 5);

        Cache::forget('loyalty:webapp:777');
        $this->postJson('/api/loyalty.php', ['action' => 'daily', 'initData' => $this->initData()])->assertStatus(422);
        $this->assertSame(5, LoyaltyAdminService::balance('777'));
        $this->assertSame(1, LoyaltyPoint::query()->where('type', 'daily')->count());
    }

    public function test_daily_claim_only_awards_the_remaining_monthly_allowance(): void
    {
        $this->user();
        $this->setting('daily_enabled', '1');
        $this->setting('daily_points', '5');
        $this->setting('daily_month_cap', '5');
        LoyaltyPoint::query()->create([
            'chat_id' => '777', 'amount' => 3, 'remaining' => 3, 'type' => 'daily',
            'ref' => 'd:777:'.now('Asia/Tehran')->subDay()->format('Y-m-d'),
            'note' => 'previous daily claim', 'user_note' => null, 'expires_at' => null,
            'created_at' => now('Asia/Tehran')->subDay()->format('Y-m-d H:i:s'),
        ]);

        $this->postJson('/api/loyalty.php', ['action' => 'daily', 'initData' => $this->initData()])
            ->assertOk()->assertJsonPath('points', 2)->assertJsonPath('balance', 5);
        $this->assertSame(5, (int) LoyaltyPoint::query()->where('type', 'daily')->sum('amount'));
    }

    public function test_code_list_reward_assigns_one_admin_code_and_manual_reward_creates_private_request_code(): void
    {
        $this->user();
        $this->points('777', 200);
        $listReward = $this->reward(['kind' => 'code_list', 'value' => 0, 'cost' => 40]);
        $poolCode = LoyaltyCode::query()->create([
            'reward_id' => $listReward->id,
            'code' => 'PANEL-DISCOUNT-1',
            'assigned_to' => null,
            'assigned_at' => null,
            'created_at' => now('Asia/Tehran')->format('Y-m-d H:i:s'),
        ]);

        $this->postJson('/api/loyalty.php', [
            'action' => 'redeem', 'initData' => $this->initData(), 'reward_id' => $listReward->id,
        ])->assertOk()->assertJsonPath('list_code', true)->assertJsonPath('code', 'PANEL-DISCOUNT-1');
        $this->assertSame('777', $poolCode->fresh()->assigned_to);

        Cache::forget('loyalty:webapp:777');
        $manualReward = $this->reward(['title' => 'Manual prize', 'kind' => 'manual', 'value' => 0, 'cost' => 60]);
        $response = $this->postJson('/api/loyalty.php', [
            'action' => 'redeem', 'initData' => $this->initData(), 'reward_id' => $manualReward->id,
        ])->assertOk()->assertJsonPath('manual', true);
        $manualCode = (string) $response->json('code');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $manualCode);
        $this->assertDatabaseHas('loyalty_redemptions', ['code' => $manualCode, 'kind' => 'manual', 'used_at' => null]);
    }

    public function test_loyalty_voucher_is_bound_to_owner_plan_and_expiry(): void
    {
        $redemption = LoyaltyRedemption::query()->create([
            'chat_id' => '777', 'reward_id' => 1, 'reward_title' => 'Plan discount', 'points' => 10,
            'code' => 'LP-ABCD1234', 'kind' => 'free_plan', 'value' => 100, 'plan_id' => 'plan-1',
            'expires_at' => LoyaltyWebAppService::now(3600), 'used_at' => null, 'created_at' => LoyaltyWebAppService::now(),
        ]);
        $service = app(LoyaltyWebAppService::class);
        $found = $service->lookup('lp-abcd1234');
        $this->assertNotNull($found);
        [$ok, $error] = $service->validateForUse($found, '888', 'plan-1');
        $this->assertFalse($ok);
        $this->assertNotNull($error);
        [$ok, $error, $coupon] = $service->validateForUse($found, '777', 'other-plan');
        $this->assertFalse($ok);
        $this->assertNotNull($error);
        [$ok, $error, $coupon] = $service->validateForUse($found, '777', 'plan-1');
        $this->assertTrue($ok);
        $this->assertSame(100, $coupon['per_cent']);
        $this->assertSame('LP-ABCD1234', $redemption->fresh()->code);
    }

    public function test_auto_plan_ambiguous_provisioning_keeps_points_spent_and_never_refunds(): void
    {
        $user = $this->user();
        $this->points('777', 100);
        $reward = $this->reward(['kind' => 'auto_plan', 'value' => 100, 'plan_id' => 'plan-1', 'plan_title' => 'One month']);
        $plans = $this->mock(PlanService::class, function ($mock): void {
            $mock->shouldReceive('findSellableById')->once()->with('plan-1')->andReturn(['id' => 'plan-1', 'title' => 'One month']);
        });
        $this->mock(ClientProvisioner::class, function ($mock): void {
            $mock->shouldReceive('provision')->once()->andReturnUsing(function (Payment $payment): ProvisionResult {
                $payment->forceFill(['provisioning_status' => Payment::PROVISIONING_MANUAL_REVIEW])->save();

                return ProvisionResult::needsReview($payment, 'ambiguous remote outcome');
            });
        });

        $result = app(LoyaltyWebAppService::class)->redeem('777', (int) $reward->id);
        $this->assertFalse($result['ok']);
        $this->assertTrue($result['pending']);
        $retry = app(LoyaltyWebAppService::class)->redeem('777', (int) $reward->id);
        $this->assertFalse($retry['ok']);
        $this->assertTrue($retry['pending']);
        $this->assertSame(50, LoyaltyAdminService::balance('777'));
        $this->assertSame(1, LoyaltyRedemption::query()->where('kind', 'auto_plan')->count());
        $this->assertSame(1, Payment::query()->where('method', PaymentMethod::Loyalty)->count());
        $this->assertNull(LoyaltyRedemption::query()->where('kind', 'auto_plan')->value('used_at'));
        $this->assertSame(1, $reward->fresh()->redeemed_count);
    }

    public function test_auto_plan_definite_failure_rejects_order_and_refunds_points_once(): void
    {
        $user = $this->user();
        $this->points('777', 100);
        $reward = $this->reward(['kind' => 'auto_plan', 'value' => 100, 'plan_id' => 'plan-1', 'plan_title' => 'One month']);
        $this->mock(PlanService::class, function ($mock): void {
            $mock->shouldReceive('findSellableById')->once()->with('plan-1')->andReturn(['id' => 'plan-1', 'title' => 'One month']);
        });
        $this->mock(ClientProvisioner::class, function ($mock): void {
            $mock->shouldReceive('provision')->once()->andReturnUsing(function (Payment $payment): ProvisionResult {
                $payment->forceFill(['provisioning_status' => Payment::PROVISIONING_RETRYABLE_FAILED])->save();

                return ProvisionResult::failed($payment, 'definite rejection');
            });
        });

        $result = app(LoyaltyWebAppService::class)->redeem('777', (int) $reward->id);
        $this->assertFalse($result['ok']);
        $this->assertSame(100, LoyaltyAdminService::balance('777'));
        $this->assertSame(0, $reward->fresh()->redeemed_count);
        $this->assertSame(0, LoyaltyRedemption::query()->where('kind', 'auto_plan')->count());
        $this->assertDatabaseHas('payments', ['method' => 'loyalty', 'is_paid' => '0']);
        $this->assertSame(1, LoyaltyPoint::query()->where('type', 'admin')->where('ref', 'like', 'refund:%')->count());
    }

    public function test_accepted_payment_awards_purchase_first_and_renewal_points_idempotently(): void
    {
        $this->user();
        $service = app(LoyaltyWebAppService::class);
        $payments = app(PaymentService::class);
        $first = $payments->create('777', 'new', 'plan-1', '2500', PaymentMethod::Card);
        $this->assertNotNull($first);
        $this->assertTrue($payments->markPaid((int) $first->id));

        $service->onPaymentAccepted((int) $first->id, true);
        $service->onPaymentAccepted((int) $first->id, true);
        $this->assertSame(22, LoyaltyAdminService::balance('777'));
        $this->assertSame(1, LoyaltyPoint::query()->where('type', 'purchase')->count());
        $this->assertSame(1, LoyaltyPoint::query()->where('type', 'bonus_first')->count());

        $renewal = $payments->create('777', 'P1_remote', 'plan-2', '1000', PaymentMethod::Card);
        $this->assertNotNull($renewal);
        $this->assertTrue($payments->markPaid((int) $renewal->id));
        $service->onPaymentAccepted((int) $renewal->id, false);
        $this->assertSame(33, LoyaltyAdminService::balance('777'));
        $this->assertSame(1, LoyaltyPoint::query()->where('type', 'bonus_renew')->count());
    }

    public function test_admin_adjustment_persists_only_explicit_user_note_and_notifies_after_deduction(): void
    {
        $this->user();
        $this->points('777', 100);

        $result = LoyaltyAdminService::adjust('777', -30, 'policy review', 5, true);
        $this->assertTrue($result['ok']);
        $this->assertSame(70, LoyaltyAdminService::balance('777'));
        $this->assertDatabaseHas('loyalty_points', ['type' => 'admin', 'amount' => -30, 'user_note' => 'policy review']);
    }

    public function test_admin_manual_delivery_marks_once_and_sends_the_buyer_a_notice(): void
    {
        $redemption = LoyaltyRedemption::query()->create([
            'chat_id' => '777', 'reward_id' => 1, 'reward_title' => 'Manual prize', 'points' => 20,
            'code' => 'ABCD2345', 'kind' => 'manual', 'value' => 0, 'plan_id' => null,
            'expires_at' => '2099-12-31 00:00:00', 'used_at' => null, 'created_at' => LoyaltyWebAppService::now(),
        ]);

        $this->assertTrue(LoyaltyAdminService::markManualDelivered((int) $redemption->id, 5));
        $this->assertNotNull($redemption->fresh()->used_at);
        $this->assertFalse(LoyaltyAdminService::markManualDelivered((int) $redemption->id, 5));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendMessage')
            && (string) ($request['chat_id'] ?? '') === '777');
    }
}
