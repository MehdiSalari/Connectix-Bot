<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\ConnectixApiException;
use App\Models\ConnectixOwner;
use App\Models\Panel;
use App\Services\Connectix\ConnectixAccountService;
use App\Services\Connectix\ConnectixService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConnectixApiFailoverTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://seller-api.connectix.vip/externel/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.connectix.base_url' => self::API,
            'connectix_bot.connectix.token' => 'legacy-token',
            'connectix_bot.connectix.timeout' => 5,
            'connectix_bot.connectix.connect_timeout' => 2,
            'connectix_bot.connectix.get_attempts' => 3,
            'connectix_bot.connectix.verify_tls' => true,
            'connectix_bot.connectix.user_agent' => 'Connectix failover tests',
        ]);

        Http::preventStrayRequests();
    }

    private function seller(string $name, string $token, int $priority, array $extra = []): Panel
    {
        return Panel::query()->create([
            'name' => $name,
            'type' => 'connectix',
            'base_url' => self::API,
            'secret' => Crypt::encryptString($token),
            'extra' => $extra,
            'is_active' => true,
            'priority' => $priority,
        ]);
    }

    public function test_get_fails_over_by_priority_and_opens_the_unavailable_accounts_breaker(): void
    {
        $primary = $this->seller('Primary', 'primary-token', 0);
        $secondary = $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients/show?id=client-42' => function (Request $request) {
                if ($request->hasHeader('Authorization', 'Bearer primary-token')) {
                    return Http::response(['message' => 'temporary upstream failure'], 503);
                }

                return Http::response(['client' => ['id' => 'client-42', 'username' => 'sample']], 200);
            },
        ]);

        $client = app(ConnectixService::class)->getClientData('client-42');

        $this->assertSame('sample', $client['username']);
        $this->assertTrue((bool) $primary->fresh()->extra['breaker_open']);
        $this->assertSame($secondary->id, ConnectixOwner::query()->where('client_id', 'client-42')->value('panel_id'));
        Http::assertSentCount(2);
    }

    public function test_owner_affinity_tries_the_known_seller_before_the_higher_priority_account(): void
    {
        $primary = $this->seller('Primary', 'primary-token', 0);
        $secondary = $this->seller('Secondary', 'secondary-token', 1);
        app(ConnectixAccountService::class)->rememberOwners(['client-42' => $secondary->id]);

        Http::fake([
            self::API.'/clients/show?id=client-42' => Http::response([
                'client' => ['id' => 'client-42', 'username' => 'owned-client'],
            ], 200),
        ]);

        $client = app(ConnectixService::class)->getClientData('client-42');

        $this->assertSame('owned-client', $client['username']);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secondary-token'));
        Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer primary-token'));
        $this->assertSame($secondary->id, ConnectixOwner::query()->where('client_id', 'client-42')->value('panel_id'));
    }

    public function test_a_known_client_owner_is_never_replaced_by_another_seller_when_disabled(): void
    {
        $owner = $this->seller('Owner', 'owner-token', 1);
        $owner->forceFill(['is_active' => false])->save();
        $this->seller('Other', 'other-token', 0);
        app(ConnectixAccountService::class)->rememberOwners(['client-42' => $owner->id]);

        try {
            app(ConnectixService::class)->getClientData('client-42');
            $this->fail('a client must never be looked up on a seller other than its known owner');
        } catch (ConnectixApiException $exception) {
            $this->assertSame(503, $exception->statusCode());
            $this->assertStringContainsString('owning Connectix seller account', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_an_open_breaker_skips_the_account_until_its_twenty_second_cooldown_expires(): void
    {
        $primary = $this->seller('Primary', 'primary-token', 0, [
            'breaker_open' => true,
            'last_fail_at' => now()->subSeconds(10)->timestamp,
            'last_fail_code' => 503,
        ]);
        $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients/show?id=client-42' => Http::response([
                'client' => ['id' => 'client-42', 'username' => 'secondary-client'],
            ], 200),
        ]);

        $client = app(ConnectixService::class)->getClientData('client-42');

        $this->assertSame('secondary-client', $client['username']);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secondary-token'));
        Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer primary-token'));
        $this->assertTrue((bool) $primary->fresh()->extra['breaker_open']);
    }

    public function test_a_half_open_account_is_probed_after_the_cooldown_and_closed_on_success(): void
    {
        $primary = $this->seller('Primary', 'primary-token', 0, [
            'breaker_open' => true,
            'last_fail_at' => now()->subSeconds(21)->timestamp,
            'last_fail_code' => 503,
        ]);
        $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients/show?id=client-42' => function (Request $request) {
                return $request->hasHeader('Authorization', 'Bearer primary-token')
                    ? Http::response(['client' => ['id' => 'client-42', 'username' => 'recovered']], 200)
                    : Http::response(['client' => ['id' => 'client-42', 'username' => 'secondary']], 200);
            },
        ]);

        $client = app(ConnectixService::class)->getClientData('client-42');

        $this->assertSame('recovered', $client['username']);
        $this->assertFalse((bool) $primary->fresh()->extra['breaker_open']);
        $this->assertNotEmpty($primary->fresh()->extra['recovered_at']);
        Http::assertSentCount(1);
    }

    public function test_ambiguous_write_timeout_never_fails_over_to_a_second_seller(): void
    {
        $this->seller('Primary', 'primary-token', 0);
        $this->seller('Secondary', 'secondary-token', 1);
        $attempts = 0;

        Http::fake([
            self::API.'/clients/store' => function () use (&$attempts) {
                $attempts++;
                throw new ConnectionException('cURL error 28: Operation timed out after 30000 milliseconds with 0 bytes received');
            },
        ]);

        try {
            app(ConnectixService::class)->createClient(
                'Buyer',
                '100',
                'buyer',
                'plan-1',
                originPanelId: 1,
                planTitle: '(1x) 10GB-1M',
            );
            $this->fail('an ambiguous write timeout must be returned without retrying another seller');
        } catch (ConnectixApiException $exception) {
            $this->assertNull($exception->statusCode());
            $this->assertFalse($exception->isProvenNotSent());
        }

        $this->assertSame(1, $attempts);
        Http::assertSentCount(0, 'Laravel does not record a request when the fake throws before returning a response.');
    }

    public function test_proven_connect_failure_can_fail_over_and_translate_plan_id_by_exact_title(): void
    {
        $primary = $this->seller('Primary', 'primary-token', 0);
        $secondary = $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients/store' => function (Request $request) {
                if ($request->hasHeader('Authorization', 'Bearer primary-token')) {
                    throw new ConnectionException('cURL error 7: Failed to connect to seller-api.connectix.vip');
                }

                return Http::response(['client_id' => 'created-on-secondary'], 200);
            },
            self::API.'/plans?is_archived=false' => Http::response(['seller_plan_group' => [[
                'name' => 'default',
                'seller_plans' => [[
                    'id' => 77,
                    'title' => '(1x) 10GB-1M',
                ]],
            ]]], 200),
        ]);

        $result = app(ConnectixService::class)->createClient(
            'Buyer',
            '100',
            'buyer',
            'plan-from-primary',
            originPanelId: (int) $primary->id,
            planTitle: '(1x) 10GB-1M',
        );

        $this->assertSame('created-on-secondary', $result['client_id']);
        $this->assertTrue((bool) $primary->fresh()->extra['breaker_open']);
        $this->assertSame($secondary->id, ConnectixOwner::query()->where('client_id', 'created-on-secondary')->value('panel_id'));
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secondary-token')
            && str_contains($request->body(), '77'));
        Http::assertSentCount(2);
    }

    public function test_explicit_create_rejection_can_fail_over_and_translate_the_plan_for_the_next_seller(): void
    {
        $primary = $this->seller('Primary', 'primary-token', 0);
        $secondary = $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients/store' => function (Request $request) {
                return $request->hasHeader('Authorization', 'Bearer primary-token')
                    ? Http::response(['message' => 'account quota reached'], 403)
                    : Http::response(['client_id' => 'created-on-secondary'], 200);
            },
            self::API.'/plans?is_archived=false' => Http::response(['seller_plan_group' => [[
                'name' => 'default',
                'seller_plans' => [[
                    'id' => 77,
                    'title' => '(1x) 10GB-1M',
                ]],
            ]]], 200),
        ]);

        $result = app(ConnectixService::class)->createClient(
            'Buyer', '100', 'buyer', 'plan-from-primary',
            originPanelId: (int) $primary->id,
            planTitle: '(1x) 10GB-1M',
        );

        $this->assertSame('created-on-secondary', $result['client_id']);
        $this->assertSame($secondary->id, ConnectixOwner::query()->where('client_id', 'created-on-secondary')->value('panel_id'));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secondary-token')
            && str_contains($request->body(), '77'));
    }

    public function test_ambiguous_server_error_on_create_does_not_fail_over_to_another_seller(): void
    {
        $this->seller('Primary', 'primary-token', 0);
        $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients/store' => Http::response(['message' => 'upstream unavailable'], 503),
        ]);

        try {
            app(ConnectixService::class)->createClient('Buyer', '100', 'buyer', 'plan-1', originPanelId: 1);
            $this->fail('a 503 after POST is ambiguous and must not be retried against another seller');
        } catch (ConnectixApiException $exception) {
            $this->assertSame(503, $exception->statusCode());
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer primary-token'));
    }

    public function test_http_408_on_create_is_ambiguous_and_does_not_fail_over(): void
    {
        $this->seller('Primary', 'primary-token', 0);
        $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients/store' => Http::response(['message' => 'request timeout'], 408),
        ]);

        try {
            app(ConnectixService::class)->createClient('Buyer', '100', 'buyer', 'plan-1', originPanelId: 1);
            $this->fail('HTTP 408 does not prove that the seller did not commit the create');
        } catch (ConnectixApiException $exception) {
            $this->assertSame(408, $exception->statusCode());
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer primary-token'));
    }

    public function test_ambiguous_delete_does_not_continue_to_another_seller_with_a_colliding_client_id(): void
    {
        $this->seller('Primary', 'primary-token', 0);
        $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients/delete' => Http::response(['message' => 'upstream unavailable'], 500),
        ]);

        try {
            app(ConnectixService::class)->deleteClient('client-42');
            $this->fail('an ambiguous delete must not be retried against another seller account');
        } catch (ConnectixApiException $exception) {
            $this->assertSame(500, $exception->statusCode());
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer primary-token'));
    }

    public function test_custom_plan_write_endpoints_are_pinned_to_the_primary_account(): void
    {
        $this->seller('Primary', 'primary-token', 0);
        $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/plans/store' => Http::response(['message' => 'primary unavailable'], 503),
        ]);

        try {
            app(ConnectixService::class)->storeSellerPlan(['group_id' => 1, 'traffic_amount' => 10]);
            $this->fail('custom plan creation must not silently move to another seller');
        } catch (ConnectixApiException $exception) {
            $this->assertSame(503, $exception->statusCode());
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer primary-token'));
    }

    public function test_client_sync_listing_aggregates_each_active_seller_and_remembers_owners(): void
    {
        $primary = $this->seller('Primary', 'primary-token', 0);
        $secondary = $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients?page=1' => function (Request $request) {
                return $request->hasHeader('Authorization', 'Bearer primary-token')
                    ? Http::response(['clients' => ['data' => [['id' => 'primary-client']], 'total' => 1]], 200)
                    : Http::response(['clients' => ['data' => [['id' => 'secondary-client']], 'total' => 1]], 200);
            },
        ]);

        $payload = app(ConnectixService::class)->listClients(1);

        $this->assertSame(['primary-client', 'secondary-client'], array_column($payload['clients']['data'], 'id'));
        $this->assertSame(2, $payload['clients']['total']);
        $this->assertSame($primary->id, ConnectixOwner::query()->where('client_id', 'primary-client')->value('panel_id'));
        $this->assertSame($secondary->id, ConnectixOwner::query()->where('client_id', 'secondary-client')->value('panel_id'));
        Http::assertSentCount(2);
    }

    public function test_client_sync_fails_closed_when_two_sellers_return_the_same_remote_client_id(): void
    {
        $this->seller('Primary', 'primary-token', 0);
        $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/clients?page=1' => Http::response([
                'clients' => ['data' => [['id' => 'colliding-client']], 'total' => 1],
            ], 200),
        ]);

        try {
            app(ConnectixService::class)->listClients(1);
            $this->fail('a client id collision across seller accounts must not be silently assigned to one owner');
        } catch (ConnectixApiException $exception) {
            $this->assertSame(409, $exception->statusCode());
            $this->assertStringContainsString('ownership is ambiguous', $exception->getMessage());
        }

        $this->assertSame(0, ConnectixOwner::query()->count());
        Http::assertSentCount(2);
    }

    public function test_plan_catalogue_retains_the_seller_that_supplied_each_plan_after_get_failover(): void
    {
        $primary = $this->seller('Primary', 'primary-token', 0);
        $secondary = $this->seller('Secondary', 'secondary-token', 1);

        Http::fake([
            self::API.'/plans?is_archived=false' => function (Request $request) {
                return $request->hasHeader('Authorization', 'Bearer primary-token')
                    ? Http::response(['message' => 'temporarily unavailable'], 503)
                    : Http::response(['plans' => [[
                        'id' => 'secondary-plan-7',
                        'title' => '(1x) 10GB-1M',
                        'group' => ['id' => 2, 'name' => 'default'],
                    ]]], 200);
            },
            self::API.'/plans/options' => Http::response([
                'groups' => [['id' => 2, 'name' => 'default']],
                'credit_times' => [],
            ], 200),
        ]);

        $payload = app(ConnectixService::class)->getSellerPlansPayload();
        $plan = $payload['seller_plan_group'][0]['seller_plans'][0];

        $this->assertSame('secondary-plan-7', $plan['id']);
        $this->assertSame($secondary->id, $plan['_panel_id']);
        $this->assertTrue((bool) $primary->fresh()->extra['breaker_open']);
    }

    public function test_all_disabled_seller_accounts_do_not_fall_back_to_the_legacy_environment_token(): void
    {
        $this->seller('Disabled', 'disabled-token', 0)->forceFill(['is_active' => false])->save();

        try {
            app(ConnectixService::class)->getClientData('client-42');
            $this->fail('disabled accounts must not silently use the legacy environment token');
        } catch (ConnectixApiException $exception) {
            $this->assertNull($exception->statusCode());
            $this->assertStringContainsString('inactive', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_an_empty_but_readable_account_pool_does_not_silently_use_the_legacy_token(): void
    {
        try {
            app(ConnectixService::class)->getClientData('client-42');
            $this->fail('a readable but empty seller pool must be configured explicitly');
        } catch (ConnectixApiException $exception) {
            $this->assertStringContainsString('No Connectix seller account is configured', $exception->getMessage());
        }

        Http::assertNothingSent();
    }
}
