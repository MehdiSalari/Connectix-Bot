<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Services\Coupons\LocalCouponService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The local discount codes: the table + form page, the case-insensitive
 * lookup, the usage counter, and the duplicate-code rule.
 */
class AdminCouponsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.app_name' => 'Acme VPN',
        ]);

        Http::preventStrayRequests();
    }

    private function makeAdmin(AdminRole $role = AdminRole::Admin): Admin
    {
        return Admin::query()->create([
            'email' => $role->value.'-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => $role,
            'permissions' => $role === AdminRole::Editor ? json_encode(['dashboard', 'coupons']) : null,
        ]);
    }

    private function storedCoupons(): array
    {
        return app(LocalCouponService::class)->all();
    }

    public function test_a_coupon_is_added_to_the_local_store(): void
    {
        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.coupons.store'), [
                'code' => 'WELCOME20',
                'kind' => 'percent',
                'value' => '20',
                'max_uses' => '100',
                'all_plans' => '1',
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.coupons.index'))
            ->assertSessionHas('success');

        $coupons = $this->storedCoupons();

        $this->assertCount(1, $coupons);
        $this->assertSame('WELCOME20', $coupons[0]['code']);
        $this->assertSame('percent', $coupons[0]['kind']);
        $this->assertSame(20, (int) $coupons[0]['value']);
        $this->assertSame(100, (int) $coupons[0]['max_uses']);
        $this->assertSame(0, (int) $coupons[0]['used_count']);
        $this->assertTrue((bool) $coupons[0]['is_active']);
    }

    public function test_the_new_relational_store_imports_coupons_from_the_earlier_json_draft(): void
    {
        DB::table('panel_settings')->updateOrInsert(
            ['setting_key' => 'local_coupons'],
            ['setting_value' => json_encode([[
                'code' => 'LEGACY20', 'kind' => 'percent', 'value' => 20, 'max_uses' => 7,
                'starts_at' => '2026-01-01 00:00:00', 'ends_at' => null,
                'plan_ids' => ['L4'], 'note' => 'kept', 'is_active' => true,
            ]], JSON_UNESCAPED_UNICODE), 'updated_at' => now()],
        );

        Schema::drop('local_coupons');
        $migration = require database_path('migrations/2026_11_23_000019_create_local_coupons_table.php');
        $migration->up();

        $coupon = app(LocalCouponService::class)->find('legacy20');
        $this->assertNotNull($coupon);
        $this->assertSame(20, $coupon['value']);
        $this->assertSame(['L4'], $coupon['plan_ids']);
        $this->assertSame(7, $coupon['max_uses']);
        $this->assertSame('kept', $coupon['note']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'local_coupons']);
    }

    public function test_the_page_lists_saved_coupons_and_loads_one_for_editing(): void
    {
        $service = app(LocalCouponService::class);
        $service->add(['code' => 'WELCOME20', 'kind' => 'percent', 'value' => 20, 'is_active' => true]);

        $this->actingAs($this->makeAdmin(), 'admin')
            ->get(route('admin.coupons.index'))
            ->assertOk()
            ->assertSee('کد تخفیف')
            ->assertSee('WELCOME20')
            ->assertSee('20٪');

        $this->actingAs($this->makeAdmin(), 'admin')
            ->get(route('admin.coupons.index', ['edit' => 'welcome20']))
            ->assertOk()
            ->assertSee('value="WELCOME20"', false);
    }

    public function test_a_duplicate_code_is_rejected(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.coupons.store'), ['code' => 'WELCOME20', 'kind' => 'percent', 'value' => '20', 'all_plans' => '1'])
            ->assertRedirect();

        // Same code, any case: refused.
        $this->actingAs($admin, 'admin')
            ->post(route('admin.coupons.store'), ['code' => 'welcome20', 'kind' => 'percent', 'value' => '50', 'all_plans' => '1'])
            ->assertRedirect()
            ->assertSessionHasErrors(['code']);

        $this->assertCount(1, $this->storedCoupons());
    }

    public function test_the_lookup_is_case_insensitive(): void
    {
        app(LocalCouponService::class)->add([
            'code' => 'WELCOME20', 'kind' => 'percent', 'value' => 20, 'is_active' => true,
        ]);

        $this->assertNotNull(app(LocalCouponService::class)->find('welcome20'));
        $this->assertNotNull(app(LocalCouponService::class)->find('WeLcOmE20'));
        $this->assertNull(app(LocalCouponService::class)->find('OTHER'));
    }

    public function test_usage_count_is_derived_from_successfully_paid_payment_rows(): void
    {
        $service = app(LocalCouponService::class);
        $service->add(['code' => 'WELCOME20', 'kind' => 'percent', 'value' => 20, 'is_active' => true]);

        DB::table('payments')->insert([
            ['chat_id' => '1', 'client_id' => 'new', 'plan_id' => '1', 'price' => '1000', 'coupon' => 'WELCOME20', 'is_paid' => '1', 'method' => 'card'],
            ['chat_id' => '2', 'client_id' => 'new', 'plan_id' => '1', 'price' => '1000', 'coupon' => 'WELCOME20', 'is_paid' => null, 'method' => 'card'],
            ['chat_id' => '3', 'client_id' => 'new', 'plan_id' => '1', 'price' => '1000', 'coupon' => 'OTHER', 'is_paid' => '1', 'method' => 'card'],
        ]);

        $coupon = $service->find('welcome20');

        $this->assertSame(1, (int) $coupon['used_count']);
    }

    public function test_the_toggle_flips_the_active_flag(): void
    {
        app(LocalCouponService::class)->add([
            'code' => 'WELCOME20', 'kind' => 'percent', 'value' => 20, 'is_active' => true,
        ]);

        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.coupons.toggle'), ['code' => 'welcome20', 'on' => '0'])
            ->assertRedirect();

        $this->assertFalse((bool) app(LocalCouponService::class)->find('WELCOME20')['is_active']);

        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.coupons.toggle'), ['code' => 'WELCOME20', 'on' => '1'])
            ->assertRedirect();

        $this->assertTrue((bool) app(LocalCouponService::class)->find('welcome20')['is_active']);
    }

    public function test_an_edit_updates_the_coupon_in_place(): void
    {
        $service = app(LocalCouponService::class);
        $service->add(['code' => 'WELCOME20', 'kind' => 'percent', 'value' => 20, 'is_active' => true]);
        DB::table('payments')->insert([
            'chat_id' => '1', 'client_id' => 'new', 'plan_id' => '1', 'price' => '1000',
            'coupon' => 'WELCOME20', 'is_paid' => '1', 'method' => 'card',
        ]);

        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.coupons.store'), [
                'original_code' => 'welcome20',
                'code' => 'WELCOME20',
                'kind' => 'fixed',
                'value' => '50000',
                'all_plans' => '1',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $coupons = $this->storedCoupons();

        $this->assertCount(1, $coupons);
        $this->assertSame('fixed', $coupons[0]['kind']);
        $this->assertSame(50000, (int) $coupons[0]['value']);
        // The usage count survived the edit.
        $this->assertSame(1, (int) $coupons[0]['used_count']);
    }

    public function test_a_coupon_is_deleted(): void
    {
        app(LocalCouponService::class)->add(['code' => 'WELCOME20', 'kind' => 'percent', 'value' => 20]);
        app(LocalCouponService::class)->add(['code' => 'OTHER10', 'kind' => 'fixed', 'value' => 10000]);

        $this->actingAs($this->makeAdmin(), 'admin')
            ->from(route('admin.coupons.index'))
            ->post(route('admin.coupons.destroy'), ['code' => 'welcome20'])
            ->assertRedirect(route('admin.coupons.index'))
            ->assertSessionHas('success');

        $remaining = $this->storedCoupons();

        $this->assertCount(1, $remaining);
        $this->assertSame('OTHER10', $remaining[0]['code']);
    }

    public function test_a_bad_percent_is_refused(): void
    {
        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.coupons.store'), ['code' => 'BIG150', 'kind' => 'percent', 'value' => '150', 'all_plans' => '1'])
            ->assertRedirect()
            ->assertSessionHasErrors(['value']);

        $this->assertCount(0, $this->storedCoupons());
    }

    public function test_an_editor_can_read_but_not_mutate(): void
    {
        $this->actingAs($this->makeAdmin(AdminRole::Editor), 'admin')
            ->get(route('admin.coupons.index'))
            ->assertOk();

        $this->actingAs($this->makeAdmin(AdminRole::Editor), 'admin')
            ->post(route('admin.coupons.store'), ['code' => 'WELCOME20', 'kind' => 'percent', 'value' => '20'])
            ->assertForbidden();

        $this->actingAs($this->makeAdmin(AdminRole::Editor), 'admin')
            ->post(route('admin.coupons.destroy'), ['code' => 'WELCOME20'])
            ->assertForbidden();

        $this->assertDatabaseMissing('local_coupons', ['code' => 'WELCOME20']);
    }
}
