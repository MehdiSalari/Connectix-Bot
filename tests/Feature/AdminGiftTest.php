<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\WalletTransactionType;
use App\Models\Admin;
use App\Models\GiftCode;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Features\GiftService;
use App\Services\Plan\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class AdminGiftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token', 'connectix_bot.admin_ids' => ['10']]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200)]);
    }

    private function admin(AdminRole $role = AdminRole::Admin): Admin
    {
        return Admin::query()->create([
            'email' => $role->value.'-gift-'.uniqid().'@example.test',
            'password' => 'secret-pass',
            'token' => 'gift-admin-token',
            'chat_id' => '10',
            'role' => $role,
            'permissions' => $role === AdminRole::Editor ? json_encode(['dashboard', 'gifts']) : null,
        ]);
    }

    private function plan(): array
    {
        return [
            'id' => 'plan-1', 'title' => '(1x) 30GB-1M', 'sell_price' => '100000',
            'type' => 'Premium', 'is_manual' => false, 'is_cx_custom' => false,
        ];
    }

    private function payload(): array
    {
        return ['seller_plan_group' => [['seller_plans' => [$this->plan()]]]];
    }

    public function test_admin_can_configure_gift_section_and_editor_is_read_only(): void
    {
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->once()->andReturn($this->payload());
        $this->app->instance(PlanService::class, $plans);

        $this->actingAs($this->admin(AdminRole::Editor), 'admin')
            ->get(route('admin.gifts.index'))
            ->assertOk()
            ->assertSee('مدیریت کدهای هدیه');

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.gifts.store'), [
                'action' => 'settings',
                'enabled' => '1',
                'expire_days' => '90',
                'intro_text' => 'Gift intro',
                'share_text' => '{code} {link}',
                'allow_message' => '1',
                'excluded_present' => '1',
                'excluded' => ['plan-1'],
            ])
            ->assertRedirect();

        $settings = app(GiftService::class)->settings();
        $this->assertTrue($settings['enabled']);
        $this->assertSame(90, $settings['expire_days']);
        $this->assertSame(['plan-1'], $settings['excluded']);

        $this->actingAs($this->admin(AdminRole::Editor), 'admin')
            ->post(route('admin.gifts.store'), [
                'action' => 'settings',
                'expire_days' => '30',
                'excluded_present' => '1',
            ])
            ->assertForbidden();
        $this->assertSame(90, app(GiftService::class)->settings()['expire_days']);
    }

    public function test_admin_can_issue_codes_and_cancel_a_user_code_with_one_refund(): void
    {
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('payload')->once()->andReturn($this->payload());
        $plans->shouldReceive('parsePlanTitle')->times(2)->andReturn(['text' => '۳۰ گیگ یک ماهه']);
        $this->app->instance(PlanService::class, $plans);
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.gifts.store'), [
                'action' => 'issue',
                'plan_id' => 'plan-1',
                'count' => '2',
                'note' => 'campaign',
                'expire_days' => '0',
            ])
            ->assertRedirect();
        $this->assertSame(2, GiftCode::query()->where('source', 'admin')->count());
        $this->assertSame(0, (int) GiftCode::query()->where('source', 'admin')->sum('price'));

        Wallet::query()->create(['chat_id' => '9001', 'balance' => '0']);
        $gift = GiftCode::query()->create([
            'code' => 'AIRO-ABCD-EFGH', 'plan_id' => 'plan-1', 'plan_title' => '30GB', 'price' => 50000,
            'source' => 'user', 'buyer_chat_id' => '9001', 'status' => GiftCode::ACTIVE,
        ]);
        $this->actingAs($admin, 'admin')
            ->post(route('admin.gifts.store'), ['action' => 'cancel', 'gift_id' => $gift->id, 'refund' => '1'])
            ->assertRedirect();

        $this->assertSame(GiftCode::CANCELLED, $gift->fresh()->status);
        $this->assertSame(50000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransactionType::GiftRefund->value)->count());
    }

    public function test_only_admin_can_resolve_manual_review_and_resolution_does_not_provision(): void
    {
        $gift = GiftCode::query()->create([
            'code' => 'AIRO-ABCD-EFGH',
            'plan_id' => 'plan-1',
            'plan_title' => '30GB',
            'price' => 50000,
            'source' => 'user',
            'buyer_chat_id' => '9001',
            'status' => GiftCode::MANUAL_REVIEW,
            'redeemed_by' => '9002',
            'redeem_token' => (string) Str::uuid(),
            'provisioning_stage' => 'manual_review',
        ]);

        $this->actingAs($this->admin(AdminRole::Editor), 'admin')
            ->post(route('admin.gifts.store'), [
                'action' => 'resolve', 'gift_id' => $gift->id, 'resolution' => 'release',
            ])
            ->assertForbidden();
        $this->assertSame(GiftCode::MANUAL_REVIEW, $gift->fresh()->status);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.gifts.store'), [
                'action' => 'resolve', 'gift_id' => $gift->id, 'resolution' => 'release',
            ])
            ->assertRedirect();
        $this->assertSame(GiftCode::ACTIVE, $gift->fresh()->status);
    }
}
