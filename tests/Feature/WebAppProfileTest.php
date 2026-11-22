<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\WalletOperation;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\Client;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebAppProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-bot-token']);
        Http::preventStrayRequests();
    }

    private function user(string $chatId): User
    {
        return User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => 'tg_'.$chatId,
            'name' => 'Profile '.$chatId,
            'created_at' => now(),
        ]);
    }

    private function initData(string $chatId): string
    {
        $fields = [
            'auth_date' => (string) time(),
            'query_id' => 'AAE-profile-query',
            'user' => json_encode(['id' => (int) $chatId, 'first_name' => 'Profile'], JSON_THROW_ON_ERROR),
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

    public function test_profile_page_is_a_public_shell_and_private_data_requires_signed_telegram_identity(): void
    {
        $user = $this->user('777');

        $this->get('/app.php')->assertOk()->assertSee('WebApp');
        $this->get('/users/profile.php')->assertOk()->assertSee('پروفایل من');
        $this->postJson('/api/profile.php')->assertUnauthorized();
        $this->postJson('/api/profile.php', ['initData' => $this->initData('888')])->assertNotFound();

        $this->postJson('/api/profile.php', ['initData' => $this->initData('777')])
            ->assertOk()
            ->assertJsonPath('user.chat_id', '777')
            ->assertJsonPath('user.name', $user->name)
            ->assertJsonPath('wallet.exists', false)
            ->assertJsonPath('clients', []);
    }

    public function test_profile_returns_only_the_signed_users_client_ids_and_never_embeds_credentials(): void
    {
        $owner = $this->user('777');
        $other = $this->user('888');
        Client::query()->create([
            'id' => 'owned-client', 'chat_id' => null, 'user_id' => $owner->id,
            'username' => 'owned-user', 'password' => 'private-password', 'count_of_devices' => 2,
        ]);
        Client::query()->create([
            'id' => 'other-client', 'chat_id' => null, 'user_id' => $other->id,
            'username' => 'other-user', 'password' => 'other-password', 'count_of_devices' => 1,
        ]);

        $response = $this->postJson('/api/profile.php', ['initData' => $this->initData('777')])
            ->assertOk()
            ->assertJsonCount(1, 'clients')
            ->assertJsonPath('clients.0.id', 'owned-client');

        $this->assertStringNotContainsString('private-password', $response->getContent());
        $this->assertStringNotContainsString('other-client', $response->getContent());
    }

    public function test_wallet_can_be_created_once_for_the_signed_user(): void
    {
        $this->user('777');

        $this->postJson('/api/profile_wallet.php', ['initData' => $this->initData('777')])
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('balance', 0);
        $this->postJson('/api/profile_wallet.php', ['initData' => $this->initData('777')])
            ->assertOk()->assertJsonPath('balance', 0);

        $this->assertDatabaseCount('wallets', 1);
    }

    public function test_wallet_history_is_paginated_and_scoped_to_signed_user(): void
    {
        $this->user('777');
        $other = $this->user('888');
        $wallet = app(WalletService::class)->create('777', 500);
        $otherWallet = app(WalletService::class)->create('888', 900);
        for ($i = 1; $i <= 16; $i++) {
            WalletTransaction::query()->create([
                'wallet_id' => $wallet->id, 'amount' => 10, 'operation' => WalletOperation::Increase,
                'chat_id' => '777', 'status' => WalletTransactionStatus::Success,
                'type' => WalletTransactionType::Buy, 'created_at' => now()->addSeconds($i),
            ]);
        }
        WalletTransaction::query()->create([
            'wallet_id' => $otherWallet->id, 'amount' => 99, 'operation' => WalletOperation::Increase,
            'chat_id' => '888', 'status' => WalletTransactionStatus::Success,
            'type' => WalletTransactionType::Buy, 'created_at' => now(),
        ]);

        $this->postJson('/api/profile.php', [
            'initData' => $this->initData('777'), 'action' => 'wallet_history', 'page' => 1,
        ])->assertOk()->assertJsonPath('total', 16)->assertJsonCount(15, 'transactions');
        $this->postJson('/api/profile.php', [
            'initData' => $this->initData('777'), 'action' => 'wallet_history', 'page' => 2,
        ])->assertOk()->assertJsonPath('total', 16)->assertJsonCount(1, 'transactions');
    }
}
