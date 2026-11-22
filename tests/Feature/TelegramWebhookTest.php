<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HandledUpdate;
use App\Services\Telegram\TelegramGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * The webhook contract: authenticate, acknowledge, never leak failures.
 */
class TelegramWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'a-very-long-random-secret';

    /**
     * A minimal but realistic /start update.
     *
     * @return array<string, mixed>
     */
    private function startUpdate(): array
    {
        return [
            'update_id' => 1000,
            'message' => [
                'message_id' => 7,
                'from' => ['id' => 555, 'is_bot' => false, 'first_name' => 'Ali'],
                'chat' => ['id' => 555, 'type' => 'private', 'first_name' => 'Ali', 'username' => 'ali'],
                'date' => 1700000000,
                'text' => '/start',
            ],
        ];
    }

    public function test_it_rejects_a_request_without_the_secret_header(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        $this->postJson('/telegram/webhook', $this->startUpdate())
            ->assertForbidden();
    }

    public function test_it_rejects_a_request_with_a_wrong_secret(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        $this->postJson('/telegram/webhook', $this->startUpdate(), [
            'X-Telegram-Bot-Api-Secret-Token' => 'wrong',
        ])->assertForbidden();
    }

    public function test_it_rejects_a_secret_that_is_a_prefix_of_the_real_one(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        $this->postJson('/telegram/webhook', $this->startUpdate(), [
            'X-Telegram-Bot-Api-Secret-Token' => substr(self::SECRET, 0, 10),
        ])->assertForbidden();
    }

    public function test_it_accepts_a_request_carrying_the_configured_secret(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        $gateway = Mockery::mock(TelegramGateway::class);
        $gateway->shouldReceive('handle')->zeroOrMoreTimes();
        $this->swap(TelegramGateway::class, $gateway);

        $this->postJson('/telegram/webhook', $this->startUpdate(), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk()->assertExactJson(['ok' => true]);
    }

    public function test_it_acknowledges_an_empty_payload_without_touching_the_gateway(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        $gateway = Mockery::mock(TelegramGateway::class);
        $gateway->shouldNotReceive('handle');
        $this->swap(TelegramGateway::class, $gateway);

        $this->postJson('/telegram/webhook', [], [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk()->assertExactJson(['ok' => true]);
    }

    public function test_a_failed_update_is_retryable_and_marked_processed_after_success(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        $gateway = Mockery::mock(TelegramGateway::class);
        $attempt = 0;
        $gateway->shouldReceive('handle')->twice()->andReturnUsing(function () use (&$attempt): void {
            $attempt++;

            if ($attempt === 1) {
                throw new \RuntimeException('temporary failure token=secret-value');
            }
        });
        $this->swap(TelegramGateway::class, $gateway);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];
        $this->postJson('/telegram/webhook', $this->startUpdate(), $headers)
            ->assertStatus(500)->assertExactJson(['ok' => false]);

        $this->assertDatabaseHas('telegram_updates', [
            'update_id' => 1000,
            'status' => 'FAILED',
            'attempts' => 1,
        ]);

        $this->assertDatabaseHas('telegram_updates', [
            'update_id' => 1000,
            'last_error' => 'RuntimeException: temporary failure token=***',
        ]);

        $this->postJson('/telegram/webhook', $this->startUpdate(), $headers)
            ->assertOk()->assertExactJson(['ok' => true]);

        $this->assertDatabaseHas('telegram_updates', [
            'update_id' => 1000,
            'status' => 'PROCESSED',
            'attempts' => 2,
        ]);
    }

    public function test_a_processed_update_is_never_handled_twice(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        $gateway = Mockery::mock(TelegramGateway::class);
        $gateway->shouldReceive('handle')->once();
        $this->swap(TelegramGateway::class, $gateway);

        $headers = ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET];
        $this->postJson('/telegram/webhook', $this->startUpdate(), $headers)->assertOk();
        $this->postJson('/telegram/webhook', $this->startUpdate(), $headers)->assertOk();
    }

    public function test_a_stale_processing_update_can_be_reclaimed_after_worker_crash(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        HandledUpdate::query()->create([
            'update_id' => 1000,
            'handled_at' => now()->subMinutes(6),
            'status' => 'PROCESSING',
            'attempts' => 1,
        ]);

        $gateway = Mockery::mock(TelegramGateway::class);
        $gateway->shouldReceive('handle')->once();
        $this->swap(TelegramGateway::class, $gateway);

        $this->postJson('/telegram/webhook', $this->startUpdate(), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertDatabaseHas('telegram_updates', [
            'update_id' => 1000,
            'status' => 'PROCESSED',
            'attempts' => 2,
        ]);
    }

    public function test_group_updates_are_ignored_before_creating_a_user_or_running_handlers(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        $gateway = Mockery::mock(TelegramGateway::class);
        $gateway->shouldNotReceive('handle');
        $this->swap(TelegramGateway::class, $gateway);

        $payload = $this->startUpdate();
        $payload['update_id'] = 1001;
        $payload['message']['from']['id'] = 777;
        $payload['message']['chat'] = ['id' => -100123, 'type' => 'supergroup', 'title' => 'Customers'];

        $this->postJson('/telegram/webhook', $payload, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk();

        $this->assertDatabaseMissing('users', ['chat_id' => '-100123']);
        $this->assertDatabaseMissing('telegram_updates', ['update_id' => 1001]);
    }

    /**
     * An empty configured secret is a misconfiguration, not a free pass:
     * failing closed keeps anyone from posting updates while the webhook is
     * in an unverified state. A fresh local install gets a random secret
     * written at install time, so this branch only appears on broken setups.
     */
    public function test_it_refuses_requests_when_the_secret_is_blank(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => '']);

        $gateway = Mockery::mock(TelegramGateway::class);
        $gateway->shouldNotReceive('handle');
        $this->swap(TelegramGateway::class, $gateway);

        $this->postJson('/telegram/webhook', $this->startUpdate())->assertForbidden();
    }

    public function test_the_csrf_token_is_not_required_for_the_webhook(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => self::SECRET]);

        $gateway = Mockery::mock(TelegramGateway::class);
        $gateway->shouldReceive('handle')->zeroOrMoreTimes();
        $this->swap(TelegramGateway::class, $gateway);

        // No session, no CSRF token: this mirrors a real Telegram delivery.
        $this->post('/telegram/webhook', $this->startUpdate(), [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ])->assertOk();
    }
}
