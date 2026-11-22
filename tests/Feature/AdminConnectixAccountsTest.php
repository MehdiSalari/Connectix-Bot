<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\ConnectixOwner;
use App\Models\Panel;
use App\Services\Connectix\ConnectixAccountService;
use App\Services\Panels\PanelNodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminConnectixAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'seller-secret-token-never-render';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.telegram.token' => 'test-telegram-token',
            'connectix_bot.connectix.token' => 'legacy-env-token',
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'connectix_bot.connectix.timeout' => 5,
            'connectix_bot.connectix.connect_timeout' => 2,
            'connectix_bot.connectix.verify_tls' => true,
            'connectix_bot.connectix.user_agent' => 'Connectix tests',
        ]);

        Http::preventStrayRequests();
    }

    private function admin(AdminRole $role = AdminRole::Admin): Admin
    {
        return Admin::query()->create([
            'email' => $role->value.'-'.uniqid().'@example.test',
            'password' => 'secret-pass',
            'token' => 'admin-token',
            'chat_id' => '100',
            'role' => $role,
            'permissions' => $role === AdminRole::Editor ? json_encode(['dashboard']) : null,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function seller(array $overrides = []): Panel
    {
        return Panel::query()->create(array_merge([
            'name' => 'Seller',
            'type' => 'connectix',
            'base_url' => config('connectix_bot.connectix.base_url'),
            'secret' => Crypt::encryptString(self::TOKEN),
            'extra' => [],
            'is_active' => true,
            'priority' => 0,
        ], $overrides));
    }

    public function test_create_encrypts_secret_and_never_discloses_it_to_the_view_or_flash(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $this->post(route('admin.connectix-accounts.save'), [
            'name' => 'Primary seller',
            'secret' => self::TOKEN,
            'base_url' => 'https://attacker.example.test/collect-token',
            'priority' => 4,
            'is_active' => 1,
        ])->assertRedirect(route('admin.connectix-accounts.index'));

        $panel = Panel::query()->where('type', 'connectix')->firstOrFail();
        $this->assertNotSame(self::TOKEN, $panel->secret);
        $this->assertSame(self::TOKEN, Crypt::decryptString($panel->secret));
        $this->assertSame(config('connectix_bot.connectix.base_url'), $panel->base_url);
        $this->assertSame(4, (int) $panel->priority);

        $page = $this->get(route('admin.connectix-accounts.index'));
        $page->assertOk()->assertSee('Primary seller')->assertDontSee(self::TOKEN);
        $page->assertDontSee($panel->secret);
        $this->assertSame('legacy-env-token', config('connectix_bot.connectix.token'));
    }

    public function test_update_with_blank_secret_preserves_secret_and_extra_state(): void
    {
        $this->actingAs($this->admin(), 'admin');
        $panel = $this->seller(['extra' => [
            'breaker_open' => true,
            'last_fail_at' => 123,
            'last_fail_code' => 503,
            'recovered_at' => null,
            'custom_marker' => 'keep-me',
        ]]);
        $ciphertext = $panel->secret;

        $this->post(route('admin.connectix-accounts.save'), [
            'id' => $panel->id,
            'name' => 'Renamed seller',
            'secret' => '',
            'priority' => 8,
            'is_active' => 0,
        ])->assertRedirect(route('admin.connectix-accounts.index'));

        $panel->refresh();
        $this->assertSame($ciphertext, $panel->secret);
        $this->assertSame(self::TOKEN, Crypt::decryptString($panel->secret));
        $this->assertSame('Renamed seller', $panel->name);
        $this->assertFalse($panel->is_active);
        $this->assertSame(8, (int) $panel->priority);
        $this->assertSame('keep-me', $panel->extra['custom_marker']);
        $this->assertTrue($panel->extra['breaker_open']);
    }

    public function test_token_rotation_resets_only_the_four_breaker_fields(): void
    {
        $this->actingAs($this->admin(), 'admin');
        $panel = $this->seller(['extra' => [
            'breaker_open' => true,
            'last_fail_at' => 123,
            'last_fail_code' => 503,
            'recovered_at' => 456,
            'custom_marker' => 'preserved',
        ]]);

        $this->post(route('admin.connectix-accounts.save'), [
            'id' => $panel->id,
            'name' => 'Seller',
            'secret' => 'rotated-token',
            'priority' => 0,
            'is_active' => 1,
        ])->assertRedirect();

        $panel->refresh();
        $this->assertSame('rotated-token', Crypt::decryptString($panel->secret));
        $this->assertSame(['custom_marker' => 'preserved'], $panel->extra);
    }

    public function test_accounts_are_ordered_by_priority_then_id_and_active_api_accounts_include_plain_token(): void
    {
        $first = $this->seller(['name' => 'first', 'priority' => 1]);
        $second = $this->seller(['name' => 'second', 'priority' => 0]);
        $third = $this->seller(['name' => 'third', 'priority' => 1, 'is_active' => false]);

        $service = app(ConnectixAccountService::class);
        $this->assertSame([$second->id, $first->id, $third->id], array_column($service->all(), 'id'));

        $active = $service->activeAccounts();
        $this->assertSame([$second->id, $first->id], array_column($active, 'id'));
        $this->assertSame(self::TOKEN, $active[0]['token']);
        $this->assertSame(['id', 'name', 'token', 'priority', 'extra'], array_keys($active[0]));
    }

    public function test_an_unreadable_token_is_skipped_without_disabling_other_active_accounts(): void
    {
        $this->seller(['name' => 'Valid', 'secret' => Crypt::encryptString('valid-token'), 'priority' => 1]);
        $broken = $this->seller(['name' => 'Broken', 'secret' => 'old-plain-token', 'priority' => 0]);

        $active = app(ConnectixAccountService::class)->activeAccounts();

        $this->assertCount(1, $active);
        $this->assertSame('Valid', $active[0]['name']);
        $this->assertNull(app(ConnectixAccountService::class)->tokenForTesting($broken->id));
    }

    public function test_migration_imports_the_legacy_environment_token_once_without_overwriting_it(): void
    {
        config(['connectix_bot.connectix.token' => 'legacy-token-to-import']);
        DB::table('clients')->insert([
            'id' => 'legacy-client-uuid',
            'username' => 'legacy-client',
            'created_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_11_22_000006_add_connectix_account_pool.php');
        $migration->up();
        $migration->up();

        $this->assertSame('legacy-token-to-import', config('connectix_bot.connectix.token'));
        $this->assertSame(1, DB::table('panels')->where('type', 'connectix')->count());

        $panel = Panel::query()->where('type', 'connectix')->firstOrFail();
        $this->assertSame('Legacy Seller Account', $panel->name);
        $this->assertSame('legacy-token-to-import', Crypt::decryptString($panel->secret));
        $this->assertSame(0, (int) $panel->priority);
        $this->assertSame($panel->id, ConnectixOwner::query()->where('client_id', 'legacy-client-uuid')->value('panel_id'));
    }

    public function test_owner_mapping_upserts_by_client_id_and_can_be_read_or_removed_by_panel(): void
    {
        $one = $this->seller(['name' => 'one']);
        $two = $this->seller(['name' => 'two']);
        $service = app(ConnectixAccountService::class);

        $service->rememberOwners(['client-a' => $one->id, 'client-b' => $one->id]);
        $service->rememberOwners(['client-a' => $two->id]);

        $this->assertSame(['client-a' => $two->id, 'client-b' => $one->id], $service->ownerMap(['client-a', 'client-b', 'missing']));
        $this->assertSame(2, ConnectixOwner::query()->count());

        $service->forgetOwnersForPanel($one->id);
        $this->assertSame(['client-a' => $two->id], $service->ownerMap(['client-a', 'client-b']));
    }

    public function test_update_extra_merges_the_persisted_state_for_the_selected_connectix_account_only(): void
    {
        $seller = $this->seller(['extra' => ['breaker_open' => true, 'old' => 1]]);
        $vpn = Panel::query()->create([
            'name' => 'VPN node', 'type' => 'marzban', 'base_url' => 'https://vpn.example.test',
            'secret' => Crypt::encryptString('vpn-secret'), 'extra' => ['keep' => true], 'is_active' => true,
        ]);

        app(ConnectixAccountService::class)->updateExtra($seller->id, ['breaker_open' => false, 'last_fail_code' => 503]);

        $this->assertSame(['breaker_open' => false, 'old' => 1, 'last_fail_code' => 503], $seller->fresh()->extra);
        $this->assertSame(['keep' => true], $vpn->fresh()->extra);
    }

    public function test_delete_refuses_accounts_with_owned_clients_and_succeeds_when_unowned(): void
    {
        $this->actingAs($this->admin(), 'admin');
        $panel = $this->seller();
        app(ConnectixAccountService::class)->rememberOwners(['client-owned' => $panel->id]);

        $this->from(route('admin.connectix-accounts.index'))
            ->post(route('admin.connectix-accounts.delete'), ['id' => $panel->id])
            ->assertRedirect(route('admin.connectix-accounts.index'))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'مالک 1 مشتری') && str_contains($message, 'منتقل'));
        $this->assertNotNull(Panel::query()->find($panel->id));
        $this->assertSame(1, ConnectixOwner::query()->count());

        ConnectixOwner::query()->delete();
        $this->post(route('admin.connectix-accounts.delete'), ['id' => $panel->id])
            ->assertRedirect(route('admin.connectix-accounts.index'))
            ->assertSessionHas('success');
        $this->assertNull(Panel::query()->find($panel->id));
    }

    public function test_validation_rejects_blank_name_missing_token_and_invalid_configured_url_without_flashing_token(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $this->from(route('admin.connectix-accounts.index'))
            ->post(route('admin.connectix-accounts.save'), [
                'name' => ' ',
                'secret' => self::TOKEN,
                'priority' => 0,
            ])
            ->assertRedirect(route('admin.connectix-accounts.index'))
            ->assertSessionHasErrors(['name']);
        $this->assertArrayNotHasKey('secret', session('_old_input', []));

        $this->post(route('admin.connectix-accounts.save'), [
            'name' => 'No token', 'priority' => 0,
        ])->assertSessionHasErrors(['secret']);

        config(['connectix_bot.connectix.base_url' => 'ftp://seller.example.test/api']);
        $this->post(route('admin.connectix-accounts.save'), [
            'name' => 'Bad URL', 'secret' => self::TOKEN, 'priority' => 0,
        ])->assertSessionHas('error');
        $this->assertSame(0, Panel::query()->where('type', 'connectix')->count());
    }

    public function test_only_admin_can_view_mutate_or_test_seller_accounts(): void
    {
        $panel = $this->seller();
        $editor = $this->actingAs($this->admin(AdminRole::Editor), 'admin');
        $editor->get(route('admin.connectix-accounts.index'))->assertForbidden();
        $editor->post(route('admin.connectix-accounts.save'), [
            'name' => 'Denied', 'secret' => 'denied-token', 'priority' => 0,
        ])->assertForbidden();
        $editor->post(route('admin.connectix-accounts.delete'), ['id' => $panel->id])->assertForbidden();
        $editor->post(route('admin.connectix-accounts.test'), ['id' => $panel->id])->assertForbidden();

        auth('admin')->logout();
        $this->get(route('admin.connectix-accounts.index'))->assertRedirect(route('admin.login'));
    }

    public function test_admin_can_test_a_saved_token_through_the_existing_verifier(): void
    {
        $this->actingAs($this->admin(), 'admin');
        $panel = $this->seller();
        Http::fake([
            'seller-api.connectix.vip/externel/v1/seller/balance' => Http::response(['data' => ['seller' => ['id' => 9]]], 200),
        ]);

        $this->post(route('admin.connectix-accounts.test'), ['id' => $panel->id])
            ->assertRedirect(route('admin.connectix-accounts.index'))
            ->assertSessionHas('success', 'اتصال حساب فروشنده موفق بود.');

        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));
    }

    public function test_vpn_panel_management_never_lists_or_mutates_connectix_seller_rows(): void
    {
        $this->actingAs($this->admin(), 'admin');
        $seller = $this->seller();
        $vpn = Panel::query()->create([
            'name' => 'VPN node', 'type' => 'marzban', 'base_url' => 'https://vpn.example.test',
            'secret' => Crypt::encryptString('vpn-secret'), 'is_active' => true,
        ]);

        $service = app(PanelNodeService::class);
        $this->assertSame([$vpn->id], array_column($service->listPanels(), 'id'));
        $this->assertNull($service->getPanel($seller->id));
        $this->assertNull($service->getPanelWithSecret($seller->id));
        $this->assertSame(['ok' => false, 'msg' => 'پنل پیدا نشد.'], $service->deletePanel($seller->id));
        $this->assertNotNull(Panel::query()->find($seller->id));

        $this->post(route('admin.panels.save'), [
            'id' => $seller->id, 'name' => 'Mutated seller', 'type' => 'marzban',
            'base_url' => 'https://changed.example.test', 'username' => 'admin',
            'secret' => '', 'is_active' => true,
        ])->assertRedirect()->assertSessionHas('error');
        $seller->refresh();
        $this->assertSame('connectix', $seller->type);
        $this->assertSame('Seller', $seller->name);
    }
}
