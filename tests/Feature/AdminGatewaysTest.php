<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The online payment gateway configuration page: upsert per driver, the
 * required-field rule on activation, and the role gate.
 */
class AdminGatewaysTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.app_name' => 'Acme VPN',
            'connectix_bot.panel.enabled' => false,
        ]);

        Http::preventStrayRequests();
    }

    private function makeAdmin(AdminRole $role = AdminRole::Admin, array $overrides = []): Admin
    {
        return Admin::query()->create(array_merge([
            'email' => $role->value.'-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => $role,
            'is_primary' => $role === AdminRole::Admin,
        ], $overrides));
    }

    public function test_the_page_lists_the_supported_gateways_after_seeding(): void
    {
        $this->actingAs($this->makeAdmin(), 'admin')
            ->get(route('admin.gateways.index'))
            ->assertOk()
            ->assertSee('درگاه‌های پرداخت')
            ->assertSee('زرین‌پال')
            ->assertSee('نکست‌پی')
            ->assertSee('NOWPayments')
            ->assertSee('تترامینیتور')
            ->assertSee('تتراپی');

        // The supported driver rows are seeded inactive.
        foreach (['zarinpal', 'nextpay', 'nowpayments', 'tetraminator', 'tetrapay'] as $name) {
            $this->assertDatabaseHas('payment_gateways', ['gateway_name' => $name, 'is_active' => '0']);
        }
    }

    public function test_saving_creates_the_gateway_row_keyed_by_gateway_name(): void
    {
        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.update'), [
                'gateway_name' => 'zarinpal',
                'merchant_id' => 'abcd1234efgh5678ijkl9012mnop3456',
                'min_amount' => 50000,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.gateways.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('payment_gateways', [
            'gateway_name' => 'zarinpal',
            'merchant_id' => 'abcd1234efgh5678ijkl9012mnop3456',
            'min_amount' => '50000',
            'is_active' => '1',
        ]);
    }

    public function test_saving_again_updates_the_same_row_not_a_second_one(): void
    {
        $admin = $this->makeAdmin();

        $payload = [
            'gateway_name' => 'nextpay',
            'api_key' => 'key-one',
            'is_active' => '1',
        ];

        $this->actingAs($admin, 'admin')->post(route('admin.gateways.update'), $payload)->assertRedirect();
        $this->actingAs($admin, 'admin')->post(route('admin.gateways.update'), array_merge($payload, [
            'api_key' => 'key-two',
        ]))->assertRedirect();

        $this->assertSame(1, PaymentGateway::query()->where('gateway_name', 'nextpay')->count());
        $this->assertDatabaseHas('payment_gateways', ['gateway_name' => 'nextpay', 'api_key' => 'key-two']);
    }

    public function test_activating_without_the_driver_key_is_refused(): void
    {
        // Zarinpal needs a merchant id, nextpay an api key.
        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.update'), [
                'gateway_name' => 'zarinpal',
                'is_active' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors(['merchant_id']);

        $this->assertDatabaseHas('payment_gateways', ['gateway_name' => 'zarinpal', 'is_active' => '0']);

        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.update'), [
                'gateway_name' => 'nextpay',
                'is_active' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors(['api_key']);

        $this->assertDatabaseHas('payment_gateways', ['gateway_name' => 'nextpay', 'is_active' => '0']);
    }

    public function test_nowpayments_needs_the_usd_rate_to_activate(): void
    {
        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.update'), [
                'gateway_name' => 'nowpayments',
                'api_key' => 'np-key',
                'usd_rate_toman' => 0,
                'is_active' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors(['usd_rate_toman']);

        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.update'), [
                'gateway_name' => 'nowpayments',
                'api_key' => 'np-key',
                'usd_rate_toman' => 98000,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.gateways.index'))
            ->assertSessionHas('success');

        $row = PaymentGateway::query()->where('gateway_name', 'nowpayments')->firstOrFail();

        $this->assertTrue((bool) $row->is_active);
        $this->assertSame(98000, (int) (json_decode((string) $row->config_json, true)['usd_rate_toman'] ?? 0));
    }

    public function test_tetrapay_settings_are_saved_without_exposing_the_webhook_secret(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.gateways.update'), [
                'gateway_name' => 'tetrapay',
                'api_key' => 'tetrapay-live-key',
                'tetrapay_mode' => 'bot',
                'tetrapay_webhook_secret' => 'private-webhook-secret',
                'tetrapay_send_phone' => '1',
                'min_amount' => 10000,
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.gateways.index'))
            ->assertSessionHas('success');

        $row = PaymentGateway::query()->where('gateway_name', 'tetrapay')->firstOrFail();
        $config = json_decode((string) $row->config_json, true);

        $this->assertTrue((bool) $row->is_active);
        $this->assertSame('bot', $config['mode']);
        $this->assertSame('private-webhook-secret', $config['webhook_secret']);
        $this->assertSame('1', $config['send_phone']);
        $this->actingAs($admin, 'admin')
            ->get(route('admin.gateways.index'))
            ->assertOk()
            ->assertDontSee('private-webhook-secret');
    }

    public function test_tetraminator_cannot_be_activated_without_its_api_key(): void
    {
        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.update'), [
                'gateway_name' => 'tetraminator',
                'is_active' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors(['api_key']);

        $this->assertDatabaseHas('payment_gateways', ['gateway_name' => 'tetraminator', 'is_active' => '0']);
    }

    public function test_the_inline_toggle_flips_the_active_flag(): void
    {
        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.update'), [
                'gateway_name' => 'zarinpal',
                'merchant_id' => 'abcd1234efgh5678ijkl9012mnop3456',
            ])
            ->assertRedirect();

        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.toggle'), ['gateway_name' => 'zarinpal', 'active' => '1'])
            ->assertRedirect();

        $this->assertDatabaseHas('payment_gateways', ['gateway_name' => 'zarinpal', 'is_active' => '1']);

        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.toggle'), ['gateway_name' => 'zarinpal', 'active' => '0'])
            ->assertRedirect();

        $this->assertDatabaseHas('payment_gateways', ['gateway_name' => 'zarinpal', 'is_active' => '0']);
    }

    public function test_only_the_primary_admin_can_read_or_change_gateways(): void
    {
        $admin = $this->makeAdmin(AdminRole::Admin, ['is_primary' => false]);
        $admin->update(['permissions' => json_encode(['dashboard', 'gateways'])]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.gateways.index'))
            ->assertForbidden();

        $this->actingAs($admin->fresh(), 'admin')
            ->post(route('admin.gateways.update'), [
                'gateway_name' => 'zarinpal',
                'merchant_id' => 'x',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $primary = $this->makeAdmin(AdminRole::Admin, ['is_primary' => true]);
        $this->actingAs($primary, 'admin')
            ->get(route('admin.gateways.index'))
            ->assertOk();

        $this->assertSame(0, PaymentGateway::query()->where('is_active', true)->count());
    }

    public function test_gateway_route_requires_an_explicit_section_grant(): void
    {
        $admin = $this->makeAdmin(AdminRole::Admin, ['is_primary' => false]);
        $admin->update(['permissions' => json_encode(['dashboard'])]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.gateways.index'))
            ->assertForbidden();

        $admin->update(['permissions' => json_encode(['dashboard', 'coupons'])]);

        $this->actingAs($admin->fresh(), 'admin')
            ->get(route('admin.gateways.index'))
            ->assertForbidden();
    }

    public function test_editor_needs_a_section_grant_and_stays_read_only(): void
    {
        $editor = $this->makeAdmin(AdminRole::Editor);

        $this->actingAs($editor, 'admin')
            ->get(route('admin.gateways.index'))
            ->assertForbidden();

        $editor->update(['permissions' => json_encode(['gateways'])]);

        $this->actingAs($editor->fresh(), 'admin')
            ->get(route('admin.gateways.index'))
            ->assertForbidden();

        $this->actingAs($editor->fresh(), 'admin')
            ->post(route('admin.gateways.toggle'), ['gateway_name' => 'zarinpal'])
            ->assertForbidden();
    }
}
