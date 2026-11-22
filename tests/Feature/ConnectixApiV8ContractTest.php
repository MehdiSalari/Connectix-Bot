<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Connectix\ConnectixService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConnectixApiV8ContractTest extends TestCase
{
    private const API = 'https://seller-api.connectix.vip/externel/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.connectix.base_url' => self::API,
            'connectix_bot.connectix.token' => 'seller-api-test-token',
        ]);

        Http::preventStrayRequests();
    }

    public function test_client_creation_uses_the_v8_multipart_contract(): void
    {
        Http::fake([
            self::API.'/clients/store' => Http::response(['client_id' => 'client-42'], 200),
        ]);

        $result = app(ConnectixService::class)->createClient(
            'Test User',
            '987654321',
            'test_user',
            'plan-7',
            'abc12',
        );

        $this->assertSame('client-42', $result['client_id']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::API.'/clients/store'
            && $request->isMultipart()
            && str_contains($request->body(), 'plan_id')
            && str_contains($request->body(), 'enable_plan_after_first_login')
            && str_contains($request->body(), 'client-42') === false
        );
    }

    public function test_v8_plan_catalogue_and_options_are_normalized_for_domain_services(): void
    {
        Http::fake([
            self::API.'/plans?is_archived=false' => Http::response(['plans' => [[
                'id' => 7,
                'title' => '(1x) 10GB-1M',
                'type' => 'Premium',
                'price' => 12000,
                'count_of_devices' => 1,
                'is_displayed_in_robot' => true,
                'group' => ['id' => 2, 'name' => 'default', 'fa_name' => 'پیش‌فرض'],
            ]]], 200),
            self::API.'/plans/options' => Http::response([
                'groups' => [['id' => 2, 'name' => 'default', 'fa_name' => 'پیش‌فرض']],
                'credit_times' => [['id' => 1, 'period' => 1, 'period_unit' => 'months']],
            ], 200),
        ]);

        $payload = app(ConnectixService::class)->getSellerPlansPayload();
        $plan = $payload['seller_plan_group'][0]['seller_plans'][0];

        $this->assertSame('7', (string) $plan['id']);
        $this->assertSame('(1x) 10GB-1M', $plan['title']);
        $this->assertSame('default', $plan['group_name']);
        $this->assertSame('12000', $plan['sell_price']);
        $this->assertSame('default', $payload['groups'][0]['name']);
        $this->assertSame(30, $payload['periods'][0]['days_count']);
    }

    public function test_seller_token_verification_uses_the_v8_balance_endpoint(): void
    {
        Http::fake([
            self::API.'/seller/balance' => Http::response(['balance' => 50000], 200),
        ]);

        $this->assertTrue(app(ConnectixService::class)->verifySellerToken('token-from-setup'));
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'/seller/balance'
            && $request->hasHeader('Authorization', 'Bearer token-from-setup')
        );
    }

    public function test_client_detail_maps_v8_plan_titles_to_the_legacy_domain_name(): void
    {
        Http::fake([
            self::API.'/clients/show?id=client-42' => Http::response(['client' => [
                'id' => 'client-42',
                'username' => 'sample',
                'plans' => [
                    ['title' => 'Queued', 'is_active' => false, 'used_traffic' => 0.25],
                    ['title' => '(1x) 10GB-1M', 'is_active' => true, 'used_traffic' => 1.5],
                ],
            ]], 200),
        ]);

        $client = app(ConnectixService::class)->getClientData('client-42');

        $this->assertSame('client-42', $client['id']);
        $this->assertSame('(1x) 10GB-1M', $client['plans'][0]['name']);
        $this->assertSame('1.5 GB', $client['plans'][0]['total_used_traffic']);
    }

    public function test_a_legacy_official_base_url_is_mapped_to_the_v8_external_api_host(): void
    {
        config(['connectix_bot.connectix.base_url' => 'https://api.connectix.vip']);
        Http::fake([
            self::API.'/clients/show?id=legacy-client' => Http::response(['client' => ['id' => 'legacy-client']], 200),
        ]);

        app(ConnectixService::class)->getClientData('legacy-client');

        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'/clients/show?id=legacy-client');
    }

    public function test_v8_coupon_fields_and_tehran_date_strings_are_normalized(): void
    {
        Http::fake([
            self::API.'/coupons' => Http::response(['coupons' => [[
                'code' => 'SAVE10',
                'plan_ids' => [7, 8],
                'start_date' => '2026-12-20 00:00:00',
                'end_date' => '2026-12-31 23:59:59',
            ]]], 200),
        ]);

        $coupon = app(ConnectixService::class)->getCoupons()[0];

        $this->assertSame([7, 8], $coupon['plans_ids']);
        $this->assertSame('2026-12-20T00:00:00.000Z', $coupon['start_date_text']);
        $this->assertSame('2026-12-31T23:59:59.000Z', $coupon['end_date_text']);
    }

    public function test_v8_client_lifecycle_write_endpoints_are_exposed(): void
    {
        Http::fake([
            self::API.'/clients/add-plan' => Http::response(['ok' => true], 200),
            self::API.'/clients/extend-plan' => Http::response(['ok' => true], 200),
            self::API.'/clients/update-is-active' => Http::response(['ok' => true], 200),
            self::API.'/clients/delete-plan' => Http::response(['ok' => true], 200),
            self::API.'/clients/update' => Http::response(['ok' => true], 200),
        ]);

        $service = app(ConnectixService::class);
        $service->addPlanToClient('client-42', 'plan-7');
        $service->extendClientPlan('client-42', 'client-plan-1', 30);
        $service->setClientActive('client-42', false);
        $service->deleteClientPlan('client-42', 'client-plan-1');
        $service->updateClient('client-42', ['chat_id' => '987654321', 'name' => 'Updated']);

        Http::assertSentCount(5);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/clients/update')
            && ($request->data()['chat_id'] ?? null) === 987654321
        );
    }

    public function test_v8_custom_seller_plan_endpoints_are_exposed(): void
    {
        Http::fake([
            self::API.'/plans/check-price' => Http::response(['price' => 42000, 'title' => '10GB-1M'], 200),
            self::API.'/plans/store' => Http::response(['plan' => ['id' => 99]], 200),
            self::API.'/plans/delete' => Http::response(['ok' => true], 200),
        ]);

        $service = app(ConnectixService::class);
        $body = [
            'group_id' => 2,
            'count_of_devices' => 1,
            'credit_time_id' => 3,
            'traffic_amount' => 10,
            'is_unlimited' => false,
            'include_gift_days' => false,
        ];

        $this->assertSame(42000, $service->checkSellerPlanPrice($body)['price']);
        $this->assertSame(99, $service->storeSellerPlan($body + [
            'net_profit' => 120,
            'sell_price' => 120,
            'seller_persian_title' => '',
            'seller_english_title' => '',
        ])['plan']['id']);
        $this->assertTrue(is_array($service->deleteSellerPlan('99')));

        Http::assertSentCount(3);
    }

    public function test_client_delete_treats_a_v8_not_found_as_already_deleted(): void
    {
        Http::fake([
            self::API.'/clients/delete' => Http::response(['message' => 'not found'], 404),
        ]);

        $this->assertSame(
            ['ok' => true, 'already_deleted' => true],
            app(ConnectixService::class)->deleteClient('missing-client'),
        );
    }
}
