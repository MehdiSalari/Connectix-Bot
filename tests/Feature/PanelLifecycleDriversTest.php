<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Panel;
use App\Services\Panels\Drivers\HiddifyDriver;
use App\Services\Panels\Drivers\MarzbanDriver;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Panels\Drivers\PanelLifecycleDriverInterface;
use App\Services\Panels\Drivers\PasarGuardDriver;
use App\Services\Panels\Drivers\RemnawaveDriver;
use App\Services\Panels\Drivers\XuiDriver;
use App\Services\Panels\PanelNodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PanelLifecycleDriversTest extends TestCase
{
    use RefreshDatabase;

    public function test_marzban_supports_account_lifecycle_and_returns_normalized_data(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ([$request->method(), $path]) {
                ['POST', '/api/admin/token'] => Http::response(['access_token' => 'marzban-token'], 200),
                ['GET', '/api/admin'] => Http::response(['username' => 'admin'], 200),
                ['GET', '/api/inbounds'] => Http::response([['id' => 1, 'protocol' => 'vless']], 200),
                ['POST', '/api/user'] => Http::response(['username' => 'local-user'], 200),
                ['GET', '/api/user/local-user'] => Http::response([
                    'username' => 'local-user', 'status' => 'active', 'used_traffic' => 10,
                    'data_limit' => 100, 'expire' => 1900000000, 'subscription_url' => '/sub/abc',
                    'note' => 'test', 'created_at' => '2026-01-01T00:00:00Z',
                ], 200),
                default => Http::response([], 200),
            };
        });

        $driver = new MarzbanDriver($this->panel('marzban', ['proxies_json' => '{"vless":{}}', 'inbounds_json' => '{}']));
        $this->assertInstanceOf(PanelLifecycleDriverInterface::class, $driver);
        $this->assertTrue($driver->testConnection()['ok']);
        $this->assertSame('local-user', $driver->create('local-user', 30, 10, 2, 'test'));
        $account = $driver->get('local-user');
        $this->assertSame('active', $account['status']);
        $this->assertSame('https://marzban.example/sub/abc', $account['sub']);
        $driver->renew('local-user', 30, 20, 2, 'renewed');
        $driver->setEnabled('local-user', false);
        $driver->setLimit('local-user', 200);
        $driver->resetTraffic('local-user');
        $this->assertTrue($driver->revokeSub('local-user'));
        $driver->delete('local-user');

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user/local-user/revoke_sub'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/api/user/local-user'));
    }

    public function test_xui_supports_create_get_renew_and_mutations_with_session_cookie(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/login') {
                return Http::response(['success' => true], 200, ['Set-Cookie' => '3x-ui=session-token; Path=/']);
            }
            if ($path === '/panel/api/inbounds/get/1') {
                return Http::response(['success' => true, 'obj' => [
                    'protocol' => 'vless',
                    'settings' => json_encode(['clients' => [[
                        'email' => 'local-user', 'id' => 'client-uuid', 'enable' => true,
                        'totalGB' => 10737418240, 'expiryTime' => (time() + 86400) * 1000,
                        'subId' => 'sub-token', 'comment' => 'test', 'created_at' => 0,
                    ]]]),
                ]], 200);
            }
            if (str_contains($path, 'getClientTraffics')) {
                return Http::response(['success' => true, 'obj' => ['up' => 10, 'down' => 20, 'total' => 10737418240]], 200);
            }

            return Http::response(['success' => true], 200);
        });

        $driver = new XuiDriver($this->panel('xui', ['inbound_id' => '1', 'sub_base' => 'https://sub.example']));
        $this->assertTrue($driver->testConnection()['ok']);
        $this->assertSame('local-user', $driver->create('local-user', 30, 10, 2, 'test'));
        $account = $driver->get('local-user');
        $this->assertSame(30, $account['used']);
        $this->assertSame('https://sub.example/sub-token', $account['sub']);
        $driver->renew('local-user', 30, 20, 3, 'renewed');
        $driver->setEnabled('local-user', false);
        $driver->setLimit('local-user', 200);
        $driver->resetTraffic('local-user');
        $this->assertTrue($driver->revokeSub('local-user'));
        $driver->delete('local-user');

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/panel/api/inbounds/addClient'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('Cookie', '3x-ui=session-token'));
    }

    public function test_xui_login_connection_failure_is_definite_pre_send(): void
    {
        Http::fake(function (HttpRequest $request) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/login') {
                throw new ConnectionException('connection refused before login');
            }

            return Http::response(['success' => true], 200);
        });

        try {
            (new XuiDriver($this->panel('xui', ['inbound_id' => '1'])))->create('local-user', 30, 10, 2, 'test');
            $this->fail('A failed login must stop before the account mutation is sent.');
        } catch (PanelDriverException $exception) {
            $this->assertFalse($exception->ambiguous);
        }

        Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/panel/api/inbounds/addClient'));
    }

    public function test_xui_malformed_mutation_response_is_ambiguous(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/login') {
                return Http::response(['success' => true], 200, ['Set-Cookie' => '3x-ui=session-token; Path=/']);
            }
            if ($path === '/panel/api/inbounds/get/1') {
                return Http::response(['success' => true, 'obj' => [
                    'protocol' => 'vless', 'settings' => json_encode(['clients' => []]),
                ]], 200);
            }
            if ($path === '/panel/api/inbounds/addClient') {
                return Http::response('not-json', 200);
            }

            return Http::response(['success' => true], 200);
        });

        try {
            (new XuiDriver($this->panel('xui', ['inbound_id' => '1'])))->create('local-user', 30, 10, 2, 'test');
            $this->fail('A mutation without a valid success envelope must be reviewed manually.');
        } catch (PanelDriverException $exception) {
            $this->assertTrue($exception->ambiguous);
        }
    }

    public function test_xui_usage_read_failure_is_not_reported_as_zero_traffic(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/login') {
                return Http::response(['success' => true], 200, ['Set-Cookie' => '3x-ui=session-token; Path=/']);
            }
            if ($path === '/panel/api/inbounds/get/1') {
                return Http::response(['success' => true, 'obj' => [
                    'protocol' => 'vless',
                    'settings' => json_encode(['clients' => [[
                        'email' => 'local-user', 'id' => 'client-uuid', 'enable' => true,
                        'totalGB' => 1000, 'expiryTime' => (time() + 86400) * 1000,
                    ]]]),
                ]], 200);
            }
            if (str_contains($path, 'getClientTraffics')) {
                return Http::response(['error' => 'upstream failure'], 500);
            }

            return Http::response(['success' => true], 200);
        });

        try {
            (new XuiDriver($this->panel('xui', ['inbound_id' => '1'])))->get('local-user');
            $this->fail('A traffic endpoint failure must invalidate the usage snapshot.');
        } catch (PanelDriverException $exception) {
            $this->assertFalse($exception->ambiguous, 'GET failure is retryable and does not represent a mutation.');
            $this->assertSame(500, $exception->getCode());
        }
    }

    public function test_remnawave_supports_account_lifecycle(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/users/by-username/local-user') {
                return Http::response(['response' => [
                    'uuid' => 'user-uuid', 'username' => 'local-user', 'status' => 'ACTIVE',
                    'trafficLimitBytes' => 10737418240, 'expireAt' => gmdate('c', time() + 86400),
                    'subscriptionUrl' => 'https://sub.example/user', 'description' => 'test',
                ]], 200);
            }

            return Http::response(['response' => ['uuid' => 'user-uuid']], 200);
        });

        $driver = new RemnawaveDriver($this->panel('remnawave'));
        $this->assertTrue($driver->testConnection()['ok']);
        $this->assertSame('local-user', $driver->create('local-user', 30, 10, 2, 'test'));
        $this->assertSame('active', $driver->get('local-user')['status']);
        $driver->renew('local-user', 30, 20, 2, 'renewed');
        $driver->setEnabled('local-user', false);
        $driver->setLimit('local-user', 200);
        $driver->resetTraffic('local-user');
        $this->assertTrue($driver->revokeSub('local-user'));
        $driver->delete('local-user');

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/users'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/api/users/user-uuid'));
    }

    public function test_hiddify_supports_account_lifecycle_and_unstarted_package_days(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_contains($path, '/api/v2/admin/user/') && $request->method() === 'GET') {
                return Http::response([
                    'uuid' => 'user-uuid', 'name' => 'local-user', 'enable' => true,
                    'usage_limit_GB' => 10, 'current_usage_GB' => 1, 'package_days' => 30,
                    'start_date' => '', 'comment' => 'test',
                ], 200);
            }

            return Http::response(['uuid' => 'user-uuid'], 200);
        });

        $driver = new HiddifyDriver($this->panel('hiddify', ['sub_base' => 'https://sub.example']));
        $this->assertTrue($driver->testConnection()['ok']);
        $this->assertSame('user-uuid', $driver->create('local-user', 30, 10, 2, 'test'));
        $account = $driver->get('user-uuid');
        $this->assertSame(30, $account['unstarted_days']);
        $this->assertSame('https://sub.example/user-uuid/', $account['sub']);
        $driver->renew('user-uuid', 30, 20, 2, 'renewed');
        $driver->setEnabled('user-uuid', false);
        $driver->setLimit('user-uuid', 200);
        $driver->resetTraffic('user-uuid');
        $this->assertFalse($driver->revokeSub('user-uuid'));
        $driver->delete('user-uuid');

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/v2/admin/user/'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('Hiddify-API-Key', 'panel-secret'));
    }

    public function test_pasarguard_supports_account_lifecycle_and_route_fallback(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/groups/simple') {
                return Http::response(['groups' => [['id' => 3, 'name' => 'default', 'is_disabled' => false]]], 200);
            }
            if ($path === '/api/user/by-id/42') {
                return Http::response([
                    'id' => 42, 'username' => 'local-user', 'status' => 'active', 'used_traffic' => 10,
                    'data_limit' => 100, 'expire' => time() + 86400, 'subscription_url' => '/sub/abc',
                    'note' => 'test', 'created_at' => time(),
                ], 200);
            }

            return Http::response(['id' => 42, 'username' => 'local-user'], 200);
        });

        $driver = new PasarGuardDriver($this->panel('pasarguard', ['group_ids' => '3']));
        $this->assertTrue($driver->testConnection()['ok']);
        $this->assertStringContainsString('محدودیت تعداد دستگاه/HWID', $driver->testConnection()['msg']);
        $this->assertSame('42-local-user', $driver->create('local-user', 30, 10, 2, 'test'));
        $account = $driver->get('42-local-user');
        $this->assertSame('active', $account['status']);
        $this->assertSame('https://pasarguard.example/sub/abc', $account['sub']);
        $driver->renew('42-local-user', 30, 20, 2, 'renewed');
        $driver->setEnabled('42-local-user', false);
        $driver->setLimit('42-local-user', 200);
        $driver->resetTraffic('42-local-user');
        $this->assertTrue($driver->revokeSub('42-local-user'));
        $driver->delete('42-local-user');

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('X-Api-Key', 'panel-secret'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user') && ($request->data()['group_ids'] ?? null) === [3] && ! array_key_exists('devices', $request->data()));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'GET' && str_ends_with($request->url(), '/api/user/by-id/42'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/api/user/by-id/42') && ($request->data()['status'] ?? null) === 'disabled');
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/api/user/by-id/42') && ($request->data()['data_limit'] ?? null) === 200);
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user/by-id/42/reset'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user/by-id/42/revoke_sub'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/api/user/by-id/42'));
    }

    public function test_panel_mutation_transport_errors_are_marked_ambiguous_but_4xx_are_definite(): void
    {
        $ambiguous = PanelDriverException::fromResponse('panel', 'POST', 500, 'server error');
        $timeout = PanelDriverException::fromResponse('panel', 'POST', 408, 'request timeout');
        $redirect = PanelDriverException::fromResponse('panel', 'POST', 302, 'found');
        $definite = PanelDriverException::fromResponse('panel', 'POST', 422, 'invalid data');
        $readOnly = PanelDriverException::fromResponse('panel', 'GET', 500, 'server error');
        $readOnlyRedirect = PanelDriverException::fromResponse('panel', 'GET', 302, 'found');

        $this->assertTrue($ambiguous->ambiguous);
        $this->assertTrue($timeout->ambiguous);
        $this->assertTrue($redirect->ambiguous, 'A redirect may be returned after the panel has applied the mutation.');
        $this->assertFalse($definite->ambiguous);
        $this->assertFalse($readOnly->ambiguous);
        $this->assertFalse($readOnlyRedirect->ambiguous);
    }

    public function test_pasarguard_falls_back_only_for_missing_routes_and_returns_null_for_a_missing_user(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/user/by-id/42' || $path === '/api/user/by-username/local-user') {
                return Http::response(['detail' => 'Not Found'], 404);
            }
            if ($path === '/api/user/local-user') {
                return Http::response(['username' => 'local-user', 'status' => 'active', 'expire' => time() + 3600], 200);
            }
            if ($path === '/api/user/by-id/43') {
                return Http::response(['detail' => 'User not found'], 404);
            }
            if ($path === '/api/user/missing-user') {
                return Http::response(['detail' => 'User not found'], 404);
            }

            return Http::response([], 200);
        });

        $driver = new PasarGuardDriver($this->panel('pasarguard'));
        $this->assertSame('local-user', $driver->get('42-local-user')['username']);
        $missingDriver = new PasarGuardDriver($this->panel('pasarguard'));
        $this->assertNull($missingDriver->get('43-missing-user'));

        Http::assertSent(fn (HttpRequest $request): bool => parse_url($request->url(), PHP_URL_PATH) === '/api/user/local-user');
        Http::assertSent(fn (HttpRequest $request): bool => parse_url($request->url(), PHP_URL_PATH) === '/api/user/by-id/43');
        $missingUserFallbacks = Http::recorded()->filter(fn ($record): bool => str_contains($record[0]->url(), '/api/user/by-username/missing-user') || str_contains($record[0]->url(), '/api/user/missing-user'));
        $this->assertCount(0, $missingUserFallbacks, 'A real missing-user response must not be mistaken for a missing route.');
    }

    public function test_pasarguard_ambiguous_renew_reset_is_propagated_for_manual_review(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/admin/token') {
                return Http::response(['access_token' => 'token'], 200);
            }
            if ($path === '/api/user/by-id/42' && $request->method() === 'GET') {
                return Http::response(['id' => 42, 'username' => 'local-user', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 100, 'expire' => time() + 86400], 200);
            }
            if ($path === '/api/user/by-id/42/reset' && $request->method() === 'POST') {
                return Http::response(['detail' => 'upstream timeout'], 500);
            }

            return Http::response([], 200);
        });

        try {
            (new PasarGuardDriver($this->panel('pasarguard')))->renew('42-local-user', 30, 20, 2, 'renewed');
            $this->fail('An ambiguous PasarGuard reset must be propagated for manual review.');
        } catch (PanelDriverException $exception) {
            $this->assertTrue($exception->ambiguous);
            $this->assertStringContainsString('بررسی دستی', $exception->getMessage());
        }

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT' && str_contains($request->url(), '/api/user/by-id/42'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user/by-id/42/reset'));
    }

    public function test_pasarguard_definite_renew_reset_rejection_remains_best_effort_like_v8(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/admin/token') {
                return Http::response(['access_token' => 'token'], 200);
            }
            if ($path === '/api/user/by-id/42' && $request->method() === 'GET') {
                return Http::response(['id' => 42, 'username' => 'local-user', 'status' => 'active', 'expire' => time() + 86400], 200);
            }
            if ($path === '/api/user/by-id/42/reset' && $request->method() === 'POST') {
                return Http::response(['detail' => 'reset rejected'], 422);
            }

            return Http::response([], 200);
        });

        (new PasarGuardDriver($this->panel('pasarguard')))->renew('42-local-user', 30, 20, 2, 'renewed');

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/api/user/by-id/42'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user/by-id/42/reset'));
    }

    public function test_ambiguous_renew_reset_post_is_propagated_after_confirmed_account_update(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/admin/token') {
                return Http::response(['access_token' => 'token'], 200);
            }
            if ($path === '/api/user/local-user' && $request->method() === 'GET') {
                return Http::response(['username' => 'local-user', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 100, 'expire' => time() + 86400], 200);
            }
            if ($path === '/api/user/local-user/reset' && $request->method() === 'POST') {
                return Http::response(['error' => 'upstream timeout'], 500);
            }

            return Http::response([], 200);
        });

        try {
            (new MarzbanDriver($this->panel('marzban')))->renew('local-user', 30, 20, 2, 'renewed');
            $this->fail('An ambiguous reset POST must be propagated for manual review.');
        } catch (PanelDriverException $exception) {
            $this->assertTrue($exception->ambiguous);
        }
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/api/user/local-user'));
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user/local-user/reset'));
    }

    public function test_panel_node_service_only_exposes_account_drivers_that_implement_lifecycle(): void
    {
        $panel = Panel::query()->create([
            'name' => 'Marzban', 'type' => 'marzban', 'base_url' => 'https://marzban.example',
            'username' => 'admin', 'secret' => Crypt::encryptString('panel-secret'), 'extra' => [],
            'is_active' => true,
        ]);

        $driver = app(PanelNodeService::class)->accountDriver((int) $panel->id);

        $this->assertInstanceOf(PanelLifecycleDriverInterface::class, $driver);
    }

    private function panel(string $type, array $extra = []): array
    {
        return [
            'id' => 1,
            'name' => ucfirst($type),
            'type' => $type,
            'base_url' => 'https://'.($type === 'xui' ? 'xui' : $type).'.example',
            'username' => in_array($type, ['marzban', 'xui'], true) ? 'admin' : '',
            'secret' => 'panel-secret',
            'extra' => $extra,
            'is_active' => true,
        ];
    }
}
