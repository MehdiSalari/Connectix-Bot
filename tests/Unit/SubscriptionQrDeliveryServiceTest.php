<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Telegram\SubscriptionQrDeliveryService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SubscriptionQrDeliveryServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token']);
    }

    public function test_telegram_photo_rejection_falls_back_to_the_subscription_link(): void
    {
        Http::fake([
            'https://api.telegram.org/bottest-token/sendPhoto' => Http::response([
                'ok' => false,
                'error_code' => 400,
                'description' => 'photo rejected',
            ], 400),
            'https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $delivered = app(SubscriptionQrDeliveryService::class)->send(555, 'https://sub.example/private-token');

        $this->assertFalse($delivered);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendPhoto') && $request->isMultipart());
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains((string) ($request['text'] ?? ''), 'https://sub.example/private-token'));
    }

    public function test_it_reports_when_both_photo_and_text_delivery_fail(): void
    {
        Http::fake([
            'https://api.telegram.org/bottest-token/sendPhoto' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'rejected'], 400),
            'https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'rejected'], 400),
        ]);

        $this->assertNull(app(SubscriptionQrDeliveryService::class)->send(555, 'https://sub.example/private-token'));
    }
}
