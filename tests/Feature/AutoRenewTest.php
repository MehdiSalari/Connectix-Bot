<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WalletOperation;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\AutoRenewRule;
use App\Models\Client;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Connectix\ConnectixService;
use App\Services\Features\AutoRenewService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Payment\PaymentService;
use App\Services\Plan\PlanService;
use App\Services\Purchase\ClientProvisioner;
use App\Services\Purchase\ProvisionResult;
use App\Services\Resellers\ResellerService;
use App\Services\Telegram\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class AutoRenewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectix_bot.telegram.token' => 'test-token', 'connectix_bot.admin_ids' => ['100']]);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200)]);
    }

    private function userAndClient(string $chatId = '9001'): array
    {
        $user = User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => $chatId,
            'name' => 'Auto Renew User',
            'test' => false,
        ]);
        $client = Client::query()->create([
            'id' => 'client-'.$chatId,
            'count_of_devices' => 1,
            'username' => 'renew-'.$chatId,
            'password' => 'pass1234',
            'chat_id' => $chatId,
            'user_id' => $user->id,
            'created_at' => now(),
        ]);

        return [$user, $client];
    }

    private function service(?ConnectixService $connectix = null, ?PlanService $plans = null, ?ClientProvisioner $provisioner = null): AutoRenewService
    {
        return new AutoRenewService(
            $connectix ?? Mockery::mock(ConnectixService::class),
            $plans ?? Mockery::mock(PlanService::class),
            app(PaymentService::class),
            $provisioner ?? Mockery::mock(ClientProvisioner::class),
            app(PanelSettingsService::class),
            app(TelegramService::class),
            app(ResellerService::class),
        );
    }

    private function plan(): array
    {
        return ['id' => 'plan-1', 'title' => '(1x) 30GB-1M', 'sell_price' => '100000', 'count_of_devices' => 1];
    }

    private function clientData(string $expiry): array
    {
        return [
            'username' => 'renew-user',
            'plans' => [[
                'id' => 'client-plan-1',
                'name' => '(1x) 30GB-1M',
                'expire_date' => $expiry,
                'panel_status' => 'active',
                'is_active' => true,
            ]],
        ];
    }

    public function test_user_can_enable_and_disable_only_their_own_account_using_the_last_paid_plan(): void
    {
        [$user, $client] = $this->userAndClient();
        Payment::query()->create([
            'chat_id' => $user->chat_id,
            'client_id' => $client->id,
            'plan_id' => 'plan-1',
            'price' => '100000',
            'is_paid' => PaymentStatus::Paid,
            'method' => PaymentMethod::Wallet,
            'created_at' => now(),
        ]);
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('findByIdForExistingOrder')->once()->with('plan-1')->andReturn($this->plan());
        $service = $this->service(plans: $plans);

        $enabled = $service->toggle((string) $user->chat_id, (string) $client->id);
        $this->assertTrue($enabled['enabled']);
        $this->assertDatabaseHas('auto_renew_rules', [
            'client_id' => $client->id,
            'chat_id' => $user->chat_id,
            'plan_id' => 'plan-1',
            'enabled' => 1,
            'state' => 'active',
        ]);

        $disabled = $service->toggle((string) $user->chat_id, (string) $client->id);
        $this->assertFalse($disabled['enabled']);
        $this->assertDatabaseHas('auto_renew_rules', ['client_id' => $client->id, 'enabled' => 0]);
    }

    public function test_user_cannot_enable_auto_renew_for_another_users_account(): void
    {
        [, $client] = $this->userAndClient('9001');

        $this->expectException(\DomainException::class);
        $this->service()->toggle('9002', (string) $client->id);
    }

    public function test_global_switch_and_lead_time_are_admin_configurable(): void
    {
        $service = $this->service();
        $this->assertTrue($service->available());
        $this->assertSame(24, $service->leadHours());

        $service->saveSettings(false, 500);
        $this->assertFalse($service->available());
        $this->assertSame(168, $service->leadHours());
    }

    public function test_low_wallet_balance_schedules_retry_and_notifies_without_creating_payment(): void
    {
        [, $client] = $this->userAndClient();
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '5000']);
        $rule = AutoRenewRule::query()->create([
            'client_id' => $client->id,
            'chat_id' => '9001',
            'plan_id' => 'plan-1',
            'enabled' => true,
            'state' => 'active',
            'next_check' => 0,
        ]);
        $connectix = Mockery::mock(ConnectixService::class);
        $connectix->shouldReceive('getClientData')->once()->with($client->id)->andReturn($this->clientData(now()->addHours(2)->format('Y-m-d H:i:s')));
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('findByIdForExistingOrder')->once()->with('plan-1')->andReturn($this->plan());

        $this->service($connectix, $plans)->runAll();

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(5000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(1, (int) $rule->fresh()->fails);
        $this->assertGreaterThan(time() + 2 * 3600, (int) $rule->fresh()->next_check);
        $this->assertNotSame(0, (int) $rule->fresh()->last_notice);
    }

    public function test_due_renewal_debits_once_and_uses_the_guarded_client_provisioner(): void
    {
        [$user, $client] = $this->userAndClient();
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '150000']);
        $rule = AutoRenewRule::query()->create([
            'client_id' => $client->id,
            'chat_id' => '9001',
            'plan_id' => 'plan-1',
            'enabled' => true,
            'state' => 'active',
            'next_check' => 0,
        ]);
        $connectix = Mockery::mock(ConnectixService::class);
        $connectix->shouldReceive('getClientData')->twice()->with($client->id)->andReturn(
            $this->clientData(now()->addHours(2)->format('Y-m-d H:i:s')),
            $this->clientData(now()->addDays(30)->format('Y-m-d H:i:s')),
        );
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('findByIdForExistingOrder')->once()->with('plan-1')->andReturn($this->plan());
        $provisioner = Mockery::mock(ClientProvisioner::class);
        $provisioner->shouldReceive('provision')->once()->andReturnUsing(function (Payment $payment) use ($user): ProvisionResult {
            $payment->forceFill([
                'is_paid' => PaymentStatus::Paid,
                'provisioning_status' => Payment::PROVISIONING_COMPLETED,
                'provisioning_stage' => Payment::PROVISIONING_STAGE_COMPLETED,
            ])->save();

            return ProvisionResult::provisioned($payment, $user, ['username' => 'renew-user']);
        });

        $this->assertSame(1, $this->service($connectix, $plans, $provisioner)->runAll());

        $this->assertSame(50000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(PaymentStatus::Paid, Payment::query()->first()->is_paid);
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransactionType::Buy->value)->count());
        $this->assertNull($rule->fresh()->current_payment_id);
        $this->assertGreaterThan(0, (int) $rule->fresh()->last_ok);
        $this->assertSame('active', $rule->fresh()->state);
    }

    public function test_definite_pre_write_failure_refunds_once_and_schedules_a_later_attempt(): void
    {
        [, $client] = $this->userAndClient();
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '150000']);
        $rule = AutoRenewRule::query()->create([
            'client_id' => $client->id,
            'chat_id' => '9001',
            'plan_id' => 'plan-1',
            'enabled' => true,
            'state' => 'active',
            'next_check' => 0,
        ]);
        $connectix = Mockery::mock(ConnectixService::class);
        $connectix->shouldReceive('getClientData')->once()->andReturn($this->clientData(now()->addHours(2)->format('Y-m-d H:i:s')));
        $plans = Mockery::mock(PlanService::class);
        $plans->shouldReceive('findByIdForExistingOrder')->once()->andReturn($this->plan());
        $provisioner = Mockery::mock(ClientProvisioner::class);
        $provisioner->shouldReceive('provision')->once()->andReturnUsing(function (Payment $payment): ProvisionResult {
            $payment->forceFill([
                'provisioning_status' => Payment::PROVISIONING_RETRYABLE_FAILED,
                'provisioning_stage' => Payment::PROVISIONING_STAGE_ADDING_PLAN,
                'provisioning_error' => 'Seller rejected the add-plan request.',
            ])->save();

            return ProvisionResult::failed($payment, 'Seller rejected the add-plan request.');
        });

        $this->service($connectix, $plans, $provisioner)->runAll();

        $this->assertSame(150000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(2, WalletTransaction::query()->count());
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransactionType::Refund->value)->count());
        $this->assertSame(PaymentStatus::Rejected, Payment::query()->first()->is_paid);
        $this->assertNull($rule->fresh()->current_payment_id);
        $this->assertSame(1, (int) $rule->fresh()->fails);
        $this->assertGreaterThan(time(), (int) $rule->fresh()->next_check);
    }

    public function test_existing_ambiguous_payment_freezes_rule_without_refund_or_second_provisioning_attempt(): void
    {
        [, $client] = $this->userAndClient();
        $wallet = Wallet::query()->create(['chat_id' => '9001', 'balance' => '0']);
        $payment = Payment::query()->create([
            'chat_id' => '9001',
            'client_id' => $client->id,
            'plan_id' => 'plan-1',
            'price' => '100000',
            'is_paid' => PaymentStatus::Pending,
            'method' => PaymentMethod::Wallet,
            'provisioning_status' => Payment::PROVISIONING_MANUAL_REVIEW,
            'provisioning_stage' => Payment::PROVISIONING_STAGE_ADDING_PLAN,
            'created_at' => now(),
        ]);
        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'amount' => '100000',
            'operation' => WalletOperation::Decrease,
            'chat_id' => '9001',
            'status' => WalletTransactionStatus::Success,
            'type' => WalletTransactionType::Buy,
        ]);
        $rule = AutoRenewRule::query()->create([
            'client_id' => $client->id,
            'chat_id' => '9001',
            'plan_id' => 'plan-1',
            'enabled' => true,
            'state' => 'active',
            'next_check' => 0,
            'current_payment_id' => $payment->id,
        ]);
        $provisioner = Mockery::mock(ClientProvisioner::class);
        $provisioner->shouldNotReceive('provision');

        $service = $this->service(provisioner: $provisioner);
        $service->saveSettings(false, 24);
        $service->runAll();

        $this->assertSame('manual_review', $rule->fresh()->state);
        $this->assertFalse($rule->fresh()->enabled);
        $this->assertSame(0, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(1, WalletTransaction::query()->count());
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->is_paid);
    }

    public function test_admin_rejection_before_any_remote_write_refunds_the_auto_renew_debit_once(): void
    {
        [, $client] = $this->userAndClient();
        $wallet = Wallet::query()->create(['chat_id' => '9001', 'balance' => '0']);
        $payment = Payment::query()->create([
            'chat_id' => '9001',
            'client_id' => $client->id,
            'plan_id' => 'plan-1',
            'price' => '100000',
            'is_paid' => PaymentStatus::Rejected,
            'method' => PaymentMethod::Wallet,
            'provisioning_status' => Payment::PROVISIONING_PENDING,
            'provisioning_stage' => Payment::PROVISIONING_STAGE_NONE,
            'created_at' => now(),
        ]);
        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'amount' => '100000',
            'operation' => WalletOperation::Decrease,
            'chat_id' => '9001',
            'status' => WalletTransactionStatus::Success,
            'type' => WalletTransactionType::Buy,
        ]);
        $rule = AutoRenewRule::query()->create([
            'client_id' => $client->id,
            'chat_id' => '9001',
            'plan_id' => 'plan-1',
            'enabled' => true,
            'state' => 'active',
            'next_check' => 0,
            'current_payment_id' => $payment->id,
        ]);
        $provisioner = Mockery::mock(ClientProvisioner::class);
        $provisioner->shouldNotReceive('provision');

        $this->service(provisioner: $provisioner)->runAll();

        $this->assertSame(100000, (int) Wallet::query()->where('chat_id', '9001')->value('balance'));
        $this->assertSame(1, WalletTransaction::query()->where('type', WalletTransactionType::Refund->value)->count());
        $this->assertNull($rule->fresh()->current_payment_id);
    }

    public function test_paid_but_uncompleted_payment_is_frozen_instead_of_assumed_successful(): void
    {
        [, $client] = $this->userAndClient();
        Wallet::query()->create(['chat_id' => '9001', 'balance' => '0']);
        $payment = Payment::query()->create([
            'chat_id' => '9001',
            'client_id' => $client->id,
            'plan_id' => 'plan-1',
            'price' => '100000',
            'is_paid' => PaymentStatus::Paid,
            'method' => PaymentMethod::Wallet,
            'provisioning_status' => Payment::PROVISIONING_PENDING,
            'provisioning_stage' => Payment::PROVISIONING_STAGE_NONE,
            'created_at' => now(),
        ]);
        $rule = AutoRenewRule::query()->create([
            'client_id' => $client->id,
            'chat_id' => '9001',
            'plan_id' => 'plan-1',
            'enabled' => true,
            'state' => 'active',
            'next_check' => 0,
            'current_payment_id' => $payment->id,
        ]);
        $provisioner = Mockery::mock(ClientProvisioner::class);
        $provisioner->shouldNotReceive('provision');

        $this->service(provisioner: $provisioner)->runAll();

        $this->assertSame('manual_review', $rule->fresh()->state);
        $this->assertSame($payment->id, $rule->fresh()->current_payment_id);
        $this->assertSame(0, WalletTransaction::query()->count());
    }
}
