<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\Bundle;
use App\Models\Panel;
use App\Services\Panels\BundleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Mockery;
use Tests\TestCase;

class AdminBundlesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_bundle_page_exposes_manual_review_and_payment_recovery_reference(): void
    {
        $admin = Admin::query()->create([
            'email' => 'bundle-admin@example.test',
            'password' => bcrypt('test-password'),
            'token' => 'bundle-admin-token',
            'chat_id' => '100',
            'role' => AdminRole::Admin,
        ]);
        $this->actingAs($admin, 'admin');
        $panel = Panel::query()->create([
            'name' => 'Primary', 'type' => 'marzban', 'base_url' => 'https://primary.example',
            'username' => 'admin', 'secret' => Crypt::encryptString('panel-secret'), 'is_active' => true,
        ]);
        $bundle = Bundle::query()->create([
            'token' => str_repeat('e', 32), 'username' => 'bundle-user', 'chat_id' => '555',
            'plan_id' => 1, 'primary_panel_id' => $panel->id, 'payment_id' => 789,
            'plan_title' => 'Gold', 'total_bytes' => 1000, 'expire_ts' => 0, 'devices' => 2,
            'status' => 'manual_review',
        ]);
        $bundle->members()->create([
            'panel_id' => $panel->id, 'remote_key' => 'remote-user', 'state' => 'manual_review',
            'pending_operation' => 'create', 'operation_error' => 'timeout after create request',
        ]);

        $this->get(route('admin.bundles.index', ['q' => 'BN'.$bundle->id]))
            ->assertOk()
            ->assertSee('BN'.$bundle->id)
            ->assertSee('789')
            ->assertSee('manual_review')
            ->assertSee('timeout after create request');
    }

    public function test_admin_can_request_a_guarded_member_add_action(): void
    {
        $admin = Admin::query()->create([
            'email' => 'bundle-operator@example.test',
            'password' => bcrypt('test-password'),
            'token' => 'bundle-operator-token',
            'chat_id' => '101',
            'role' => AdminRole::Admin,
        ]);
        $this->actingAs($admin, 'admin');
        $service = Mockery::mock(BundleService::class);
        $service->shouldReceive('addMember')->once()->with('BN12', 44)->andReturn(['ok' => true, 'member_id' => 5]);
        $this->app->instance(BundleService::class, $service);

        $this->post(route('admin.bundles.members.add', 12), ['panel_id' => 44])
            ->assertRedirect()
            ->assertSessionHas('status', 'پنل به Bundle اضافه شد.');
    }
}
