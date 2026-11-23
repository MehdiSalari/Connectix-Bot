<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\User;
use App\Models\WinbackLog;
use App\Models\WinbackSent;
use App\Services\Winback\WinbackAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * بازگشت مشتری — the win-back campaign page: eligibility (zero successful
 * payments, inactive longer than the threshold), the queue that startCampaign
 * fills with one QUEUED log per eligible chat, the stop that cancels them,
 * and the admin-only boundary on the POST route.
 */
class AdminWinbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.connectix.token' => 'panel-token',
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'connectix_bot.connectix.panel_url' => 'https://seller.connectix.vip',
            'connectix_bot.app_name' => 'Acme VPN',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);
    }

    private function makeAdmin(AdminRole $role = AdminRole::Admin): Admin
    {
        return Admin::query()->create([
            'email' => $role->value.'-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => $role,
            'permissions' => $role === AdminRole::Editor ? json_encode(['dashboard', 'winback']) : null,
        ]);
    }

    private function postingAs(AdminRole $role = AdminRole::Admin)
    {
        return $this->actingAs($this->makeAdmin($role), 'admin');
    }

    private function makeUser(string $chatId, int $daysInactive, ?string $name = null): User
    {
        return User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => 'tg_'.$chatId,
            'name' => $name ?? 'User '.$chatId,
            'created_at' => now()->subDays($daysInactive),
        ]);
    }

    private function makePayment(string $chatId, ?string $isPaid, string $method = 'card', int $daysAgo = 40): void
    {
        // Raw insert: exercise the legacy payment marker directly without
        // the PaymentMethod enum normalizing it.
        DB::table('payments')->insert([
            'chat_id' => $chatId,
            'client_id' => 'new',
            'plan_id' => 'plan-x',
            'price' => '120,000',
            'is_paid' => $isPaid,
            'method' => $method,
            'created_at' => now()->subDays($daysAgo)->format('Y-m-d H:i:s'),
        ]);
    }

    private function eligibleChatIds(): array
    {
        return array_map(
            static fn (object $row): string => (string) $row->chat_id,
            WinbackAdminService::getEligibleUsers(30)
        );
    }

    // -----------------------------------------------------------------
    // Eligibility
    // -----------------------------------------------------------------

    public function test_eligibility_targets_past_payers_by_last_successful_payment_not_registration_age(): void
    {
        // Never paid: not a win-back target.
        $this->makeUser('1001', 40);
        // Last successful payment was 40 days ago: eligible.
        $this->makeUser('1002', 40);
        $this->makePayment('1002', '1');
        // v8 checks only the settled marker, not payment method.
        $this->makeUser('1003', 40);
        $this->makePayment('1003', '1', 'loyalty');
        // Pending payment: not a past-paying customer.
        $this->makeUser('1004', 40);
        $this->makePayment('1004', null);
        // Registered yesterday but paid 40 days ago: v8 uses last payment.
        $this->makeUser('1005', 1);
        $this->makePayment('1005', 'APPROVED');
        // Old registration but recent last payment: not eligible.
        $this->makeUser('1006', 100);
        $this->makePayment('1006', '1', 'card', 5);
        // Only a non-v8 paid marker does not qualify.
        $this->makeUser('1007', 100);
        $this->makePayment('1007', '2');
        // A later payment defines a new cycle, even if an older cycle was sent.
        $this->makeUser('1008', 100);
        $this->makePayment('1008', '1', 'card', 60);
        $this->makePayment('1008', 'APPROVED', 'card', 40);
        WinbackSent::query()->create(['chat_id' => '1008', 'cycle_key' => now()->subDays(60)->format('Y-m-d')]);

        $this->assertSame(['1002', '1003', '1005', '1008'], $this->eligibleChatIds());
    }

    public function test_automatic_discovery_respects_active_switch_and_is_idempotent_per_payment_cycle(): void
    {
        $this->makeUser('1101', 100);
        $this->makePayment('1101', '1', 'card', 40);

        WinbackAdminService::saveSettings([
            'is_active' => false, 'inactive_days' => 30,
            'message_text' => 'سلام {name}', 'coupon_code' => '',
        ]);
        $this->assertSame(0, WinbackAdminService::discoverEligibleRecipients());
        $this->assertDatabaseCount('winback_logs', 0);

        WinbackAdminService::saveSettings([
            'is_active' => true, 'inactive_days' => 30,
            'message_text' => 'سلام {name}', 'coupon_code' => '',
        ]);
        $this->assertSame(1, WinbackAdminService::discoverEligibleRecipients());
        $this->assertSame(0, WinbackAdminService::discoverEligibleRecipients());
        $this->assertDatabaseCount('winback_logs', 1);
        $this->assertSame('QUEUED', WinbackLog::query()->firstOrFail()->status);
        $this->assertSame(now()->subDays(40)->format('Y-m-d'), WinbackSent::query()->value('cycle_key'));
    }

    public function test_discovery_excludes_blocked_users_active_and_queued_clients_and_recent_last_payers(): void
    {
        foreach (['1201', '1202', '1203', '1204', '1205'] as $chatId) {
            $this->makeUser($chatId, 100);
            $this->makePayment($chatId, '1', 'card', $chatId === '1205' ? 5 : 40);
        }

        DB::table('users')->where('chat_id', '1201')->update(['is_blocked' => true]);
        DB::table('clients')->insert([
            ['id' => 'active-client', 'chat_id' => '1202', 'user_id' => null, 'plan_status' => 'active', 'is_deleted' => false],
            ['id' => 'queued-client', 'chat_id' => '1203', 'user_id' => User::query()->where('chat_id', '1203')->value('id'), 'plan_status' => 'queued', 'is_deleted' => false],
        ]);

        WinbackAdminService::saveSettings([
            'is_active' => true, 'inactive_days' => 30,
            'message_text' => 'سلام {name}', 'coupon_code' => '',
        ]);

        $this->assertSame(['1204'], array_map(
            static fn (object $row): string => (string) $row->chat_id,
            WinbackAdminService::getEligibleUsers(30),
        ));
        $this->assertSame(1, WinbackAdminService::discoverEligibleRecipients());
        $this->assertSame(['1204'], WinbackLog::query()->pluck('chat_id')->all());
    }

    public function test_automatic_runner_discovers_and_sends_due_recipients(): void
    {
        $this->makeUser('1301', 50);
        $this->makePayment('1301', 'APPROVED', 'card', 40);
        WinbackAdminService::saveSettings([
            'is_active' => true, 'inactive_days' => 30,
            'message_text' => 'سلام {name}', 'coupon_code' => '',
        ]);

        $result = WinbackAdminService::runAutomaticCampaign(static fn (): bool => true, 200);

        $this->assertSame(['discovered' => 1, 'sent' => 1, 'failed' => 0, 'total' => 1], $result);
        $this->assertSame('SENT', WinbackLog::query()->firstOrFail()->status);
        $this->assertNotNull(WinbackSent::query()->where('chat_id', '1301')->value('sent_at'));
    }

    // -----------------------------------------------------------------
    // The campaign queue
    // -----------------------------------------------------------------

    public function test_manual_start_sends_immediately_even_when_automatic_cron_is_disabled(): void
    {
        $this->makeUser('1001', 40);
        $this->makeUser('1002', 40);
        $this->makeUser('1003', 40);
        $this->makePayment('1001', '1');
        $this->makePayment('1002', 'APPROVED', 'card', 50);

        $this->assertFalse((bool) WinbackAdminService::getSettings()['is_active']);

        $this->postingAs()
            ->post(route('admin.winback.store'), ['action' => 'start'])
            ->assertOk()
            ->assertSee('پیام در صف ارسال قرار گرفت');

        $logs = WinbackLog::query()->orderBy('chat_id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(['1001', '1002'], $logs->pluck('chat_id')->all());
        $this->assertSame('SENT', $logs[0]->status);
        $this->assertSame('SENT', $logs[1]->status);
        $this->assertSame(now()->subDays(40)->format('Y-m-d'), $logs[0]->cycle_key);
        $this->assertSame(now()->subDays(50)->format('Y-m-d'), $logs[1]->cycle_key);
        $this->assertStringContainsString('User 1001', $logs[0]->message);
        $this->assertSame($logs[0]->id, WinbackSent::query()->where('chat_id', '1001')->value('winback_log_id'));
        $this->assertNotNull(WinbackSent::query()->where('chat_id', '1001')->value('sent_at'));
        $this->assertFalse((bool) WinbackAdminService::getSettings()['is_active'], 'manual execution must not enable automatic cron');
        $this->assertSame('COMPLETED', WinbackAdminService::progress()['status']);
        $this->assertSame(2, WinbackAdminService::progress()['sent']);
        $this->assertCount(2, Http::recorded());

        // Each sent chat is claimed for this cycle, so a restart inside
        // the same window does not send anyone twice.
        $this->assertSame(2, WinbackSent::query()->count());
        $this->assertSame([], $this->eligibleChatIds());

        $this->postingAs()
            ->post(route('admin.winback.store'), ['action' => 'start'])
            ->assertOk();

        $this->assertDatabaseCount('winback_logs', 2);
    }

    public function test_progress_is_live_and_stop_cancels_queued_messages_after_the_in_flight_send(): void
    {
        $this->makeUser('1001', 40);
        $this->makeUser('1002', 40);
        $this->makePayment('1001', '1');
        $this->makePayment('1002', '1');
        WinbackAdminService::startCampaign();

        $seenProgress = null;
        $result = WinbackAdminService::processQueued(function () use (&$seenProgress): bool {
            $seenProgress = WinbackAdminService::progress();
            WinbackAdminService::stopCampaign();

            return true;
        });

        $this->assertSame(['sent' => 1, 'failed' => 0, 'total' => 2], $result);
        $this->assertSame('RUNNING', $seenProgress['status']);
        $this->assertSame(1, $seenProgress['current']);
        $this->assertSame(2, $seenProgress['total']);
        $this->assertSame(0, $seenProgress['sent']);
        $this->assertSame(1, WinbackLog::query()->where('status', 'SENT')->count());
        $this->assertSame(1, WinbackLog::query()->where('status', 'CANCELLED')->count());
        $this->assertSame(1, WinbackSent::query()->whereNotNull('sent_at')->count());
        $this->assertSame(0, WinbackSent::query()->whereNull('sent_at')->count());
        $this->assertSame('STOPPED', WinbackAdminService::progress()['status']);
    }

    public function test_stopping_the_campaign_cancels_the_queue(): void
    {
        $this->makeUser('1001', 40);
        $this->makeUser('1002', 40);
        $this->makePayment('1001', '1');
        $this->makePayment('1002', 'APPROVED', 'card', 50);

        WinbackAdminService::startCampaign();
        $this->assertSame(2, WinbackAdminService::getQueuedCount());

        $this->postingAs()
            ->getJson(route('admin.winback.progress'))
            ->assertOk()
            ->assertJsonPath('status', 'QUEUED');

        $this->postingAs()
            ->postJson(route('admin.winback.stop'))
            ->assertOk()
            ->assertJsonPath('cancelled', 2)
            ->assertJsonPath('progress.status', 'STOPPED');

        $this->assertSame(0, WinbackAdminService::getQueuedCount());
        $this->assertSame(2, WinbackLog::query()->where('status', 'CANCELLED')->count());
        // The claims are released, so a restart re-queues the same chats.
        $this->assertSame(0, WinbackSent::query()->count());
        $this->assertCount(2, $this->eligibleChatIds());
    }

    public function test_failed_send_releases_its_cycle_claim_so_a_later_campaign_can_retry(): void
    {
        $this->makeUser('1001', 40);
        $this->makePayment('1001', '1');
        WinbackAdminService::startCampaign();
        $this->assertSame(1, WinbackSent::query()->count());

        $result = WinbackAdminService::processQueued(static fn (): bool => false);
        $this->assertSame(['sent' => 0, 'failed' => 1, 'total' => 1], $result);
        $this->assertSame(0, WinbackSent::query()->count());
        $this->assertSame(1, count(WinbackAdminService::getEligibleUsers(30)));
    }

    public function test_queue_processing_uses_a_non_overlapping_lock(): void
    {
        $this->makeUser('1001', 40);
        $this->makePayment('1001', '1');
        WinbackAdminService::startCampaign();

        $lock = Cache::lock('winback:queue:process', 3600);
        $this->assertTrue($lock->get());
        $result = WinbackAdminService::processQueued(static fn (): bool => true);
        $this->assertSame(['sent' => 0, 'failed' => 0, 'total' => 0], $result);
        $this->assertSame('QUEUED', WinbackLog::query()->firstOrFail()->status);
        $lock->release();

        $result = WinbackAdminService::processQueued(static fn (): bool => true);
        $this->assertSame(['sent' => 1, 'failed' => 0, 'total' => 1], $result);
        $this->assertNotNull(WinbackSent::query()->where('chat_id', '1001')->value('sent_at'));
    }

    public function test_campaign_personalizes_and_html_escapes_names_and_coupon_codes(): void
    {
        $this->makeUser('1001', 40, '<b>Ali</b>');
        $this->makePayment('1001', '1');
        WinbackAdminService::saveSettings([
            'is_active' => true, 'inactive_days' => 30,
            'message_text' => 'سلام {name}', 'coupon_code' => '<SAVE10>',
        ]);
        WinbackAdminService::startCampaign();

        $log = WinbackLog::query()->firstOrFail();
        $this->assertSame('سلام &lt;b&gt;Ali&lt;/b&gt;', $log->message);

        $payloads = [];
        WinbackAdminService::processQueued(function (array $payload) use (&$payloads): bool {
            $payloads[] = $payload;

            return true;
        });
        $this->assertStringContainsString('سلام &lt;b&gt;Ali&lt;/b&gt;', $payloads[0]['text']);
        $this->assertStringContainsString('<code>&lt;SAVE10&gt;</code>', $payloads[0]['text']);
    }

    // -----------------------------------------------------------------
    // Settings
    // -----------------------------------------------------------------

    public function test_the_settings_round_trip_through_the_page(): void
    {
        $this->postingAs()
            ->post(route('admin.winback.store'), [
                'action' => 'save_settings',
                'is_active' => '1',
                'inactive_days' => '45',
                'message_text' => 'برگرد {name}',
                'coupon_code' => 'BACK10',
            ])
            ->assertOk()
            ->assertSee('تنظیمات بازگشت مشتری ذخیره شد.');

        $settings = WinbackAdminService::getSettings();
        $this->assertTrue((bool) $settings['is_active']);
        $this->assertSame(45, (int) $settings['inactive_days']);
        $this->assertSame('برگرد {name}', $settings['message_text']);
        $this->assertSame('BACK10', $settings['coupon_code']);

        // The threshold is applied to the last successful payment date.
        $this->makeUser('1001', 50);
        $this->makePayment('1001', '1', 'card', 50);
        $this->assertCount(1, WinbackAdminService::getEligibleUsers((int) $settings['inactive_days']));
    }

    // -----------------------------------------------------------------
    // Role gating
    // -----------------------------------------------------------------

    public function test_an_editor_can_read_the_page_but_not_run_the_campaign(): void
    {
        $this->makeUser('1001', 40);

        $this->postingAs(AdminRole::Editor)
            ->get(route('admin.winback.index'))
            ->assertOk();

        $this->postingAs(AdminRole::Editor)
            ->post(route('admin.winback.store'), ['action' => 'start'])
            ->assertForbidden();

        $this->assertDatabaseCount('winback_logs', 0);
    }
}
