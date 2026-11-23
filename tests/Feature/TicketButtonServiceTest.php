<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\WinbackLog;
use App\Services\Broadcast\BroadcastService;
use App\Services\Telegram\TicketButtonService;
use App\Services\Winback\WinbackAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TicketButtonServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.broadcast.delay_us' => 0,
        ]);
        Http::preventStrayRequests();
    }

    private function service(): TicketButtonService
    {
        return app(TicketButtonService::class);
    }

    private function user(string $chatId): void
    {
        User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => 'u_'.$chatId,
            'name' => 'User '.$chatId,
            'created_at' => now(),
        ]);
    }

    public function test_ticket_button_settings_round_trip_and_append_preserves_markup_shape(): void
    {
        $this->assertSame($this->service()->append(null), null);
        $this->assertTrue($this->service()->save(true, '🎫 تیکت پشتیبانی'));
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'ticket_button']);

        $json = $this->service()->append(null);
        $decoded = json_decode((string) $json, true);
        $this->assertSame('🎫 تیکت پشتیبانی', $decoded['inline_keyboard'][0][0]['text']);
        $this->assertSame('tickets_new', $decoded['inline_keyboard'][0][0]['callback_data']);
        $this->assertSame($json, $this->service()->append($json), 'An existing ticket button must not be duplicated.');

        $markup = ['inline_keyboard' => [[['text' => 'راهنما', 'url' => 'https://example.test']]]];
        $appended = $this->service()->append($markup);
        $this->assertIsArray($appended);
        $this->assertCount(2, $appended['inline_keyboard']);
        $replyKeyboard = ['keyboard' => [[['text' => 'Reply']]]];
        $this->assertSame($replyKeyboard, $this->service()->append($replyKeyboard));
        $this->assertSame('{invalid', $this->service()->append('{invalid'));
    }

    public function test_broadcast_messages_get_ticket_button_only_when_enabled(): void
    {
        $this->user('501');
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200)]);
        $broadcast = app(BroadcastService::class);
        $job = $broadcast->createJob('SEND', 'پیام همگانی', '10');
        $broadcast->processJob($job['id'], $job['token']);
        Http::assertSent(fn ($request): bool => ! isset($request['reply_markup']));

        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200)]);
        $this->service()->save(true, 'ارسال تیکت');
        $job = $broadcast->createJob('SEND', 'پیام همگانی', '10');
        $broadcast->processJob($job['id'], $job['token']);
        Http::assertSent(fn ($request): bool => isset($request['reply_markup'])
            && str_contains((string) $request['reply_markup'], 'tickets_new'));
    }

    public function test_winback_payload_gets_ticket_button_without_changing_campaign_text(): void
    {
        WinbackLog::query()->create([
            'chat_id' => '501', 'message' => 'سلام {name}', 'coupon_code' => 'BACK10', 'status' => 'QUEUED',
            'created_at' => now(),
        ]);
        $this->service()->save(true, 'ارسال تیکت');
        $payloads = [];

        $result = WinbackAdminService::processQueued(function (array $payload) use (&$payloads): bool {
            $payloads[] = $payload;

            return true;
        });

        $this->assertSame(['sent' => 1, 'failed' => 0, 'total' => 1], $result);
        $this->assertSame('سلام دوست عزیز'."\n\n".'🎁 کد تخفیف بازگشت شما: <code>BACK10</code>', $payloads[0]['text']);
        $this->assertStringContainsString('tickets_new', (string) $payloads[0]['reply_markup']);
        $this->assertSame('SENT', WinbackLog::query()->firstOrFail()->status);
    }
}
