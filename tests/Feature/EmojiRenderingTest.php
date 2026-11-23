<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Bot\EmojiService;
use App\Services\Features\PostConfigService;
use App\Services\Telegram\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmojiRenderingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
    }

    public function test_plain_text_renderer_escapes_html_and_replaces_only_valid_custom_emoji_placeholders(): void
    {
        $rendered = EmojiService::renderText('A <b>literal</b> & {emoji:123456:🎉} {emoji:'.str_repeat('9', 33).':x}');

        $this->assertSame(
            'A &lt;b&gt;literal&lt;/b&gt; &amp; <tg-emoji emoji-id="123456">🎉</tg-emoji> {emoji:'.str_repeat('9', 33).':x}',
            $rendered,
        );
    }

    public function test_html_renderer_preserves_existing_tags_and_replaces_placeholder_only(): void
    {
        $this->assertSame(
            '<b>سلام</b> &amp; <tg-emoji emoji-id="123456">🔥</tg-emoji>',
            EmojiService::renderHtml('<b>سلام</b> &amp; {emoji:123456:🔥}'),
        );
        $this->assertSame('<b>safe</b>', EmojiService::renderHtml('<b>safe</b>'));
    }

    public function test_telegram_message_photo_caption_and_edit_paths_render_existing_html_placeholders(): void
    {
        $telegram = app(TelegramService::class);
        $expected = '<b>سلام</b> <tg-emoji emoji-id="123456">🎉</tg-emoji>';

        $telegram->sendMessage('555', '<b>سلام</b> {emoji:123456:🎉}', ['parse_mode' => 'HTML']);
        $telegram->sendPhoto('555', 'file-id', ['caption' => '<b>سلام</b> {emoji:123456:🎉}', 'parse_mode' => 'HTML']);
        $telegram->editMessageText('555', 42, '<b>سلام</b> {emoji:123456:🎉}', ['parse_mode' => 'HTML']);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/sendMessage') && ($request['text'] ?? null) === $expected);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/sendPhoto') && ($request['caption'] ?? null) === $expected);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/editMessageText') && ($request['text'] ?? null) === $expected);
    }

    public function test_post_config_sample_keeps_trusted_code_markup_while_rendering_custom_emoji(): void
    {
        $service = app(PostConfigService::class);
        $service->saveSettings([
            'enabled' => true,
            'text' => 'سلام {username} {emoji:123456:🎉}',
            'on_buy' => true,
            'on_renew' => true,
            'on_test' => true,
        ]);

        $this->assertTrue($service->sendSample('555'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/sendMessage')
            && ($request['text'] ?? null) === 'سلام <code>sample_user</code> <tg-emoji emoji-id="123456">🎉</tg-emoji>');
    }
}
