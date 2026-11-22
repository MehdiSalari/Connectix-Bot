<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\ConnectixApiException;
use App\Services\Connectix\ConnectixService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The HTTP rules of the Connectix client: retrying idempotent GETs through
 * transient transport failures, never retrying POSTs, and listing clients
 * through the endpoint the live panel actually serves.
 *
 * A live paid order was lost to a single 10s connect timeout on the
 * read-back after clients/store, so idempotent GETs are retried and POSTs
 * are not: a second clients/store would create a second account on the
 * panel. The retries are driven through faked `ConnectionException`s, which
 * is what the HTTP layer throws when cURL reports a transport failure.
 */
class ConnectixApiRetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.connectix.token' => 'panel-token',
            'connectix_bot.connectix.get_attempts' => 3,
        ]);

        Http::preventStrayRequests();
    }

    public function test_a_get_survives_transient_transport_failures(): void
    {
        $attempts = 0;

        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/clients/show*' => function () use (&$attempts) {
                $attempts++;

                if ($attempts < 3) {
                    throw new ConnectionException(
                        'cURL error 28: Connection timed out after 10003 milliseconds',
                    );
                }

                return Http::response(['client' => ['id' => 'abc', 'username' => 'u']], 200);
            },
        ]);

        $client = app(ConnectixService::class)->getClientData('abc');

        $this->assertNotNull($client);
        $this->assertSame('u', $client['username']);
        $this->assertSame(3, $attempts, 'the GET is sent until it succeeds or the attempts run out');
    }

    public function test_a_get_that_never_connects_gives_up_after_the_configured_attempts(): void
    {
        $attempts = 0;

        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/clients/show*' => function () use (&$attempts) {
                $attempts++;

                throw new ConnectionException('cURL error 28: Connection timed out');
            },
        ]);

        try {
            app(ConnectixService::class)->getClientData('abc');
            $this->fail('the transport failure must surface once the attempts are spent');
        } catch (ConnectixApiException $e) {
            $this->assertSame(3, $attempts);
            $this->assertStringContainsString('could not be reached', $e->getMessage());
        }
    }

    public function test_a_post_is_never_retried(): void
    {
        $attempts = 0;

        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/clients/store' => function () use (&$attempts) {
                $attempts++;

                throw new ConnectionException('cURL error 28: Connection timed out');
            },
        ]);

        try {
            app(ConnectixService::class)->createClient('Ali', 555, 'ali', 'plan-1');
            $this->fail('the transport failure must surface');
        } catch (ConnectixApiException $e) {
            $this->assertSame(1, $attempts, 'a POST is sent exactly once so no second account appears');
            $this->assertNull($e->statusCode(), 'a transport failure has no HTTP response status');
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious(), 'the transport cause is retained so provisioning can classify the result as ambiguous');
        }
    }

    public function test_only_transport_failures_that_prove_the_request_was_not_sent_are_safe_to_fail_over(): void
    {
        $connectFailure = ConnectixApiException::transport(
            'clients/store',
            'cURL error 7: Failed to connect',
            new ConnectionException('cURL error 7: Failed to connect'),
        );
        $connectTimeout = ConnectixApiException::transport(
            'clients/store',
            'cURL error 28: Connection timed out after 10000 milliseconds',
            new ConnectionException('cURL error 28: Connection timed out after 10000 milliseconds'),
        );
        $readTimeout = ConnectixApiException::transport(
            'clients/store',
            'cURL error 28: Operation timed out after 30000 milliseconds with 0 bytes received',
            new ConnectionException('cURL error 28: Operation timed out after 30000 milliseconds with 0 bytes received'),
        );

        $this->assertTrue($connectFailure->isProvenNotSent());
        $this->assertTrue($connectTimeout->isProvenNotSent());
        $this->assertFalse($readTimeout->isProvenNotSent());
        $this->assertFalse(ConnectixApiException::transport('clients/store', 'unknown')->isProvenNotSent());
    }

    public function test_the_client_listing_hits_the_endpoint_the_panel_serves(): void
    {
        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/clients*' => Http::response([
                'total_clients' => 1,
                'clients' => ['data' => [['id' => 'abc', 'username' => 'u']]],
            ], 200),
        ]);

        $payload = app(ConnectixService::class)->listClients(2);

        $this->assertSame('abc', $payload['clients']['data'][0]['id']);

        $recorded = Http::recorded(
            static fn (Request $request): bool => str_contains($request->url(), '/clients?page=2'),
        );

        $this->assertTrue($recorded->isNotEmpty(), 'the listing request must carry the requested page');
    }
}
