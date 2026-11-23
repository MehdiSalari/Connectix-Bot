<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\GatewayOrder;
use App\Models\User;
use App\Services\Gateways\PublicSalesChannelService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Telegram\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicSalesChannelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token']);
        Http::preventStrayRequests();
    }

    private function service(): PublicSalesChannelService
    {
        return $this->app->make(PublicSalesChannelService::class);
    }

    private function configure(array $values): void
    {
        $this->app->make(PanelSettingsService::class)->saveOverrides($values);
        $this->app->forgetInstance(PanelSettingsService::class);
        $this->app->forgetInstance(PublicSalesChannelService::class);
    }

    public function test_v8_defaults_keep_announcements_wallet_and_amount_disabled(): void
    {
        $settings = $this->service()->settings();

        $this->assertFalse($settings['on']);
        $this->assertSame('', $settings['chat']);
        $this->assertFalse($settings['wallet']);
        $this->assertFalse($settings['amount']);
        $this->assertTrue($settings['footer']);
        $this->assertNull($this->service()->build(['kind' => 'wallet', 'chat_id' => '123456789']));
    }

    public function test_disabled_announcement_is_skipped_without_telegram_request(): void
    {
        $order = GatewayOrder::query()->create([
            'token' => 'public-disabled-order', 'chat_id' => '123456789', 'kind' => 'buy',
            'gateway' => 'zarinpal', 'amount_toman' => 25000, 'amount_sent' => 250000,
            'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now(), 'paid_at' => now(),
        ]);

        $this->service()->dispatch((int) $order->id);

        $this->assertDatabaseHas('public_sales_announcements', ['gateway_order_id' => $order->id, 'status' => 'skipped']);
        Http::assertNothingSent();
    }

    public function test_wallet_and_amount_lines_are_independent_opt_ins(): void
    {
        User::query()->create(['chat_id' => '123456789', 'telegram_id' => 'ali_reza', 'name' => 'Ali']);
        $order = ['kind' => 'wallet', 'chat_id' => '123456789', 'amount_toman' => 250000, 'paid_at' => now()];
        $this->assertNull($this->service()->build($order));

        $this->configure(['gw_pub_wallet' => '1', 'gw_pub_amount' => '0']);
        $withoutAmount = $this->service()->build($order);
        $this->assertIsString($withoutAmount);
        $this->assertStringContainsString('شارژ کیف پول', $withoutAmount);
        $this->assertStringNotContainsString('مبلغ:', $withoutAmount);

        $this->configure(['gw_pub_wallet' => '1', 'gw_pub_amount' => '1']);
        $withAmount = $this->service()->build($order);
        $this->assertStringContainsString('250,000 تومان', (string) $withAmount);
    }

    public function test_emoji_slots_escape_html_and_mask_customer_identifiers_like_v8(): void
    {
        User::query()->create(['chat_id' => '123456789', 'telegram_id' => 'ali_reza', 'name' => 'Ali']);
        $this->configure([
            'gw_pub_emojis' => json_encode(['title' => ['emoji' => '<b>', 'custom' => '12345']], JSON_UNESCAPED_UNICODE),
        ]);

        $html = (string) $this->service()->build([
            'kind' => 'buy', 'chat_id' => '123456789', 'amount_toman' => 25000, 'paid_at' => now(),
        ]);

        $this->assertStringContainsString('<tg-emoji emoji-id="12345">&lt;b&gt;</tg-emoji>', $html);
        $this->assertStringContainsString('@al•••za', $html);
        $this->assertStringContainsString('123•••789', $html);
        $this->assertStringNotContainsString('ali_reza', $html);
        $this->assertStringNotContainsString('123456789', $html);
        $this->assertSame('@al•••za', PublicSalesChannelService::maskUsername('@ali_reza'));
        $this->assertSame('123•••789', PublicSalesChannelService::maskId('123-456-789'));
        $this->assertSame('بدون نام‌کاربری', PublicSalesChannelService::maskUsername('x'));
    }

    public function test_gateway_kind_keeps_new_purchase_distinct_from_renewal_after_client_id_is_replaced(): void
    {
        User::query()->create(['chat_id' => '123456789', 'telegram_id' => 'ali_reza', 'name' => 'Ali']);
        $paymentId = DB::table('payments')->insertGetId([
            'chat_id' => '123456789', 'plan_id' => null, 'client_id' => 'remote-client-id',
            'price' => 25000, 'method' => 'gateway', 'is_paid' => '1',
            'created_at' => now(),
        ]);

        $buy = $this->service()->build([
            'kind' => 'buy', 'payment_id' => $paymentId, 'chat_id' => '123456789', 'paid_at' => now(),
        ]);
        $renew = $this->service()->build([
            'kind' => 'renew', 'payment_id' => $paymentId, 'chat_id' => '123456789', 'paid_at' => now(),
        ]);

        $this->assertStringContainsString('خرید اکانت', (string) $buy);
        $this->assertStringNotContainsString('تمدید اکانت', (string) $buy);
        $this->assertStringContainsString('تمدید اکانت', (string) $renew);
    }

    public function test_test_message_updates_status_and_uses_sample_masked_data(): void
    {
        $this->configure(['gw_pub_chat' => '@saleschannel', 'gw_pub_amount' => '1']);
        Http::fake(['https://api.telegram.org/bottest-token/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'connectixbot']]),
            'https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 10]])]);

        $result = $this->service()->sendTest();

        $this->assertTrue($result['ok']);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] === '@saleschannel'
            && str_contains((string) $request['text'], '@al•••ei')
            && str_contains((string) $request['text'], '250,000 تومان'));
        $this->assertStringContainsString('آخرین ارسال آزمایشی موفق:', (string) \DB::table('panel_settings')->where('setting_key', 'gw_pub_status')->value('setting_value'));
    }

    public function test_duplicate_dispatches_claim_one_durable_delivery(): void
    {
        $this->configure(['gw_pub_on' => '1', 'gw_pub_chat' => '@saleschannel', 'gw_pub_footer' => '0']);
        User::query()->create(['chat_id' => '123456789', 'telegram_id' => 'ali_reza', 'name' => 'Ali']);
        $order = GatewayOrder::query()->create([
            'token' => 'public-duplicate-order', 'chat_id' => '123456789', 'kind' => 'buy',
            'gateway' => 'zarinpal', 'amount_toman' => 25000, 'amount_sent' => 250000,
            'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now(), 'paid_at' => now(),
        ]);
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 11]])]);

        $this->service()->dispatch((int) $order->id);
        $this->service()->dispatch((int) $order->id);

        $this->assertDatabaseHas('public_sales_announcements', ['gateway_order_id' => $order->id, 'status' => 'sent']);
        $messages = Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/sendMessage'));
        $this->assertCount(1, $messages);
    }

    public function test_telegram_transport_errors_never_persist_the_bot_token(): void
    {
        $this->configure(['gw_pub_on' => '1', 'gw_pub_chat' => '@saleschannel', 'gw_pub_footer' => '0']);
        $order = GatewayOrder::query()->create([
            'token' => 'public-secret-order', 'chat_id' => '123456789', 'kind' => 'buy',
            'gateway' => 'zarinpal', 'amount_toman' => 25000, 'amount_sent' => 250000,
            'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now(), 'paid_at' => now(),
        ]);
        $telegram = \Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('sendMessage')->once()->andThrow(
            new \RuntimeException('GET https://api.telegram.org/bottest-token/sendMessage failed')
        );
        $this->app->instance(TelegramService::class, $telegram);
        $this->app->forgetInstance(PublicSalesChannelService::class);

        $this->service()->dispatch((int) $order->id);

        $error = (string) \DB::table('public_sales_announcements')->where('gateway_order_id', $order->id)->value('last_error');
        $status = (string) \DB::table('panel_settings')->where('setting_key', 'gw_pub_status')->value('setting_value');
        $this->assertStringNotContainsString('test-token', $error);
        $this->assertStringNotContainsString('test-token', $status);
        $this->assertStringContainsString('[redacted]', $error);
    }
}
