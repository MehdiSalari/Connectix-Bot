<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\LocalPlan;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\User;
use App\Services\Connectix\ConnectixService;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Plan\PlanService;
use App\Services\Purchase\ClientProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LocalPanelProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private Panel $panel;

    private LocalPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'connectix_bot.connectix.token' => '',
            'connectix_bot.connectix.active' => false,
        ]);

        $this->panel = Panel::query()->create([
            'name' => 'Local Marzban',
            'type' => 'marzban',
            'base_url' => 'https://marzban.example',
            'username' => 'admin',
            'secret' => Crypt::encryptString('panel-secret'),
            'extra' => ['proxies_json' => '{"vless":{}}', 'inbounds_json' => '{}'],
            'is_active' => true,
        ]);

        $this->plan = LocalPlan::query()->create([
            'name' => 'Gold',
            'price' => 120000,
            'days' => 30,
            'traffic_gb' => 10,
            'devices' => 2,
            'panel_id' => $this->panel->id,
            'group_name' => 'default',
            'is_free' => false,
            'is_active' => true,
        ]);

        Http::preventStrayRequests();
    }

    public function test_local_plans_join_the_existing_shop_catalogue_even_when_connectix_is_offline(): void
    {
        Http::fake([
            'https://marzban.example/api/admin/token' => Http::response(['access_token' => 'marzban-token'], 200),
        ]);

        $plans = app(PlanService::class);

        $this->assertContains('default', array_column($plans->availableGroups(), 'name'));
        $this->assertSame('L'.$this->plan->id, $plans->findSellableById('L'.$this->plan->id)['id']);
        $this->assertSame('(2x) 10GB-30D Gold', $plans->findSellableById('L'.$this->plan->id)['title']);
        $this->assertSame('Premium', $plans->findSellableById('L'.$this->plan->id)['type']);
    }

    public function test_active_local_free_plans_are_exposed_to_the_free_trial_catalogue(): void
    {
        $this->plan->forceFill(['is_free' => true, 'price' => 0])->save();

        $freePlans = app(PlanService::class)->freeTrialPlans();

        $this->assertSame('L'.$this->plan->id, $freePlans[0]['id'] ?? null);
        $this->assertSame('Free', $freePlans[0]['type'] ?? null);
    }

    public function test_local_client_create_get_renew_and_delete_are_dispatched_to_the_owning_panel(): void
    {
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ([$request->method(), $path]) {
                ['POST', '/api/admin/token'] => Http::response(['access_token' => 'marzban-token'], 200),
                ['POST', '/api/user'] => Http::response(['username' => $request['username']], 200),
                ['GET', '/api/user'] => Http::response([], 404),
                ['GET', '/api/user/'.($request->url() === '' ? '' : basename($path))] => Http::response([
                    'username' => basename($path),
                    'status' => 'active',
                    'used_traffic' => 1073741824,
                    'data_limit' => 10737418240,
                    'expire' => time() + 86400,
                    'subscription_url' => '/sub/private-token',
                    'note' => '(2x) 10GB-30D Gold',
                    'created_at' => gmdate('c'),
                ], 200),
                default => Http::response(['ok' => true], 200),
            };
        });

        $connectix = app(ConnectixService::class);
        $created = $connectix->createClient('Ali', '555', 'ali', 'L'.$this->plan->id);
        $clientId = $created['client_id'];

        $this->assertMatchesRegularExpression('/^P'.$this->panel->id.'_u[a-f0-9]{8}$/', $clientId);

        $client = $connectix->getClientData($clientId);
        $this->assertSame('https://marzban.example/sub/private-token', $client['subscription_link']);
        $this->assertSame(2, $client['count_of_devices']);
        $this->assertSame('active', $client['plans'][0]['panel_status']);

        $this->assertTrue($connectix->addPlanToClient($clientId, 'L'.$this->plan->id)['ok']);
        $connectix->deleteClient($clientId);

        Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user'));
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT' && str_contains($request->url(), '/api/user/u'));
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), '/api/user/u'));
    }

    public function test_ambiguous_local_create_is_not_retried_and_is_marked_for_manual_review(): void
    {
        Http::fake([
            'https://marzban.example/api/admin/token' => Http::response(['access_token' => 'marzban-token'], 200),
            'https://marzban.example/api/user' => Http::response(['error' => 'upstream failure'], 500),
        ]);

        try {
            app(ConnectixService::class)->createClient('Ali', '555', 'ali', 'L'.$this->plan->id);
            $this->fail('An HTTP 500 on local account creation must be treated as ambiguous.');
        } catch (PanelDriverException $exception) {
            $this->assertTrue($exception->ambiguous);
            $this->assertStringContainsString('نام کاربری رزروشده برای بررسی', $exception->getMessage());
        }

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/user'));
    }

    public function test_paid_purchase_provisions_a_local_panel_account_through_the_payment_state_machine(): void
    {
        config(['connectix_bot.telegram.token' => 'test-token', 'connectix_bot.admin_ids' => ['1']]);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_contains($request->url(), 'api.telegram.org')) {
                return Http::response(['ok' => true, 'result' => true], 200);
            }

            return match ([$request->method(), $path]) {
                ['POST', '/api/admin/token'] => Http::response(['access_token' => 'marzban-token'], 200),
                ['POST', '/api/user'] => Http::response(['username' => $request['username']], 200),
                default => Http::response([
                    'username' => 'u12345678',
                    'status' => 'active',
                    'used_traffic' => 0,
                    'data_limit' => 10737418240,
                    'expire' => time() + 86400,
                    'subscription_url' => 'https://marzban.example/sub/private',
                    'note' => '(2x) 10GB-30D Gold',
                    'created_at' => gmdate('c'),
                ], 200),
            };
        });

        $user = User::query()->create([
            'chat_id' => '555',
            'telegram_id' => 'ali',
            'name' => 'Ali',
            'test' => false,
        ]);
        $payment = Payment::query()->create([
            'order_number' => 'CX26112201',
            'chat_id' => $user->chat_id,
            'client_id' => Payment::NEW_CLIENT,
            'plan_id' => 'L'.$this->plan->id,
            'price' => '120000',
            'is_paid' => null,
            'method' => 'wallet',
            'created_at' => now(),
            'provisioning_status' => Payment::PROVISIONING_PENDING,
            'provisioning_stage' => Payment::PROVISIONING_STAGE_NONE,
            'provisioning_attempts' => 0,
        ]);

        $result = app(ClientProvisioner::class)->provision($payment);

        $this->assertTrue($result->isProvisioned());
        $payment->refresh();
        $this->assertSame(Payment::PROVISIONING_COMPLETED, $payment->provisioning_status);
        $this->assertStringStartsWith('P'.$this->panel->id.'_', (string) $payment->client_id);
        $this->assertDatabaseHas('clients', [
            'id' => $payment->client_id,
            'chat_id' => '555',
            'username' => 'u12345678',
        ]);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.telegram.org')
            && str_ends_with($request->url(), '/sendPhoto')
            && $request->isMultipart());
    }

    public function test_ambiguous_local_panel_post_leaves_payment_in_manual_review_without_retry(): void
    {
        config(['connectix_bot.telegram.token' => 'test-token', 'connectix_bot.admin_ids' => ['1']]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                return Http::response(['ok' => true, 'result' => true], 200);
            }

            return match ([$request->method(), parse_url($request->url(), PHP_URL_PATH)]) {
                ['POST', '/api/admin/token'] => Http::response(['access_token' => 'marzban-token'], 200),
                ['POST', '/api/user'] => Http::response(['error' => 'upstream failure'], 500),
                default => Http::response([], 200),
            };
        });

        $user = User::query()->create(['chat_id' => '555', 'telegram_id' => 'ali', 'name' => 'Ali', 'test' => false]);
        $payment = Payment::query()->create([
            'order_number' => 'CX26112202',
            'chat_id' => $user->chat_id,
            'client_id' => Payment::NEW_CLIENT,
            'plan_id' => 'L'.$this->plan->id,
            'price' => '120000',
            'is_paid' => null,
            'method' => 'wallet',
            'created_at' => now(),
            'provisioning_status' => Payment::PROVISIONING_PENDING,
            'provisioning_stage' => Payment::PROVISIONING_STAGE_NONE,
            'provisioning_attempts' => 0,
        ]);

        $provisioner = app(ClientProvisioner::class);
        $first = $provisioner->provision($payment);
        $second = $provisioner->provision($payment->fresh());

        $this->assertTrue($first->needsManualReview());
        $this->assertTrue($second->needsManualReview());
        $this->assertSame(Payment::PROVISIONING_MANUAL_REVIEW, $payment->fresh()->provisioning_status);
        $this->assertSame(1, Http::recorded()->filter(
            fn (array $record): bool => str_ends_with($record[0]->url(), '/api/user'),
        )->count());
        $this->assertDatabaseCount('clients', 0);
    }

    public function test_paid_renewal_uses_the_same_local_panel_and_updates_the_existing_account(): void
    {
        config(['connectix_bot.telegram.token' => 'test-token', 'connectix_bot.admin_ids' => ['1']]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                return Http::response(['ok' => true, 'result' => true], 200);
            }
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ([$request->method(), $path]) {
                ['POST', '/api/admin/token'] => Http::response(['access_token' => 'marzban-token'], 200),
                default => Http::response([
                    'username' => 'existing-user',
                    'status' => 'active',
                    'used_traffic' => 0,
                    'data_limit' => 10737418240,
                    'expire' => time() + 86400,
                    'subscription_url' => 'https://marzban.example/sub/existing',
                    'note' => '(2x) 10GB-30D Gold',
                    'created_at' => gmdate('c'),
                ], 200),
            };
        });

        $user = User::query()->create(['chat_id' => '555', 'telegram_id' => 'ali', 'name' => 'Ali', 'test' => false]);
        $clientId = 'P'.$this->panel->id.'_existing-user';
        Client::query()->create([
            'id' => $clientId,
            'count_of_devices' => 1,
            'username' => 'existing-user',
            'password' => '',
            'chat_id' => '555',
            'user_id' => $user->id,
            'created_at' => now(),
        ]);
        $payment = Payment::query()->create([
            'order_number' => 'CX26112203',
            'chat_id' => $user->chat_id,
            'client_id' => $clientId,
            'plan_id' => 'L'.$this->plan->id,
            'price' => '120000',
            'is_paid' => null,
            'method' => 'wallet',
            'created_at' => now(),
            'provisioning_status' => Payment::PROVISIONING_PENDING,
            'provisioning_stage' => Payment::PROVISIONING_STAGE_NONE,
            'provisioning_attempts' => 0,
        ]);

        $result = app(ClientProvisioner::class)->provision($payment);

        $this->assertTrue($result->isProvisioned());
        $this->assertSame(Payment::PROVISIONING_COMPLETED, $payment->fresh()->provisioning_status);
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/api/user/existing-user'));
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/api/user/existing-user/reset'));
    }
}
