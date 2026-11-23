<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Telegram\LegacyKeyboardService;
use App\Services\Telegram\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class LegacyKeyboardServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
    }

    public function test_restart_button_accepts_the_v8_label_and_common_emoji_prefixes(): void
    {
        $this->assertTrue(LegacyKeyboardService::isRestart('شروع مجدد'));
        $this->assertTrue(LegacyKeyboardService::isRestart('🔄 شروع مجدد'));
        $this->assertTrue(LegacyKeyboardService::isRestart('  🔄شروع   مجدد  '));
        $this->assertFalse(LegacyKeyboardService::isRestart('/start'));
        $this->assertFalse(LegacyKeyboardService::isRestart('شروع'));
    }

    public function test_install_sends_one_persistent_restart_keyboard_per_chat(): void
    {
        $service = app(LegacyKeyboardService::class);

        $this->assertTrue($service->install('123456789'));
        $this->assertFalse($service->install('123456789'));

        $this->assertDatabaseHas('reply_kb_state', ['chat_id' => '123456789']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/sendMessage')
            && ($request['reply_markup']['keyboard'][0][0]['text'] ?? null) === 'شروع مجدد'
            && ($request['reply_markup']['is_persistent'] ?? false) === true);
        $this->assertCount(1, Http::recorded());
    }

    public function test_failed_telegram_send_does_not_mark_keyboard_as_installed(): void
    {
        $telegram = Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('sendMessage')->once()->andThrow(new \RuntimeException('offline'));
        $this->app->instance(TelegramService::class, $telegram);

        $this->assertFalse(app(LegacyKeyboardService::class)->install('123456789'));
        $this->assertDatabaseMissing('reply_kb_state', ['chat_id' => '123456789']);
    }
}
