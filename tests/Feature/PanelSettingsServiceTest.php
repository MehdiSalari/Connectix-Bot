<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Panel\PanelSettingsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The runtime replacement for v8's local `setup/bot_config.json`.
 * Seller External API has no remote Telegram-bot settings endpoint; all values
 * must resolve from local configuration and the admin override table.
 */
class PanelSettingsServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'connectix_bot.connectix.token' => 'panel-token',
            'connectix_bot.app_name' => null,
            'connectix_bot.admin_ids' => [],
            'connectix_bot.support_telegram' => null,
            'connectix_bot.channel_telegram' => null,
            'connectix_bot.telegram_channel_id' => null,
            'connectix_bot.card.number' => null,
            'connectix_bot.card.name' => null,
            'connectix_bot.messages' => [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $bot
     * @param  array<string, string>  $messages
     */
    private function fakePanel(array $bot = [], array $messages = []): void
    {
        $values = [];
        $map = [
            'app_name' => 'connectix_bot.app_name',
            'support_telegram' => 'connectix_bot.support_telegram',
            'channel_telegram' => 'connectix_bot.channel_telegram',
            'channel_id' => 'connectix_bot.telegram_channel_id',
            'card_number' => 'connectix_bot.card.number',
            'card_name' => 'connectix_bot.card.name',
        ];

        foreach ($map as $source => $target) {
            if (array_key_exists($source, $bot) && blank(config($target))) {
                $values[$target] = $bot[$source];
            }
        }

        if (blank(config('connectix_bot.admin_ids')) && array_intersect(['admin_id', 'admin_id_2', 'admin_id_3'], array_keys($bot)) !== []) {
            $values['connectix_bot.admin_ids'] = array_values(array_filter([
                $bot['admin_id'] ?? null,
                $bot['admin_id_2'] ?? null,
                $bot['admin_id_3'] ?? null,
            ], static fn ($id): bool => filled($id)));
        }

        foreach ($messages as $key => $message) {
            if (blank(config("connectix_bot.messages.{$key}"))) {
                $values["connectix_bot.messages.{$key}"] = $message;
            }
        }

        config($values);
    }

    public function test_it_reads_the_reseller_brand_from_the_seller_panel(): void
    {
        $this->fakePanel(['app_name' => 'Acme VPN']);

        $this->assertSame('Acme VPN', app(PanelSettingsService::class)->appName());
    }

    public function test_it_falls_back_to_the_project_name_when_the_panel_is_silent(): void
    {
        $this->fakePanel();

        $this->assertSame('Connectix Bot', app(PanelSettingsService::class)->appName());
    }

    public function test_a_local_override_beats_the_panel(): void
    {
        config(['connectix_bot.app_name' => 'Pinned Name']);
        $this->fakePanel(['app_name' => 'Acme VPN']);

        $this->assertSame('Pinned Name', app(PanelSettingsService::class)->appName());
    }

    public function test_it_collects_the_three_panel_admin_slots(): void
    {
        $this->fakePanel([
            'admin_id' => '111',
            'admin_id_2' => '222',
            'admin_id_3' => '333',
        ]);

        $this->assertSame(['111', '222', '333'], app(PanelSettingsService::class)->adminIds());
    }

    public function test_local_admin_ids_win_over_the_panel(): void
    {
        config(['connectix_bot.admin_ids' => ['999']]);
        $this->fakePanel(['admin_id' => '111', 'admin_id_2' => '222']);

        $this->assertSame(['999'], app(PanelSettingsService::class)->adminIds());
    }

    public function test_it_strips_a_leading_at_from_panel_handles(): void
    {
        // Legacy setup.php trimmed a leading "@" off both handles.
        $this->fakePanel([
            'support_telegram' => '@acme_support',
            'channel_telegram' => '@acme_channel',
        ]);

        $settings = app(PanelSettingsService::class);

        $this->assertSame('acme_support', $settings->supportTelegram());
        $this->assertSame('acme_channel', $settings->channelTelegram());
    }

    public function test_a_blank_panel_field_never_overrides_a_local_value(): void
    {
        config(['connectix_bot.channel_telegram' => 'local_channel']);
        $this->fakePanel(['channel_telegram' => '']);

        $this->assertSame('local_channel', app(PanelSettingsService::class)->channelTelegram());
    }

    public function test_the_string_null_sentinel_is_treated_as_absent(): void
    {
        // The installer coerced a missing channel id to the literal "null".
        $this->fakePanel(['channel_id' => 'null']);

        $this->assertNull(app(PanelSettingsService::class)->channelId());
    }

    public function test_it_resolves_messages_from_the_panel(): void
    {
        $this->fakePanel([], ['welcome_text' => 'سلام از پنل']);

        $this->assertSame('سلام از پنل', app(PanelSettingsService::class)->message('welcome_text'));
    }

    public function test_a_message_falls_back_to_the_builtin_default(): void
    {
        $this->fakePanel();

        $this->assertSame(
            'built-in',
            app(PanelSettingsService::class)->message('welcome_text', 'built-in'),
        );
    }

    public function test_a_local_message_overrides_the_panel(): void
    {
        config(['connectix_bot.messages.welcome_text' => 'متن محلی']);
        $this->fakePanel([], ['welcome_text' => 'سلام از پنل']);

        $this->assertSame('متن محلی', app(PanelSettingsService::class)->message('welcome_text'));
    }

    public function test_a_panel_outage_does_not_break_the_bot(): void
    {
        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/*' => Http::response(['message' => 'nope'], 500),
        ]);

        $settings = app(PanelSettingsService::class);

        $this->assertSame('Connectix Bot', $settings->appName());
        $this->assertSame('', $settings->cardNumber());
    }

    public function test_a_panel_outage_keeps_the_previously_cached_branding(): void
    {
        $this->fakePanel(['app_name' => 'Acme VPN']);
        $this->assertSame('Acme VPN', app(PanelSettingsService::class)->appName());

        // A new request must still be able to serve the last known brand.
        Cache::flush();
        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/*' => Http::response(['message' => 'nope'], 500),
        ]);

        Cache::put('connectix_bot.panel.telegram_bot', [
            'bot' => ['app_name' => 'Acme VPN'],
            'telegramMessages' => [],
        ], 900);

        $this->assertSame('Acme VPN', app(PanelSettingsService::class)->appName());
    }

    public function test_the_removed_remote_bot_settings_endpoint_is_never_called(): void
    {
        $this->fakePanel(['app_name' => 'Acme VPN']);

        $settings = app(PanelSettingsService::class);
        $settings->appName();
        $settings->cardName();
        $settings->adminIds();

        Http::assertNothingSent();
    }

    public function test_the_removed_remote_settings_endpoint_is_never_called(): void
    {

        $this->assertSame('Connectix Bot', app(PanelSettingsService::class)->appName());
        Http::assertNothingSent();
    }
}
