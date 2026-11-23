<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Gateways\GatewayReportService;
use App\Services\Panel\PanelSettingsService;
use App\Support\JalaliCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GatewayReportServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token']);
        Http::preventStrayRequests();
    }

    public function test_chat_ids_are_normalized_like_v8(): void
    {
        $this->assertSame('-1001234567890', GatewayReportService::normalizeChat('1234567890'));
        $this->assertSame('-1001234567890', GatewayReportService::normalizeChat('۱۰۰۱۲۳۴۵۶۷۸۹۰'));
        $this->assertSame('-1001234567890', GatewayReportService::normalizeChat('1001234567890'));
        $this->assertSame('@sales_channel', GatewayReportService::normalizeChat(' @sales_channel '));
        $this->assertSame('-12345', GatewayReportService::normalizeChat('-12345'));
        $this->assertSame(['year' => 1404, 'month' => 1, 'day' => 1], JalaliCalendar::fromGregorian(2025, 3, 21));
    }

    public function test_report_aggregates_paid_sales_wallet_topups_gateway_status_and_new_entities(): void
    {
        $from = '2026-11-23 00:00:00';
        $to = '2026-11-24 00:00:00';
        DB::table('users')->insert(['chat_id' => '555', 'name' => 'Private Customer Name', 'created_at' => '2026-11-23 10:00:00']);
        DB::table('clients')->insert(['id' => 'client-1', 'chat_id' => '555', 'username' => 'private-user', 'created_at' => '2026-11-23 10:01:00']);
        DB::table('payments')->insert([
            'order_number' => 'order-1', 'chat_id' => '555', 'client_id' => 'client-1', 'plan_id' => '1',
            'price' => '120,000 تومان', 'is_paid' => '1', 'method' => 'card',
            'created_at' => '2026-11-23 10:02:00', 'approved_at' => '2026-11-23 10:03:00',
        ]);
        DB::table('wallet_transactions')->insert([
            'wallet_id' => null, 'amount' => '500,000', 'operation' => 'INCREASE', 'chat_id' => '555',
            'status' => 'SUCCESS', 'type' => 'CARD_TO_CARD', 'created_at' => '2026-11-23 10:04:00',
        ]);
        DB::table('gateway_orders')->insert([
            'token' => 'gateway-token-1', 'chat_id' => '555', 'kind' => 'plan', 'gateway' => 'zarinpal',
            'amount_toman' => 120000, 'amount_sent' => 120000, 'status' => 'PAID',
            'created_at' => '2026-11-23 10:05:00', 'updated_at' => '2026-11-23 10:06:00',
        ]);

        $text = app(GatewayReportService::class)->build($from, $to, 'گزارش آزمایشی');

        $this->assertStringContainsString('فروش اشتراک:', $text);
        $this->assertStringContainsString('120,000 تومان', $text);
        $this->assertStringContainsString('کارت به کارت', $text);
        $this->assertStringContainsString('شارژ کیف پول:', $text);
        $this->assertStringContainsString('500,000 تومان', $text);
        $this->assertStringContainsString('درگاه زرین‌پال', $text);
        $this->assertStringContainsString('کاربر جدید: <b>1</b>', $text);
        $this->assertStringContainsString('اکانت جدید: <b>1</b>', $text);
        $this->assertStringNotContainsString('Private Customer Name', $text);
        $this->assertStringNotContainsString('private-user', $text);
    }

    public function test_scheduler_claims_the_day_before_sending_and_never_retries_a_failed_daily_report(): void
    {
        app(PanelSettingsService::class)->saveOverrides([
            'gw_report_on' => '1', 'gw_report_chat' => '-1001234567890', 'gw_report_time' => '23:55',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-11-23 23:56:00', 'Asia/Tehran'));
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'chat not found'], 400)]);

        try {
            $service = app(GatewayReportService::class);
            $first = $service->runIfDue();
            $second = $service->runIfDue();

            $this->assertFalse($first['ok']);
            $this->assertFalse($first['skipped']);
            $this->assertTrue($second['skipped']);
            $this->assertDatabaseHas('panel_settings', ['setting_key' => 'gw_report_last', 'setting_value' => '2026-11-23']);
            $this->assertCount(1, Http::recorded());
        } finally {
            Carbon::setTestNow();
        }
    }
}
