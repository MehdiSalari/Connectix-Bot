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
    }

    public function test_panel_mutation_transport_errors_are_marked_ambiguous_but_4xx_are_definite(): void
    {
        $ambiguous = PanelDriverException::fromResponse('panel', 'POST', 500, 'server error');
        $timeout = PanelDriverException::fromResponse('panel', 'POST', 408, 'request timeout');
        $definite = PanelDriverException::fromResponse('panel', 'POST', 422, 'invalid data');
        $readOnly = PanelDriverException::fromResponse('panel', 'GET', 500, 'server error');

        $this->assertTrue($ambiguous->ambiguous);
        $this->assertTrue($timeout->ambiguous);
        $this->assertFalse($definite->ambiguous);
        $this->assertFalse($readOnly->ambiguous);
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
