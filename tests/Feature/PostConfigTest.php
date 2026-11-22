<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Features\PostConfigService;
use App\Services\Telegram\GlassButtonsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PostConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token']);
        Http::preventStrayRequests();
    }

    private function user(): User
    {
        return User::query()->create([
            'chat_id' => '9001', 'telegram_id' => 'tg-9001', 'name' => 'Post Config User', 'test' => false,
        ]);
    }

    public function test_glass_buttons_reject_unsafe_urls_and_normalize_telegram_handles(): void
    {
        $buttons = app(GlassButtonsService::class);
        $rows = $buttons->normalizeRows([
            [
                ['text' => 'Docs', 'url' => '@connectix_help', 'style' => 'primary', 'emoji_id' => '123456'],
                ['text' => 'Unsafe', 'url' => 'javascript:alert(1)', 'style' => 'danger'],
                ['text' => 'Credentials', 'url' => 'https://user:pass@example.test/path'],
            ],
        ]);

        $this->assertCount(1, $rows);
        $this->assertCount(1, $rows[0]);
        $this->assertSame('https://t.me/connectix_help', $rows[0][0]['url']);
        $this->assertSame('https://t.me/connectix_help', $buttons->cleanUrl('t.me/connectix_help'));
        $this->assertSame('', $buttons->cleanUrl('https://example.test/a path'));
        $this->assertSame('', $buttons->cleanUrl("https://example.test/line\nbreak"));
        $markup = $buttons->markup($rows);
        $this->assertSame('primary', $markup['inline_keyboard'][0][0]['style']);
        $this->assertSame('123456', $markup['inline_keyboard'][0][0]['icon_custom_emoji_id']);
        $this->assertArrayNotHasKey('style', $buttons->markup($rows, false)['inline_keyboard'][0][0]);
    }

    public function test_post_config_is_sent_only_for_enabled_context_and_renders_variables_and_buttons(): void
    {
        $this->user();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
        $service = app(PostConfigService::class);
        $service->saveSettings([
            'enabled' => true,
            'text' => 'سلام {name}؛ اکانت {username} آماده است.',
            'on_buy' => true,
            'on_renew' => false,
            'on_test' => true,
            'buttons' => [[['text' => 'راهنما', 'url' => 'https://example.test/help', 'style' => 'success']]],
        ]);

        $this->assertFalse($service->send('9001', 'renew', ['username' => 'sample']));
        $this->assertTrue($service->send('9001', 'buy', ['username' => 'sample-user', 'client_id' => 'client-1']));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'sendMessage')
            && str_contains((string) $request['text'], 'Post Config User')
            && str_contains((string) $request['text'], 'sample-user'));
        Http::assertSentCount(1);
    }

    public function test_free_test_context_and_admin_sample_follow_the_legacy_switch_rules(): void
    {
        $this->user();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 4]], 200)]);
        $service = app(PostConfigService::class);
        $service->saveSettings([
            'enabled' => false,
            'text' => 'سلام {name}؛ {username}',
            'on_buy' => false,
            'on_renew' => false,
            'on_test' => true,
        ]);

        $this->assertFalse($service->send('9001', 'test'));
        $this->assertTrue($service->sendSample('9001'));
        Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'sample_user'));

        $service->saveSettings([
            'enabled' => true,
            'text' => 'سلام {name}؛ {username}',
            'on_buy' => false,
            'on_renew' => false,
            'on_test' => true,
        ]);
        $this->assertTrue($service->send('9001', 'test', ['username' => 'free-test-user']));
        Http::assertSent(fn ($request): bool => str_contains((string) $request['text'], 'free-test-user'));
        Http::assertSentCount(2);
    }

    public function test_explicit_telegram_style_rejection_falls_back_without_style_once(): void
    {
        $this->user();
        Http::fakeSequence('https://api.telegram.org/*')
            ->push(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_STYLE_INVALID'], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 2]], 200);
        $service = app(PostConfigService::class);
        $service->saveSettings([
            'enabled' => true,
            'text' => 'پیام آزمایشی',
            'on_buy' => true,
            'buttons' => [[['text' => 'راهنما', 'url' => 'https://example.test', 'style' => 'primary']]],
        ]);

        $this->assertTrue($service->send('9001', 'buy'));
        Http::assertSentCount(2);
    }

    public function test_explicit_html_entity_rejection_falls_back_to_plain_text(): void
    {
        $this->user();
        Http::fakeSequence('https://api.telegram.org/*')
            ->push(['ok' => false, 'error_code' => 400, 'description' => "Bad Request: can't parse entities"], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 3]], 200);
        $service = app(PostConfigService::class);
        $service->saveSettings([
            'enabled' => true,
            'text' => '<b>سلام {name}</b>',
            'on_buy' => true,
            'buttons' => [[['text' => 'راهنما', 'url' => 'https://example.test/help']]],
        ]);

        $this->assertTrue($service->send('9001', 'buy'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => isset($request['reply_markup'])
            && str_contains((string) $request['reply_markup'], 'راهنما'));
    }

    public function test_transport_failure_is_not_retried_automatically(): void
    {
        $this->user();
        Http::fake(['https://api.telegram.org/*' => Http::failedConnection()]);
        $service = app(PostConfigService::class);
        $service->saveSettings(['enabled' => true, 'text' => 'سلام', 'on_buy' => true]);

        $this->assertFalse($service->send('9001', 'buy'));
        Http::assertSentCount(1);
    }
}
