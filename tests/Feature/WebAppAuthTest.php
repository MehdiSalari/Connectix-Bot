<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Exceptions\ConnectixApiException;
use App\Models\Admin;
use App\Models\Client;
use App\Models\User;
use App\Services\Connectix\ConnectixService;
use App\Services\Telegram\WebAppAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebAppAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-bot-token']);
        Http::preventStrayRequests();
    }

    private function user(string $chatId = '777'): User
    {
        return User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => 'tg_'.$chatId,
            'name' => 'WebApp User',
            'created_at' => now(),
        ]);
    }

    private function client(User $user, string $id = 'client-1'): Client
    {
        return Client::query()->create([
            'id' => $id,
            'chat_id' => null,
            'user_id' => $user->id,
            'username' => 'webapp-client',
            'password' => 'client-secret',
            'count_of_devices' => 2,
        ]);
    }

    private function initData(string $chatId = '777', ?int $authDate = null): string
    {
        $fields = [
            'auth_date' => (string) ($authDate ?? time()),
            'query_id' => 'AAE-test-query',
            'user' => json_encode(['id' => (int) $chatId, 'first_name' => 'WebApp'], JSON_THROW_ON_ERROR),
        ];
        ksort($fields, SORT_STRING);
        $check = [];
        foreach ($fields as $key => $value) {
            $check[] = $key.'='.$value;
        }
        $secret = hash_hmac('sha256', 'test-bot-token', 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($fields);
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'email' => 'webapp-admin@example.test',
            'password' => 'secret-pass',
            'token' => 'seller-token',
            'chat_id' => '10',
            'role' => AdminRole::Admin,
        ]);
    }

    public function test_init_data_hmac_is_verified_and_stale_or_future_auth_dates_are_rejected(): void
    {
        $auth = app(WebAppAuthService::class);

        $this->assertSame('777', (string) $auth->verifyInitData($this->initData())['id']);
        $this->assertNull($auth->verifyInitData($this->initData('777', time() - 86401)));
        $this->assertNull($auth->verifyInitData($this->initData('777', time() + 120)));
        $this->assertNull($auth->verifyInitData($this->initData().'&user=%7B%22id%22%3A999%7D'));
    }

    public function test_client_details_requires_signed_identity_and_rejects_another_users_client(): void
    {
        $this->user('777');
        $other = $this->user('888');
        $this->client($other);

        $this->postJson('/api/client_details.php', ['client_id' => 'client-1'])
            ->assertUnauthorized();

        $this->postJson('/api/client_details.php', [
            'initData' => $this->initData('777'),
            'client_id' => 'client-1',
        ])->assertForbidden();
    }

    public function test_signed_owner_can_read_live_client_details_and_refresh_local_status(): void
    {
        $user = $this->user();
        $client = $this->client($user);
        $this->mock(ConnectixService::class, function ($mock): void {
            $mock->shouldReceive('getClientData')->once()->with('client-1')->andReturn([
                'id' => 'client-1',
                'username' => 'remote-name',
                'expire_date' => '2027-01-01 00:00:00',
                'plans' => [['is_active' => 1, 'is_in_queue' => 0]],
            ]);
        });

        $this->postJson('/api/client_details.php', [
            'initData' => $this->initData(),
            'client_id' => 'client-1',
        ])->assertOk()->assertJsonPath('client.username', 'remote-name');

        $this->assertSame('2027-01-01 00:00:00', $client->fresh()->expire_date);
        $this->assertSame('active', $client->fresh()->plan_status);
    }

    public function test_live_lookup_failure_returns_only_the_owned_local_snapshot(): void
    {
        $this->client($this->user());
        $this->mock(ConnectixService::class, function ($mock): void {
            $mock->shouldReceive('getClientData')->once()->andThrow(ConnectixApiException::transport('clients/show', 'offline'));
        });

        $this->postJson('/api/client_details.php', [
            'initData' => $this->initData(),
            'client_id' => 'client-1',
        ])->assertOk()
            ->assertJsonPath('client.offline', true)
            ->assertJsonPath('client.password', 'client-secret')
            ->assertJsonPath('reason', 'lookup_failed');
    }

    public function test_admin_session_can_read_only_from_same_origin_with_users_permission(): void
    {
        $this->client($this->user());
        $this->mock(ConnectixService::class, function ($mock): void {
            $mock->shouldReceive('getClientData')->once()->with('client-1')->andReturn(['id' => 'client-1', 'username' => 'admin-view']);
        });

        $this->actingAs($this->admin(), 'admin')
            ->withHeader('Origin', 'http://localhost')
            ->postJson('/api/client_details.php', ['client_id' => 'client-1'])
            ->assertOk()
            ->assertJsonPath('client.username', 'admin-view');
    }

    public function test_admin_session_is_rejected_for_a_cross_origin_request(): void
    {
        $this->client($this->user());

        $this->actingAs($this->admin(), 'admin')
            ->withHeader('Origin', 'https://attacker.example')
            ->postJson('/api/client_details.php', ['client_id' => 'client-1'])
            ->assertUnauthorized();
    }

    public function test_signed_owner_can_delete_their_client_but_remote_failure_preserves_local_row(): void
    {
        $client = $this->client($this->user());
        $this->mock(ConnectixService::class, function ($mock): void {
            $mock->shouldReceive('deleteClient')->once()->with('client-1')->andReturn(['ok' => true]);
            $mock->shouldReceive('deleteClient')->once()->with('client-2')
                ->andThrow(ConnectixApiException::transport('clients/delete', 'offline'));
        });

        $this->postJson('/api/delete_plan.php', [
            'initData' => $this->initData(),
            'client_id' => 'client-1',
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseMissing('clients', ['id' => $client->getKey()]);

        $second = $this->client($this->user('778'), 'client-2');
        $this->postJson('/api/delete_plan.php', [
            'initData' => $this->initData('778'),
            'client_id' => 'client-2',
        ])->assertStatus(502)->assertJsonPath('success', false);
        $this->assertDatabaseHas('clients', ['id' => $second->getKey()]);
    }

    public function test_admin_delete_requires_same_origin_and_an_owned_target_chat_id(): void
    {
        $client = $this->client($this->user('777'));
        $this->mock(ConnectixService::class, function ($mock): void {
            $mock->shouldReceive('deleteClient')->once()->with('client-1')->andReturn(['ok' => true]);
        });

        $this->actingAs($this->admin(), 'admin')
            ->withHeader('Origin', 'http://localhost')
            ->postJson('/api/delete_plan.php', ['client_id' => 'client-1', 'chat_id' => '777'])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseMissing('clients', ['id' => $client->getKey()]);
    }
}
