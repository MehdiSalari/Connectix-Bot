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

    public function test_public_sales_settings_and_emoji_slots_are_saved_on_the_gateway_page(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.gateways.public-sales'), [
                'chat' => '@saleschannel', 'on' => '1', 'wallet' => '1', 'amount' => '1',
                'emojis' => ['title' => ['emoji' => '✨', 'custom' => '123456']],
            ])
            ->assertRedirect(route('admin.gateways.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_pub_on', 'setting_value' => '1']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_pub_chat', 'setting_value' => '@saleschannel']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_pub_wallet', 'setting_value' => '1']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_pub_amount', 'setting_value' => '1']);
        $emojis = json_decode((string) \DB::table('panel_settings')->where('setting_key', 'gw_pub_emojis')->value('setting_value'), true);
        $this->assertSame('✨', $emojis['title']['emoji']);
        $this->assertSame('123456', $emojis['title']['custom']);
    }

    public function test_public_sales_settings_reject_invalid_channel_and_remain_admin_only(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin, 'admin')
            ->post(route('admin.gateways.public-sales'), ['chat' => 'https://t.me/not-a-chat'])
            ->assertSessionHasErrors(['chat']);

        $editor = $this->makeAdmin(AdminRole::Editor);
        $this->actingAs($editor, 'admin')
            ->post(route('admin.gateways.public-sales'), ['chat' => '@saleschannel', 'on' => '1'])
            ->assertForbidden();
    }

    public function test_daily_gateway_report_settings_and_test_send_are_admin_only(): void
    {
        $admin = $this->makeAdmin();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.gateways.index'))
            ->assertOk()
            ->assertSee('گزارش روزانه فروش و درگاه‌ها');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.gateways.report'), [
                'chat' => '1234567890', 'time' => '21:30', 'enabled' => '1',
            ])
            ->assertRedirect(route('admin.gateways.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_report_on', 'setting_value' => '1']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_report_chat', 'setting_value' => '-1001234567890']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_report_time', 'setting_value' => '21:30']);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.gateways.report.test'), [
                'chat' => '@saleschannel', 'time' => '21:30', 'enabled' => '1',
            ])
            ->assertRedirect(route('admin.gateways.index'))
            ->assertSessionHas('success');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/sendMessage')
            && ($request['chat_id'] ?? null) === '@saleschannel'
            && str_contains((string) ($request['text'] ?? ''), 'گزارش روزانهٔ فروش'));

        $editor = $this->makeAdmin(AdminRole::Editor);
        $this->actingAs($editor, 'admin')
            ->post(route('admin.gateways.report'), ['chat' => '@saleschannel', 'time' => '21:30'])
            ->assertForbidden();
    }

    public function test_gateway_invoice_limits_and_custom_messages_are_admin_configurable(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.gateways.index'))
            ->assertOk()
            ->assertSee('محدودیت ساخت فاکتور درگاه')
            ->assertSee('حداکثر فاکتور باز');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.gateways.options'), [
                'open_limit' => 4,
                'order_cooldown' => 25,
                'msg_open' => 'Open {limit}: {list}',
                'msg_cooldown' => 'Wait {seconds}',
            ])
            ->assertRedirect(route('admin.gateways.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_open_limit', 'setting_value' => '4']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_order_cooldown', 'setting_value' => '25']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_msg_open', 'setting_value' => 'Open {limit}: {list}']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_msg_cooldown', 'setting_value' => 'Wait {seconds}']);

        $editor = $this->makeAdmin(AdminRole::Editor);
        $this->actingAs($editor, 'admin')
            ->post(route('admin.gateways.options'), ['open_limit' => 2, 'order_cooldown' => 0])
            ->assertForbidden();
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

    public function test_admin_can_toggle_card_to_card_and_coupon_first_payment_options(): void
    {
        $this->actingAs($this->makeAdmin(), 'admin')
            ->post(route('admin.gateways.payment-options'), [
                'card_to_card_enabled' => '0',
                'coupon_first' => '0',
            ])
            ->assertRedirect(route('admin.gateways.index'));

        $this->assertDatabaseHas('panel_settings', [
            'setting_key' => 'card_to_card_enabled',
            'setting_value' => '0',
        ]);
        $this->assertDatabaseHas('panel_settings', [
            'setting_key' => 'coupon_first',
            'setting_value' => '0',
        ]);

        $this->actingAs($this->makeAdmin(), 'admin')
            ->get(route('admin.gateways.index'))
            ->assertOk()
            ->assertSee('card_to_card_enabled', false)
            ->assertSee('coupon_first', false);
    }

    public function test_editor_cannot_change_global_payment_options(): void
    {
        $editor = $this->makeAdmin(AdminRole::Editor, ['permissions' => json_encode(['gateways'])]);

        $this->actingAs($editor, 'admin')
            ->post(route('admin.gateways.payment-options'), [
                'card_to_card_enabled' => '0',
                'coupon_first' => '0',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('panel_settings', ['setting_key' => 'card_to_card_enabled']);
        $this->assertDatabaseMissing('panel_settings', ['setting_key' => 'coupon_first']);
    }
}
