<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\WalletOperation;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\Admin;
use App\Models\AdminLocalServiceOperation;
use App\Models\Client;
use App\Models\LocalPlan;
use App\Models\Panel;
use App\Models\PlanPanel;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Features\PostConfigService;
use App\Services\Local\LocalUserService;
use App\Services\Telegram\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin Local Services page: users CRUD, services CRUD, attach, renew,
 * enable/disable, reset traffic, delete (soft is_deleted).
 * Mutations admin only; index admin,editor.
 */
class AdminLocalServicesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.connectix.token' => 'panel-token',
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'connectix_bot.app_name' => 'Acme VPN',
            'connectix_bot.broadcast.delay_us' => 0,
        ]);

        Http::preventStrayRequests();
    }

    private function fakeSuccessfulPanelApi(): void
    {
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/admin/token') {
                return Http::response(['access_token' => 'marzban-token'], 200);
            }
            if ($path === '/api/user' && $request->method() === 'POST') {
                return Http::response(['username' => $request['username']], 200);
            }
            if (preg_match('#^/api/user/([^/]+)$#', (string) $path, $matches) && $request->method() === 'GET') {
                return Http::response([
                    'username' => $matches[1], 'status' => 'active', 'used_traffic' => 0,
                    'data_limit' => 10737418240, 'expire' => time() + 86400,
                    'subscription_url' => '/sub/test', 'note' => '(2x) 10GB-30D Test',
                    'created_at' => gmdate('c'),
                ], 200);
            }

            return Http::response(['ok' => true], 200);
        });
    }

    private function actingAsAdmin()
    {
        return $this->postingAs(AdminRole::Admin);
    }

    private function actingAsEditor()
    {
        return $this->postingAs(AdminRole::Editor);
    }

    private function postingAs(AdminRole $role)
    {
        return $this->actingAs($this->makeAdmin($role), 'admin');
    }

    private function makeAdmin(AdminRole $role): Admin
    {
        return Admin::query()->create([
            'email' => $role->value.'-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => $role,
        ]);
    }

    /** @test */
    public function test_index_renders(): void
    {
        $this->actingAsAdmin();
        $response = $this->get(route('admin.localservices.index'));
        $response->assertOk();
        $response->assertViewHas('rows');
        $response->assertViewHas('plans');
        $response->assertViewHas('panels');
    }

    /** @test */
    public function test_editor_can_see_index_but_not_mutate(): void
    {
        $this->actingAsEditor();
        $this->get(route('admin.localservices.index'))->assertOk();

        $this->post(route('admin.localservices.users.store'), [
            'chat_id' => '123', 'name' => 'Test',
        ])->assertForbidden();
        $this->post(route('admin.localservices.users.block'), [
            'user_id' => 1, 'blocked' => true,
        ])->assertForbidden();
        $this->post(route('admin.localservices.services.store'), [
            'chat_id' => '123', 'plan_id' => 1,
        ])->assertForbidden();
        $this->post(route('admin.localservices.services.attach'), [
            'panel_id' => 1, 'remote_key' => 'rk', 'chat_id' => '123',
        ])->assertForbidden();
        $this->post(route('admin.localservices.services.renew'), [
            'client_id' => 'P1_x', 'plan_id' => 1,
        ])->assertForbidden();
        $this->post(route('admin.localservices.services.enabled'), [
            'client_id' => 'P1_x', 'enabled' => false,
        ])->assertForbidden();
        $this->post(route('admin.localservices.services.reset-traffic'), [
            'client_id' => 'P1_x',
        ])->assertForbidden();
        $this->post(route('admin.localservices.services.destroy'), [
            'client_id' => 'P1_x',
        ])->assertForbidden();
    }

    /** @test */
    public function test_create_user_creates_user_and_wallet(): void
    {
        $this->actingAsAdmin();
        $this->post(route('admin.localservices.users.store'), [
            'chat_id' => '555000111',
            'name' => 'Test User',
            'username' => 'testuser',
        ])->assertRedirect()
            ->assertSessionHas('success');

        $user = User::query()->where('chat_id', '555000111')->first();
        $this->assertNotNull($user);
        $this->assertEquals('Test User', $user->name);
        $this->assertEquals('testuser', $user->telegram_id);

        $wallet = Wallet::query()->where('chat_id', '555000111')->first();
        $this->assertNotNull($wallet);
        $this->assertEquals('0', $wallet->balance);
    }

    /** @test */
    public function test_set_blocked_toggles_user(): void
    {
        $this->actingAsAdmin();
        $user = User::query()->create([
            'chat_id' => '555000222',
            'name' => 'Block Test',
            'telegram_id' => 555000222,
        ]);

        $this->post(route('admin.localservices.users.block'), [
            'user_id' => $user->id,
            'blocked' => true,
        ])->assertRedirect();

        $user->refresh();
        $this->assertTrue((bool) $user->is_blocked);

        $this->post(route('admin.localservices.users.block'), [
            'user_id' => $user->id,
            'blocked' => false,
        ])->assertRedirect();

        $user->refresh();
        $this->assertFalse((bool) $user->is_blocked);
    }

    /** @test */
    public function test_search_users_returns_matches(): void
    {
        $this->actingAsAdmin();
        User::query()->create(['chat_id' => '111', 'name' => 'Ali', 'telegram_id' => 111]);
        User::query()->create(['chat_id' => '222', 'name' => 'Reza', 'telegram_id' => 222]);

        $svc = app(LocalUserService::class);
        $results = $svc->searchUsers('Ali');
        $this->assertCount(1, $results);
        $this->assertEquals('Ali', $results[0]['name']);

        $results = $svc->searchUsers('222');
        $this->assertCount(1, $results);
        $this->assertEquals('Reza', $results[0]['name']);
    }

    /** @test */
    public function test_create_service_creates_client_row_with_plan_devices(): void
    {
        $this->actingAsAdmin();
        $this->fakeSuccessfulPanelApi();
        $panel = Panel::query()->create([
            'name' => 'Test Panel',
            'type' => 'marzban',
            'base_url' => 'https://p.example.com',
            'username' => 'admin',
            'secret' => Crypt::encryptString('s'),
            'is_active' => true,
        ]);
        $plan = LocalPlan::query()->create([
            'name' => 'Gold',
            'price' => 100000,
            'days' => 30,
            'traffic_gb' => 50,
            'devices' => 3,
            'panel_id' => $panel->id,
            'group_name' => 'default',
            'is_active' => true,
        ]);
        PlanPanel::query()->create(['plan_id' => $plan->id, 'panel_id' => $panel->id, 'label' => 'Primary', 'sort_order' => 0]);
        User::query()->create([
            'chat_id' => '555000333',
            'name' => 'Service User',
            'telegram_id' => 555000333,
        ]);

        $this->post(route('admin.localservices.services.store'), [
            'chat_id' => '555000333',
            'plan_id' => $plan->id,
            'charge_wallet' => false,
            'note' => 'Test note',
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect()
            ->assertSessionHas('success');

        $client = Client::query()->where('chat_id', '555000333')->first();
        $this->assertNotNull($client);
        $this->assertStringStartsWith('P'.$panel->id.'_u', $client->id);
        $this->assertEquals(2, $client->count_of_devices, 'The remote panel snapshot is authoritative after provisioning.');
        $this->assertEquals('', $client->password);
        $this->assertSame('active', $client->plan_status);
        $this->assertNotNull($client->expire_date);
        $this->assertEquals(555000333, $client->chat_id);
        $this->assertNotNull($client->created_at);
    }

    public function test_bundle_plans_are_not_offered_in_admin_local_service_create_or_renew_forms(): void
    {
        $this->actingAsAdmin();
        $primary = Panel::query()->create(['name' => 'Primary', 'type' => 'marzban', 'base_url' => 'https://primary.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $secondary = Panel::query()->create(['name' => 'Secondary', 'type' => 'xui', 'base_url' => 'https://secondary.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $normal = LocalPlan::query()->create(['name' => 'Single Panel Plan', 'price' => 1000, 'days' => 30, 'traffic_gb' => 10, 'devices' => 1, 'panel_id' => $primary->id, 'group_name' => 'default', 'is_active' => true]);
        $bundle = LocalPlan::query()->create(['name' => 'Multi Panel Bundle', 'price' => 2000, 'days' => 30, 'traffic_gb' => 20, 'devices' => 2, 'panel_id' => $primary->id, 'group_name' => 'default', 'is_active' => true]);
        PlanPanel::query()->create(['plan_id' => $normal->id, 'panel_id' => $primary->id, 'label' => 'Primary', 'sort_order' => 0]);
        PlanPanel::query()->create(['plan_id' => $bundle->id, 'panel_id' => $primary->id, 'label' => 'Primary', 'sort_order' => 0]);
        PlanPanel::query()->create(['plan_id' => $bundle->id, 'panel_id' => $secondary->id, 'label' => 'Secondary', 'sort_order' => 1]);

        $this->get(route('admin.localservices.index'))
            ->assertOk()
            ->assertSee('Single Panel Plan')
            ->assertDontSee('Multi Panel Bundle');
    }

    /** @test */
    public function test_create_service_charges_wallet_and_writes_ledger(): void
    {
        $this->actingAsAdmin();
        $this->fakeSuccessfulPanelApi();
        $panel = Panel::query()->create([
            'name' => 'Wallet Panel',
            'type' => 'marzban',
            'base_url' => 'https://wp.example.com',
            'username' => 'admin',
            'secret' => Crypt::encryptString('s'),
            'is_active' => true,
        ]);
        $plan = LocalPlan::query()->create([
            'name' => 'Paid Plan',
            'price' => 50000,
            'days' => 30,
            'traffic_gb' => 20,
            'devices' => 2,
            'panel_id' => $panel->id,
            'group_name' => 'default',
            'is_active' => true,
        ]);
        $user = User::query()->create([
            'chat_id' => '555000444',
            'name' => 'Wallet User',
            'telegram_id' => 555000444,
        ]);
        // Give user a wallet with balance
        $wallet = Wallet::query()->create([
            'chat_id' => '555000444',
            'balance' => '100000',
        ]);

        $this->post(route('admin.localservices.services.store'), [
            'chat_id' => '555000444',
            'plan_id' => $plan->id,
            'charge_wallet' => true,
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect()
            ->assertSessionHas('success');

        // Wallet debited
        $wallet->refresh();
        $this->assertEquals(50000, (int) $wallet->balance);

        // One wallet_transactions row written by decreaseIfAffordable
        $txCount = WalletTransaction::query()->where('wallet_id', $wallet->id)->count();
        $this->assertEquals(1, $txCount);
        $tx = WalletTransaction::query()->where('wallet_id', $wallet->id)->first();
        $this->assertEquals(50000, (int) $tx->amount);
        $this->assertEquals(WalletOperation::Decrease, $tx->operation);
        $this->assertEquals(WalletTransactionType::Buy, $tx->type);
        $this->assertEquals(WalletTransactionStatus::Success, $tx->status);
    }

    /** @test */
    public function test_attach_creates_client_from_remote_key(): void
    {
        $this->actingAsAdmin();
        $this->fakeSuccessfulPanelApi();
        $panel = Panel::query()->create([
            'name' => 'Attach Panel',
            'type' => 'marzban',
            'base_url' => 'https://ap.example.com',
            'username' => 'admin',
            'secret' => Crypt::encryptString('s'),
            'is_active' => true,
        ]);
        $user = User::query()->create([
            'chat_id' => '555000555',
            'name' => 'Attach User',
            'telegram_id' => 555000555,
        ]);

        $this->post(route('admin.localservices.services.attach'), [
            'panel_id' => $panel->id,
            'remote_key' => 'remote_user_123',
            'chat_id' => '555000555',
        ])->assertRedirect()
            ->assertSessionHas('success');

        $client = Client::query()->where('chat_id', '555000555')->first();
        $this->assertNotNull($client);
        $this->assertEquals('P'.$panel->id.'_remote_user_123', $client->id);
        $this->assertSame('active', $client->plan_status);
    }

    /** @test */
    public function test_renew_updates_existing_client_row_after_remote_success(): void
    {
        $this->actingAsAdmin();
        $this->fakeSuccessfulPanelApi();
        $panel = Panel::query()->create([
            'name' => 'Renew Panel',
            'type' => 'marzban',
            'base_url' => 'https://rp.example.com',
            'username' => 'admin',
            'secret' => Crypt::encryptString('s'),
            'is_active' => true,
        ]);
        $plan = LocalPlan::query()->create([
            'name' => 'Renew Plan',
            'price' => 30000,
            'days' => 30,
            'traffic_gb' => 10,
            'devices' => 1,
            'panel_id' => $panel->id,
            'group_name' => 'default',
            'is_active' => true,
        ]);
        $user = User::query()->create([
            'chat_id' => '555000666',
            'name' => 'Renew User',
            'telegram_id' => 555000666,
        ]);
        $client = Client::query()->create([
            'id' => 'P'.$panel->id.'_L_OLD',
            'count_of_devices' => 1,
            'username' => 'L_OLD',
            'password' => '',
            'chat_id' => '555000666',
            'user_id' => $user->id,
            'created_at' => now(),
        ]);

        $this->post(route('admin.localservices.services.renew'), [
            'client_id' => $client->id,
            'plan_id' => $plan->id,
            'charge_wallet' => false,
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect()
            ->assertSessionHas('success');

        // The remote account is renewed and the local snapshot is refreshed.
        $client->refresh();
        $this->assertEquals(2, $client->count_of_devices);
        $this->assertEquals(1, Client::query()->where('chat_id', '555000666')->count());
    }

    /** @test */
    public function test_set_enabled_updates_remote_account_and_local_status(): void
    {
        $this->actingAsAdmin();
        $this->fakeSuccessfulPanelApi();
        $panel = Panel::query()->create([
            'name' => 'Enable Panel',
            'type' => 'marzban',
            'base_url' => 'https://ep.example.com',
            'username' => 'admin',
            'secret' => Crypt::encryptString('s'),
            'is_active' => true,
        ]);
        $plan = LocalPlan::query()->create([
            'name' => 'Plan',
            'price' => 1000,
            'days' => 30,
            'traffic_gb' => 10,
            'devices' => 1,
            'panel_id' => $panel->id,
            'group_name' => 'default',
            'is_active' => true,
        ]);
        $user = User::query()->create(['chat_id' => '777', 'name' => 'U', 'telegram_id' => 777]);
        $client = Client::query()->create([
            'id' => 'P'.$panel->id.'_L1',
            'count_of_devices' => 1,
            'username' => 'L1',
            'password' => '',
            'chat_id' => '777',
            'user_id' => $user->id,
            'created_at' => now(),
            'is_deleted' => false,
        ]);

        // Disable -> local plan_status = inactive (panel side is wave 4)
        $this->post(route('admin.localservices.services.enabled'), [
            'client_id' => $client->id,
            'enabled' => false,
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect();

        $this->assertEquals('inactive', Client::query()->find($client->id)->plan_status);

        // Enable -> plan_status = active
        $this->post(route('admin.localservices.services.enabled'), [
            'client_id' => $client->id,
            'enabled' => true,
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect();

        $this->assertEquals('active', Client::query()->find($client->id)->plan_status);
    }

    /** @test */
    public function test_reset_traffic_calls_remote_panel(): void
    {
        $this->actingAsAdmin();
        $this->fakeSuccessfulPanelApi();
        $panel = Panel::query()->create([
            'name' => 'Reset Panel',
            'type' => 'marzban',
            'base_url' => 'https://reset.example.com',
            'username' => 'admin',
            'secret' => Crypt::encryptString('s'),
            'is_active' => true,
        ]);
        $plan = LocalPlan::query()->create([
            'name' => 'Plan',
            'price' => 1000,
            'days' => 30,
            'traffic_gb' => 10,
            'devices' => 1,
            'panel_id' => $panel->id,
            'group_name' => 'default',
            'is_active' => true,
        ]);
        $user = User::query()->create(['chat_id' => '888', 'name' => 'U', 'telegram_id' => 888]);
        $client = Client::query()->create([
            'id' => 'P'.$panel->id.'_L_RESET',
            'count_of_devices' => 1,
            'username' => 'L_RESET',
            'password' => '',
            'chat_id' => '888',
            'user_id' => $user->id,
            'created_at' => now(),
            'is_deleted' => false,
        ]);

        // Usage reset is sent to the panel.
        $this->post(route('admin.localservices.services.reset-traffic'), [
            'client_id' => $client->id,
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect()
            ->assertSessionHas('success');

        // Unknown client is refused
        $this->post(route('admin.localservices.services.reset-traffic'), [
            'client_id' => 'P'.$panel->id.'_NOPE',
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect()
            ->assertSessionHas('error');
    }

    /** @test */
    public function test_destroy_soft_flags_is_deleted(): void
    {
        $this->actingAsAdmin();
        $this->fakeSuccessfulPanelApi();
        $panel = Panel::query()->create([
            'name' => 'Del Panel',
            'type' => 'marzban',
            'base_url' => 'https://del.example.com',
            'username' => 'admin',
            'secret' => Crypt::encryptString('s'),
            'is_active' => true,
        ]);
        $plan = LocalPlan::query()->create([
            'name' => 'Plan',
            'price' => 1000,
            'days' => 30,
            'traffic_gb' => 10,
            'devices' => 1,
            'panel_id' => $panel->id,
            'group_name' => 'default',
            'is_active' => true,
        ]);
        $user = User::query()->create(['chat_id' => '999', 'name' => 'U', 'telegram_id' => 999]);
        $client = Client::query()->create([
            'id' => 'P'.$panel->id.'_L_DEL',
            'count_of_devices' => 1,
            'username' => 'L_DEL',
            'password' => '',
            'chat_id' => '999',
            'user_id' => $user->id,
            'created_at' => now(),
            'is_deleted' => false,
        ]);

        $this->post(route('admin.localservices.services.destroy'), [
            'client_id' => $client->id,
            'request_key' => (string) Str::uuid(),
        ])->assertRedirect()
            ->assertSessionHas('success');

        $client->refresh();
        $this->assertTrue((bool) $client->is_deleted);
        // Row still exists
        $this->assertNotNull(Client::query()->find($client->id));
    }

    public function test_repeated_create_request_key_does_not_repeat_ambiguous_panel_post_or_refund(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'Ambiguous', 'type' => 'marzban', 'base_url' => 'https://amb.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $plan = LocalPlan::query()->create(['name' => 'Paid', 'price' => 25000, 'days' => 30, 'traffic_gb' => 5, 'devices' => 1, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        User::query()->create(['chat_id' => '7001', 'name' => 'Ambiguous User', 'telegram_id' => 'amb']);
        $wallet = Wallet::query()->create(['chat_id' => '7001', 'balance' => '50000']);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/api/user')) {
                return Http::response(['error' => 'upstream timeout'], 500);
            }

            return Http::response([], 200);
        });
        $key = (string) Str::uuid();
        $payload = ['chat_id' => '7001', 'plan_id' => $plan->id, 'charge_wallet' => true, 'request_key' => $key];

        $this->post(route('admin.localservices.services.store'), $payload)->assertRedirect()->assertSessionHas('error');
        $this->post(route('admin.localservices.services.store'), $payload)->assertRedirect()->assertSessionHas('error');
        $payload['request_key'] = (string) Str::uuid();
        $this->post(route('admin.localservices.services.store'), $payload)->assertRedirect()->assertSessionHas('error');

        $this->assertSame(1, Http::recorded()->filter(fn ($record) => $record[0]->method() === 'POST' && str_ends_with($record[0]->url(), '/api/user'))->count());
        $this->assertSame('25000', $wallet->fresh()->balance);
        $this->assertDatabaseHas('admin_local_service_operations', ['request_key' => $key, 'state' => AdminLocalServiceOperation::MANUAL_REVIEW, 'refund_transaction_id' => null]);
        $this->assertSame(1, WalletTransaction::query()->where('chat_id', '7001')->count());
    }

    public function test_ambiguous_create_notifies_customer_and_admins(): void
    {
        $this->actingAsAdmin();
        $admin = Admin::query()->firstOrFail();
        $admin->forceFill(['chat_id' => '99001'])->save();
        $panel = Panel::query()->create(['name' => 'Notify Review', 'type' => 'marzban', 'base_url' => 'https://notify-review.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $user = User::query()->create(['chat_id' => '7013', 'name' => 'Notify User', 'telegram_id' => 'notify-user']);
        $plan = LocalPlan::query()->create(['name' => 'Notify Plan', 'price' => 10000, 'days' => 30, 'traffic_gb' => 10, 'devices' => 1, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        $sent = [];
        $telegram = \Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('sendMessage')->andReturnUsing(function (string $chatId, string $message, array $params = []) use (&$sent): array {
            $sent[] = ['chat_id' => $chatId, 'message' => $message, 'params' => $params];

            return ['ok' => true];
        });
        $this->app->instance(TelegramService::class, $telegram);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }

            throw new ConnectionException('timed out');
        });

        $this->post(route('admin.localservices.services.store'), [
            'chat_id' => $user->chat_id, 'plan_id' => $plan->id, 'request_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertContains('7013', array_column($sent, 'chat_id'));
        $this->assertContains('99001', array_column($sent, 'chat_id'));
        $this->assertDatabaseHas('admin_local_service_operations', [
            'chat_id' => '7013', 'state' => AdminLocalServiceOperation::MANUAL_REVIEW,
        ]);
    }

    public function test_definite_create_rejection_refunds_once_and_repeated_key_does_not_post_again(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'Rejected', 'type' => 'marzban', 'base_url' => 'https://reject.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $plan = LocalPlan::query()->create(['name' => 'Paid', 'price' => 12000, 'days' => 30, 'traffic_gb' => 5, 'devices' => 1, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        User::query()->create(['chat_id' => '7002', 'name' => 'Rejected User', 'telegram_id' => 'rej']);
        $wallet = Wallet::query()->create(['chat_id' => '7002', 'balance' => '30000']);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/api/user')) {
                return Http::response(['detail' => 'invalid user'], 400);
            }

            return Http::response([], 200);
        });
        $key = (string) Str::uuid();
        $payload = ['chat_id' => '7002', 'plan_id' => $plan->id, 'charge_wallet' => true, 'request_key' => $key];

        $this->post(route('admin.localservices.services.store'), $payload)->assertRedirect()->assertSessionHas('error');
        $this->post(route('admin.localservices.services.store'), $payload)->assertRedirect()->assertSessionHas('error');

        $this->assertSame('30000', $wallet->fresh()->balance);
        $this->assertSame(2, WalletTransaction::query()->where('chat_id', '7002')->count());
        $this->assertDatabaseHas('admin_local_service_operations', ['request_key' => $key, 'state' => AdminLocalServiceOperation::FAILED]);
        $this->assertSame(1, Http::recorded()->filter(fn ($record) => $record[0]->method() === 'POST' && str_ends_with($record[0]->url(), '/api/user'))->count());
    }

    public function test_ambiguous_renew_toggle_reset_and_delete_are_never_replayed(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'Uncertain', 'type' => 'marzban', 'base_url' => 'https://uncertain.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $plan = LocalPlan::query()->create(['name' => 'Plan', 'price' => 1000, 'days' => 30, 'traffic_gb' => 10, 'devices' => 1, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        $user = User::query()->create(['chat_id' => '7003', 'name' => 'User', 'telegram_id' => 'unc']);
        $clients = [];
        foreach (['renew', 'enabled', 'reset', 'delete'] as $suffix) {
            $clients[$suffix] = Client::query()->create([
                'id' => 'P'.$panel->id.'_remote-'.$suffix, 'count_of_devices' => 1,
                'username' => 'remote-'.$suffix, 'password' => '', 'chat_id' => '7003',
                'user_id' => $user->id, 'created_at' => now(),
            ]);
        }
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }
            if ($request->method() === 'GET') {
                return Http::response(['username' => 'remote', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 100, 'expire' => time() + 86400, 'note' => '(1x) 10GB-30D', 'created_at' => gmdate('c')], 200);
            }
            if (in_array($request->method(), ['PUT', 'DELETE', 'POST'], true)) {
                return Http::response(['error' => 'uncertain'], 500);
            }

            return Http::response([], 200);
        });

        $requests = [
            [route('admin.localservices.services.renew'), ['client_id' => $clients['renew']->id, 'plan_id' => $plan->id]],
            [route('admin.localservices.services.enabled'), ['client_id' => $clients['enabled']->id, 'enabled' => false]],
            [route('admin.localservices.services.reset-traffic'), ['client_id' => $clients['reset']->id]],
            [route('admin.localservices.services.destroy'), ['client_id' => $clients['delete']->id]],
        ];
        foreach ($requests as [$url, $data]) {
            $key = (string) Str::uuid();
            $data['request_key'] = $key;
            $this->post($url, $data)->assertRedirect()->assertSessionHas('error');
            $this->post($url, $data)->assertRedirect()->assertSessionHas('error');
            $data['request_key'] = (string) Str::uuid();
            $this->post($url, $data)->assertRedirect()->assertSessionHas('error');
            $this->assertDatabaseHas('admin_local_service_operations', ['request_key' => $key, 'state' => AdminLocalServiceOperation::MANUAL_REVIEW]);
        }

        $sent = Http::recorded()->filter(fn ($record) => in_array($record[0]->method(), ['PUT', 'DELETE', 'POST'], true)
            && str_starts_with($record[0]->url(), 'https://uncertain.example/')
            && ! str_ends_with($record[0]->url(), '/api/admin/token'));
        $this->assertSame(4, $sent->count());
    }

    public function test_ambiguous_reset_post_during_renewal_freezes_operation_without_refund_or_retry(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'Renew Reset', 'type' => 'marzban', 'base_url' => 'https://renew-reset.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $plan = LocalPlan::query()->create(['name' => 'Paid Renew', 'price' => 8000, 'days' => 30, 'traffic_gb' => 10, 'devices' => 2, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        $user = User::query()->create(['chat_id' => '7011', 'name' => 'Renew User', 'telegram_id' => 'renew']);
        $wallet = Wallet::query()->create(['chat_id' => '7011', 'balance' => '20000']);
        $client = Client::query()->create(['id' => 'P'.$panel->id.'_renew-user', 'count_of_devices' => 1, 'username' => 'renew-user', 'password' => '', 'chat_id' => $user->chat_id, 'user_id' => $user->id, 'created_at' => now()]);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/admin/token') {
                return Http::response(['access_token' => 'token'], 200);
            }
            if ($path === '/api/user/renew-user' && $request->method() === 'GET') {
                return Http::response(['username' => 'renew-user', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 100, 'expire' => time() + 86400, 'note' => '(1x) 10GB-30D', 'created_at' => gmdate('c')], 200);
            }
            if ($path === '/api/user/renew-user/reset' && $request->method() === 'POST') {
                return Http::response(['error' => 'timeout'], 500);
            }

            return Http::response([], 200);
        });
        $key = (string) Str::uuid();
        $payload = ['client_id' => $client->id, 'plan_id' => $plan->id, 'charge_wallet' => true, 'request_key' => $key];

        $this->post(route('admin.localservices.services.renew'), $payload)->assertRedirect()->assertSessionHas('error');
        $this->post(route('admin.localservices.services.renew'), $payload)->assertRedirect()->assertSessionHas('error');
        $payload['request_key'] = (string) Str::uuid();
        $this->post(route('admin.localservices.services.renew'), $payload)->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseHas('admin_local_service_operations', ['request_key' => $key, 'state' => AdminLocalServiceOperation::MANUAL_REVIEW, 'refund_transaction_id' => null]);
        $this->assertSame('12000', $wallet->fresh()->balance);
        $this->assertSame(1, WalletTransaction::query()->where('chat_id', '7011')->count());
        $this->assertSame(1, Http::recorded()->filter(fn ($record) => $record[0]->method() === 'POST' && str_ends_with($record[0]->url(), '/api/user/renew-user/reset'))->count());
    }

    public function test_pasarguard_ambiguous_renew_reset_enters_manual_review_without_replay_or_refund(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'PasarGuard Renew', 'type' => 'pasarguard', 'base_url' => 'https://pg-renew.example', 'username' => '', 'secret' => Crypt::encryptString('pg_key_test'), 'is_active' => true]);
        $plan = LocalPlan::query()->create(['name' => 'PasarGuard Plan', 'price' => 9000, 'days' => 30, 'traffic_gb' => 10, 'devices' => 2, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        $user = User::query()->create(['chat_id' => '7014', 'name' => 'PasarGuard User', 'telegram_id' => 'pg-renew']);
        $wallet = Wallet::query()->create(['chat_id' => '7014', 'balance' => '20000']);
        $client = Client::query()->create(['id' => 'P'.$panel->id.'_42-pg-user', 'count_of_devices' => 1, 'username' => 'pg-user', 'password' => '', 'chat_id' => $user->chat_id, 'user_id' => $user->id, 'created_at' => now()]);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/admin/token') {
                return Http::response(['access_token' => 'token'], 200);
            }
            if ($path === '/api/user/by-id/42' && $request->method() === 'GET') {
                return Http::response(['id' => 42, 'username' => 'pg-user', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 10737418240, 'expire' => time() + 86400, 'note' => '(1x) 10GB-30D', 'created_at' => gmdate('c')], 200);
            }
            if ($path === '/api/user/by-id/42/reset' && $request->method() === 'POST') {
                return Http::response(['detail' => 'upstream timeout'], 500);
            }

            return Http::response([], 200);
        });
        $key = (string) Str::uuid();
        $payload = ['client_id' => $client->id, 'plan_id' => $plan->id, 'charge_wallet' => true, 'request_key' => $key];

        $this->post(route('admin.localservices.services.renew'), $payload)->assertRedirect()->assertSessionHas('error');
        $this->post(route('admin.localservices.services.renew'), $payload)->assertRedirect()->assertSessionHas('error');
        $payload['request_key'] = (string) Str::uuid();
        $this->post(route('admin.localservices.services.renew'), $payload)->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseHas('admin_local_service_operations', ['request_key' => $key, 'state' => AdminLocalServiceOperation::MANUAL_REVIEW, 'refund_transaction_id' => null]);
        $this->assertSame('11000', $wallet->fresh()->balance);
        $this->assertSame(1, WalletTransaction::query()->where('chat_id', '7014')->count());
        $this->assertSame(1, Http::recorded()->filter(fn ($record) => $record[0]->method() === 'POST' && str_ends_with($record[0]->url(), '/api/user/by-id/42/reset'))->count());
    }

    public function test_manual_resolution_confirms_remote_account_and_editor_cannot_resolve(): void
    {
        $panel = Panel::query()->create(['name' => 'Review', 'type' => 'marzban', 'base_url' => 'https://review.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $user = User::query()->create(['chat_id' => '7004', 'name' => 'Review User', 'telegram_id' => 'review']);
        $plan = LocalPlan::query()->create(['name' => 'Plan', 'price' => 0, 'days' => 30, 'traffic_gb' => 10, 'devices' => 2, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        $operation = AdminLocalServiceOperation::query()->create([
            'request_key' => (string) Str::uuid(), 'operation' => 'create', 'state' => AdminLocalServiceOperation::MANUAL_DELIVERY,
            'chat_id' => $user->chat_id, 'username' => 'manual-user', 'client_id' => 'P'.$panel->id.'_manual-user',
            'payload' => ['chat_id' => $user->chat_id, 'plan_id' => $plan->id], 'processing_started_at' => now(),
        ]);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }

            return Http::response(['username' => 'manual-user', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 100, 'expire' => time() + 86400, 'note' => '(2x) 10GB-30D', 'created_at' => gmdate('c')], 200);
        });

        $this->actingAsEditor()->post(route('admin.localservices.operations.resolve'), ['operation_id' => $operation->id, 'resolution' => 'confirm_success'])->assertForbidden();
        $this->actingAsAdmin()->post(route('admin.localservices.operations.resolve'), ['operation_id' => $operation->id, 'resolution' => 'confirm_success'])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('admin_local_service_operations', [
            'id' => $operation->id, 'state' => AdminLocalServiceOperation::SUCCEEDED,
            'resolved_by' => Admin::query()->where('role', AdminRole::Admin)->value('id'),
        ]);
        $this->assertDatabaseHas('clients', ['id' => 'P'.$panel->id.'_manual-user', 'chat_id' => '7004', 'count_of_devices' => 2]);
    }

    public function test_manual_renew_absence_resolution_refuses_refund_when_remote_expiry_was_extended(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'Renew Review', 'type' => 'marzban', 'base_url' => 'https://renew-review.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $user = User::query()->create(['chat_id' => '7012', 'name' => 'Renew Review User', 'telegram_id' => 'renew-review']);
        $plan = LocalPlan::query()->create(['name' => 'Renew Plan', 'price' => 10000, 'days' => 30, 'traffic_gb' => 10, 'devices' => 2, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        $client = Client::query()->create(['id' => 'P'.$panel->id.'_renew-review', 'count_of_devices' => 1, 'username' => 'renew-review', 'password' => '', 'chat_id' => $user->chat_id, 'user_id' => $user->id, 'created_at' => now()]);
        $wallet = Wallet::query()->create(['chat_id' => $user->chat_id, 'balance' => '0']);
        $debit = WalletTransaction::query()->create([
            'wallet_id' => $wallet->id, 'amount' => '10000', 'operation' => WalletOperation::Decrease->value,
            'chat_id' => $user->chat_id, 'status' => WalletTransactionStatus::Success->value,
            'type' => WalletTransactionType::Buy->value,
        ]);
        $expireAt = now()->addDay()->timestamp;
        $operation = AdminLocalServiceOperation::query()->create([
            'request_key' => (string) Str::uuid(), 'operation' => 'renew', 'state' => AdminLocalServiceOperation::MANUAL_REVIEW,
            'chat_id' => $user->chat_id, 'client_id' => $client->id,
            'payload' => ['client_id' => $client->id, 'plan_id' => $plan->id, 'charge_wallet' => true],
            'pre_state' => ['expire_at' => $expireAt - 86400],
            'amount' => 10000, 'debit_transaction_id' => $debit->id, 'processing_started_at' => now(),
        ]);
        Http::fake(function ($request) use ($expireAt) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }

            return Http::response(['username' => 'renew-review', 'status' => 'active', 'used_traffic' => 0, 'data_limit' => 100, 'expire' => $expireAt, 'note' => '(1x) 10GB-30D', 'created_at' => gmdate('c')], 200);
        });

        $this->post(route('admin.localservices.operations.resolve'), [
            'operation_id' => $operation->id, 'resolution' => 'confirm_absent',
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame('0', $wallet->fresh()->balance);
        $this->assertDatabaseHas('admin_local_service_operations', [
            'id' => $operation->id, 'state' => AdminLocalServiceOperation::MANUAL_REVIEW,
            'refund_transaction_id' => null,
        ]);
        $this->assertNull($operation->fresh()->resolved_by);
    }

    public function test_manual_renew_success_requires_live_expiry_to_show_the_renewal_was_applied(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'Renew Verify', 'type' => 'marzban', 'base_url' => 'https://renew-verify.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $user = User::query()->create(['chat_id' => '7015', 'name' => 'Renew Verify User', 'telegram_id' => 'renew-verify']);
        $plan = LocalPlan::query()->create(['name' => 'Renew Verify Plan', 'price' => 10000, 'days' => 30, 'traffic_gb' => 10, 'devices' => 2, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        $client = Client::query()->create(['id' => 'P'.$panel->id.'_renew-verify', 'count_of_devices' => 1, 'username' => 'renew-verify', 'password' => '', 'chat_id' => $user->chat_id, 'user_id' => $user->id, 'created_at' => now()]);
        $beforeExpiry = now()->addDays(5)->timestamp;
        $operation = AdminLocalServiceOperation::query()->create([
            'request_key' => (string) Str::uuid(), 'operation' => 'renew', 'state' => AdminLocalServiceOperation::MANUAL_REVIEW,
            'chat_id' => $user->chat_id, 'client_id' => $client->id,
            'payload' => ['client_id' => $client->id, 'plan_id' => $plan->id, 'charge_wallet' => false],
            'pre_state' => ['expire_at' => $beforeExpiry], 'processing_started_at' => now(),
        ]);
        $remoteExpiry = $beforeExpiry;
        $remoteUsedTraffic = '1.00 GB';
        Http::fake(function ($request) use (&$remoteExpiry, &$remoteUsedTraffic) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }

            return Http::response(['username' => 'renew-verify', 'status' => 'active', 'used_traffic' => $remoteUsedTraffic === '0.00 GB' ? 0 : 1073741824, 'data_limit' => 10737418240, 'expire' => $remoteExpiry, 'note' => '(1x) 10GB-30D', 'created_at' => gmdate('c')], 200);
        });

        $this->post(route('admin.localservices.operations.resolve'), ['operation_id' => $operation->id, 'resolution' => 'confirm_success'])
            ->assertRedirect()->assertSessionHas('error');
        $this->assertSame(AdminLocalServiceOperation::MANUAL_REVIEW, $operation->fresh()->state);

        $remoteExpiry = $beforeExpiry + 30 * 86400;
        $this->post(route('admin.localservices.operations.resolve'), ['operation_id' => $operation->id, 'resolution' => 'confirm_success'])
            ->assertRedirect()->assertSessionHas('error');
        $this->assertSame(AdminLocalServiceOperation::MANUAL_REVIEW, $operation->fresh()->state);

        $remoteUsedTraffic = '0.00 GB';
        $confirmed = $this->post(route('admin.localservices.operations.resolve'), ['operation_id' => $operation->id, 'resolution' => 'confirm_success']);
        $confirmed->assertRedirect();
        $this->assertTrue($confirmed->getSession()->has('success'), (string) $confirmed->getSession()->get('error'));
        $this->assertSame(AdminLocalServiceOperation::SUCCEEDED, $operation->fresh()->state);
    }

    public function test_create_success_followed_by_failed_get_is_manual_delivery_without_refund_or_repost(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'Delivery', 'type' => 'marzban', 'base_url' => 'https://delivery.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $plan = LocalPlan::query()->create(['name' => 'Paid', 'price' => 15000, 'days' => 30, 'traffic_gb' => 5, 'devices' => 1, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        User::query()->create(['chat_id' => '7005', 'name' => 'Delivery User', 'telegram_id' => 'delivery']);
        $wallet = Wallet::query()->create(['chat_id' => '7005', 'balance' => '30000']);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/admin/token') {
                return Http::response(['access_token' => 'token'], 200);
            }
            if ($path === '/api/user' && $request->method() === 'POST') {
                return Http::response(['username' => $request['username']], 200);
            }
            if ($request->method() === 'GET') {
                return Http::response(['error' => 'temporary read failure'], 500);
            }

            return Http::response([], 200);
        });
        $key = (string) Str::uuid();
        $payload = ['chat_id' => '7005', 'plan_id' => $plan->id, 'charge_wallet' => true, 'request_key' => $key];

        $this->post(route('admin.localservices.services.store'), $payload)->assertRedirect()->assertSessionHas('error');
        $this->post(route('admin.localservices.services.store'), $payload)->assertRedirect()->assertSessionHas('error');

        $operation = AdminLocalServiceOperation::query()->where('request_key', $key)->firstOrFail();
        $this->assertSame(AdminLocalServiceOperation::MANUAL_DELIVERY, $operation->state);
        $this->assertNotNull($operation->username);
        $this->assertSame('15000', $wallet->fresh()->balance);
        $this->assertNull($operation->refund_transaction_id);
        $this->assertSame(1, Http::recorded()->filter(fn ($record) => $record[0]->method() === 'POST' && str_ends_with($record[0]->url(), '/api/user'))->count());
    }

    public function test_attach_requires_remote_get_to_find_account(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'Attach Missing', 'type' => 'marzban', 'base_url' => 'https://missing.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        User::query()->create(['chat_id' => '7006', 'name' => 'Missing User', 'telegram_id' => 'missing']);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }

            return Http::response(['detail' => 'not found'], 404);
        });

        $this->post(route('admin.localservices.services.attach'), ['panel_id' => $panel->id, 'remote_key' => 'absent', 'chat_id' => '7006'])
            ->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseMissing('clients', ['id' => 'P'.$panel->id.'_absent']);
    }

    public function test_live_status_reads_normalized_remote_account_data(): void
    {
        $this->actingAsAdmin();
        $this->fakeSuccessfulPanelApi();
        $panel = Panel::query()->create(['name' => 'Live', 'type' => 'marzban', 'base_url' => 'https://live.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $user = User::query()->create(['chat_id' => '7008', 'name' => 'Live User', 'telegram_id' => 'live']);
        $client = Client::query()->create(['id' => 'P'.$panel->id.'_live-user', 'count_of_devices' => 1, 'username' => 'live-user', 'password' => '', 'chat_id' => $user->chat_id, 'user_id' => $user->id, 'created_at' => now()]);

        $this->get(route('admin.localservices.services.live', ['client_id' => $client->id]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('plan', '(2x) 10GB-30D Test');
    }

    public function test_admin_local_lifecycle_rejects_multi_panel_bundle_plans(): void
    {
        $this->actingAsAdmin();
        $primary = Panel::query()->create(['name' => 'Primary', 'type' => 'marzban', 'base_url' => 'https://primary.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $secondary = Panel::query()->create(['name' => 'Secondary', 'type' => 'marzban', 'base_url' => 'https://secondary.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $plan = LocalPlan::query()->create(['name' => 'Bundle Plan', 'price' => 10000, 'days' => 30, 'traffic_gb' => 10, 'devices' => 1, 'panel_id' => $primary->id, 'group_name' => 'default', 'is_active' => true]);
        PlanPanel::query()->create(['plan_id' => $plan->id, 'panel_id' => $primary->id, 'label' => 'Primary', 'sort_order' => 0]);
        PlanPanel::query()->create(['plan_id' => $plan->id, 'panel_id' => $secondary->id, 'label' => 'Secondary', 'sort_order' => 1]);
        User::query()->create(['chat_id' => '7009', 'name' => 'Bundle User', 'telegram_id' => 'bundle']);
        Http::fake();
        $key = (string) Str::uuid();

        $this->post(route('admin.localservices.services.store'), ['chat_id' => '7009', 'plan_id' => $plan->id, 'request_key' => $key])
            ->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseMissing('admin_local_service_operations', ['request_key' => $key]);
        $this->assertCount(0, Http::recorded());
    }

    public function test_notification_failures_do_not_change_confirmed_create_result(): void
    {
        $this->actingAsAdmin();
        $this->fakeSuccessfulPanelApi();
        $panel = Panel::query()->create(['name' => 'Notify', 'type' => 'marzban', 'base_url' => 'https://notify.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $plan = LocalPlan::query()->create(['name' => 'Notify Plan', 'price' => 0, 'days' => 30, 'traffic_gb' => 5, 'devices' => 1, 'panel_id' => $panel->id, 'group_name' => 'default', 'is_active' => true]);
        User::query()->create(['chat_id' => '7010', 'name' => 'Notify User', 'telegram_id' => 'notify']);
        $telegram = \Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('sendMessage')->once()->andThrow(new \RuntimeException('Telegram unavailable'));
        $postConfig = \Mockery::mock(PostConfigService::class);
        $postConfig->shouldReceive('send')->once()->andThrow(new \RuntimeException('Post config unavailable'));
        app()->instance(TelegramService::class, $telegram);
        app()->instance(PostConfigService::class, $postConfig);

        $this->post(route('admin.localservices.services.store'), [
            'chat_id' => '7010', 'plan_id' => $plan->id, 'request_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('clients', ['chat_id' => '7010']);
        $this->assertDatabaseHas('admin_local_service_operations', ['chat_id' => '7010', 'state' => AdminLocalServiceOperation::SUCCEEDED]);
    }

    public function test_manual_confirm_absent_refunds_once_and_stale_processing_is_frozen(): void
    {
        $this->actingAsAdmin();
        $panel = Panel::query()->create(['name' => 'Absent', 'type' => 'marzban', 'base_url' => 'https://absent.example', 'username' => 'admin', 'secret' => Crypt::encryptString('s'), 'is_active' => true]);
        $user = User::query()->create(['chat_id' => '7007', 'name' => 'Absent User', 'telegram_id' => 'absent']);
        $wallet = Wallet::query()->create(['chat_id' => '7007', 'balance' => '0']);
        $operation = AdminLocalServiceOperation::query()->create([
            'request_key' => (string) Str::uuid(), 'operation' => 'create', 'state' => AdminLocalServiceOperation::MANUAL_REVIEW,
            'chat_id' => $user->chat_id, 'client_id' => 'P'.$panel->id.'_gone', 'username' => 'gone',
            'payload' => ['chat_id' => $user->chat_id], 'amount' => 10000, 'processing_started_at' => now()->subMinutes(20),
        ]);
        $stale = AdminLocalServiceOperation::query()->create([
            'request_key' => (string) Str::uuid(), 'operation' => 'enabled', 'state' => AdminLocalServiceOperation::PROCESSING,
            'payload' => ['client_id' => 'P'.$panel->id.'_stale'], 'processing_started_at' => now()->subMinutes(30),
        ]);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/admin/token')) {
                return Http::response(['access_token' => 'token'], 200);
            }

            return Http::response(['detail' => 'not found'], 404);
        });

        $this->post(route('admin.localservices.operations.resolve'), ['operation_id' => $operation->id, 'resolution' => 'confirm_absent'])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('10000', $wallet->fresh()->balance);
        $this->assertNotNull($operation->fresh()->refund_transaction_id);
        $this->assertSame(1, app(LocalUserService::class)->reconcileStaleProcessing());
        $this->assertSame(AdminLocalServiceOperation::MANUAL_REVIEW, $stale->fresh()->state);
    }
}
