<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\PanelSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ظاهر و تم: the theme manager page.
 *
 * The page must list the eight selectable themes the v8 palette defines, persist
 * the panel/webapp defaults as panel_settings rows, refuse a theme id that is
 * not one of the eight, and stay behind the admin login.
 */
class AppearanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.connectix.token' => 'panel-token',
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'connectix_bot.connectix.panel_url' => 'https://seller.connectix.vip',
            'connectix_bot.app_name' => 'Acme VPN',
            'connectix_bot.broadcast.delay_us' => 0,
        ]);

        Http::preventStrayRequests();
    }

    private function actingAsAdmin()
    {
        $admin = Admin::query()->create([
            'email' => 'admin-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => AdminRole::Admin,
        ]);

        return $this->actingAs($admin, 'admin');
    }

    public function test_the_page_renders_the_eight_selectable_theme_names(): void
    {
        $this->actingAsAdmin()
            ->get(route('admin.appearance'))
            ->assertOk()
            ->assertSee('تیره بنفش')
            ->assertSee('روشن بنفش')
            ->assertSee('اقیانوس')
            ->assertSee('جنگل')
            ->assertSee('غروب')
            ->assertSee('رز')
            ->assertSee('نیمه‌شب')
            ->assertSee('گرافیت');
    }

    public function test_the_page_carries_the_appearance_active_key_and_title(): void
    {
        $html = $this->actingAsAdmin()->get(route('admin.appearance'))->assertOk()->getContent();

        $this->assertStringContainsString('ظاهر و تم', $html);
        $this->assertStringNotContainsString('data-theme-id="airox-gold"', $html);
        $this->assertStringNotContainsString('data-theme-id="airox-violet"', $html);
    }

    public function test_posting_a_theme_persists_both_panel_setting_rows(): void
    {
        $this->actingAsAdmin()
            ->from(route('admin.appearance'))
            ->post(route('admin.appearance.store'), [
                'panel_theme' => 'dark',
                'webapp_theme' => 'ocean',
            ])
            ->assertRedirect(route('admin.appearance'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'panel_theme', 'setting_value' => 'dark']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'webapp_theme', 'setting_value' => 'ocean']);
    }

    public function test_posting_a_theme_without_the_webapp_key_clears_that_override(): void
    {
        PanelSetting::query()->create(['setting_key' => 'webapp_theme', 'setting_value' => 'forest']);

        $this->actingAsAdmin()
            ->from(route('admin.appearance'))
            ->post(route('admin.appearance.store'), ['panel_theme' => 'rose'])
            ->assertRedirect(route('admin.appearance'));

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'panel_theme', 'setting_value' => 'rose']);
        $this->assertDatabaseMissing('panel_settings', ['setting_key' => 'webapp_theme']);
    }

    public function test_an_invalid_theme_is_rejected(): void
    {
        $this->actingAsAdmin()
            ->from(route('admin.appearance'))
            ->post(route('admin.appearance.store'), ['panel_theme' => 'not-a-theme'])
            ->assertSessionHasErrors('panel_theme');

        $this->assertDatabaseMissing('panel_settings', ['setting_value' => 'not-a-theme']);
    }

    public function test_forced_skin_ids_are_not_selectable_theme_defaults(): void
    {
        $this->actingAsAdmin()
            ->from(route('admin.appearance'))
            ->post(route('admin.appearance.store'), [
                'panel_theme' => 'airox-gold',
                'webapp_theme' => 'airox-violet',
            ])
            ->assertSessionHasErrors(['panel_theme', 'webapp_theme']);

        $this->assertDatabaseMissing('panel_settings', ['setting_key' => 'panel_theme', 'setting_value' => 'airox-gold']);
        $this->assertDatabaseMissing('panel_settings', ['setting_key' => 'webapp_theme', 'setting_value' => 'airox-violet']);
    }

    public function test_panel_style_and_glass_settings_are_persisted_and_rendered(): void
    {
        $this->actingAsAdmin()
            ->from(route('admin.appearance'))
            ->post(route('admin.appearance.store'), [
                'panel_theme' => 'forest',
                'webapp_theme' => 'ocean',
                'panel_style' => 'gold',
                'webapp_theme_switch' => '1',
                'glass_ui' => '0',
            ])
            ->assertRedirect(route('admin.appearance'));

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'panel_style', 'setting_value' => 'gold']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'glass_ui', 'setting_value' => '0']);

        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-panel-style="gold"', $html);
        $this->assertStringContainsString('data-glass="off"', $html);
        $this->assertStringContainsString("style === 'gold'", $html);
        $this->assertStringNotContainsString('<button type="button" class="icon-btn" data-theme-toggle', $html);

        $this->app['auth']->guard('admin')->logout();
        $login = $this->get(route('admin.login'))->assertOk()->getContent();
        $this->assertStringContainsString('data-panel-style="gold"', $login);
        $this->assertStringContainsString('data-glass="off"', $login);
        $this->assertStringContainsString('"airox-gold"', $login);
        $this->assertStringNotContainsString('<button type="button" class="icon-btn" data-theme-toggle', $login);
    }

    public function test_panel_style_accepts_only_the_three_v8_values(): void
    {
        $this->actingAsAdmin()
            ->from(route('admin.appearance'))
            ->post(route('admin.appearance.store'), ['panel_style' => 'neon'])
            ->assertSessionHasErrors('panel_style');

        $this->assertDatabaseMissing('panel_settings', ['setting_key' => 'panel_style', 'setting_value' => 'neon']);
    }

    public function test_violet_panel_style_forces_the_fixed_v8_skin(): void
    {
        $this->actingAsAdmin()
            ->post(route('admin.appearance.store'), [
                'panel_style' => 'violet',
                'webapp_theme_switch' => '1',
                'glass_ui' => '1',
            ])
            ->assertRedirect(route('admin.appearance'));

        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-panel-style="violet"', $html);
        $this->assertStringContainsString("style === 'violet' ? 'airox-violet'", $html);
        $this->assertStringNotContainsString('<button type="button" class="icon-btn" data-theme-toggle', $html);
    }

    public function test_glass_and_webapp_switch_default_to_enabled_and_can_be_disabled(): void
    {
        $html = $this->actingAsAdmin()->get(route('admin.appearance'))->assertOk()->getContent();
        $this->assertStringContainsString('فعال بودن رابط شیشه‌ای', $html);
        $this->assertStringContainsString('اجازهٔ تغییر تم توسط کاربران وب‌اپ', $html);
        $this->assertStringContainsString('value="classic" selected', $html);
        $this->assertStringContainsString('data-glass="on"', $html);
        $enabledProfile = $this->get(route('webapp.profile'))->assertOk()->getContent();
        $this->assertStringContainsString('var canSwitch=true', $enabledProfile);
        $this->assertStringContainsString('id="themePicker"', $enabledProfile);

        $this->post(route('admin.appearance.store'), [
            'panel_theme' => '',
            'webapp_theme' => 'rose',
            'panel_style' => 'classic',
            'webapp_theme_switch' => '0',
            'glass_ui' => '0',
        ])->assertRedirect(route('admin.appearance'));

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'webapp_theme_switch', 'setting_value' => '0']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'glass_ui', 'setting_value' => '0']);

        $profile = $this->get(route('webapp.profile'))->assertOk()->getContent();
        $this->assertStringContainsString('data-glass="off"', $profile);
        $this->assertStringContainsString('var canSwitch=false', $profile);
        $this->assertStringNotContainsString('id="themePicker"', $profile);
    }

    public function test_invalid_boolean_appearance_settings_are_rejected(): void
    {
        $this->actingAsAdmin()
            ->from(route('admin.appearance'))
            ->post(route('admin.appearance.store'), [
                'webapp_theme_switch' => 'yes',
                'glass_ui' => 'enabled',
            ])
            ->assertSessionHasErrors(['webapp_theme_switch', 'glass_ui']);
    }

    public function test_an_editor_may_read_but_not_write(): void
    {
        $editor = Admin::query()->create([
            'email' => 'editor-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-b',
            'chat_id' => '11',
            'role' => AdminRole::Editor,
            'permissions' => json_encode(['dashboard', 'appearance']),
        ]);

        $this->actingAs($editor, 'admin')
            ->get(route('admin.appearance'))
            ->assertOk();

        $this->actingAs($editor, 'admin')
            ->from(route('admin.appearance'))
            ->post(route('admin.appearance.store'), ['panel_theme' => 'forest'])
            ->assertForbidden();

        $this->assertDatabaseMissing('panel_settings', ['setting_value' => 'forest']);
    }

    public function test_a_guest_is_sent_to_the_login_page(): void
    {
        $this->get(route('admin.appearance'))
            ->assertRedirect(route('admin.login'));
    }
}
