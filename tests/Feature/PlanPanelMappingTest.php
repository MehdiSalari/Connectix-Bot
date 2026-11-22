<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\BundleMember;
use App\Models\LocalPlan;
use App\Models\Panel;
use App\Services\Panels\PanelNodeService;
use App\Services\Panels\PlanPanelService;
use App\Services\Plan\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class PlanPanelMappingTest extends TestCase
{
    use RefreshDatabase;

    private Panel $primary;

    private Panel $secondary;

    private LocalPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->primary = $this->panel('Primary');
        $this->secondary = $this->panel('Secondary');
        $this->plan = LocalPlan::query()->create([
            'name' => 'Gold',
            'price' => 100000,
            'days' => 30,
            'traffic_gb' => 10,
            'devices' => 2,
            'panel_id' => $this->primary->id,
            'group_name' => 'default',
            'is_free' => false,
            'is_active' => true,
        ]);
    }

    public function test_plan_members_keep_primary_first_and_preserve_admin_labels_and_order(): void
    {
        $service = app(PlanPanelService::class);

        $this->assertNull($service->save((int) $this->plan->id, [$this->secondary->id], [
            $this->primary->id => 'Main',
            $this->secondary->id => 'Backup',
        ]));

        $this->assertTrue($service->isBundlePlan((int) $this->plan->id));
        $this->assertNull(app(PlanService::class)->findSellableById('L'.$this->plan->id), 'A mapped multi-panel plan must not be sold as a single-panel plan before BundleService is available.');
        $this->assertSame([
            [
                'panel_id' => (int) $this->primary->id,
                'label' => 'Main',
                'primary' => true,
                'name' => 'Primary',
                'is_active' => true,
            ],
            [
                'panel_id' => (int) $this->secondary->id,
                'label' => 'Backup',
                'primary' => false,
                'name' => 'Secondary',
                'is_active' => true,
            ],
        ], $service->members((int) $this->plan->id));
    }

    public function test_inactive_or_unknown_extra_panels_are_rejected_without_overwriting_the_current_mapping(): void
    {
        $service = app(PlanPanelService::class);
        $service->save((int) $this->plan->id, [$this->secondary->id], []);
        $this->secondary->forceFill(['is_active' => false])->save();

        $error = $service->save((int) $this->plan->id, [$this->secondary->id], []);

        $this->assertSame('تمام پنل‌های اضافه باید موجود و فعال باشند.', $error);
        $this->assertTrue($service->isBundlePlan((int) $this->plan->id));
    }

    public function test_panel_deletion_is_blocked_by_plan_mapping_and_sold_bundle_members(): void
    {
        $mapping = app(PlanPanelService::class);
        $mapping->save((int) $this->plan->id, [$this->secondary->id], []);

        $nodes = app(PanelNodeService::class);
        $this->assertFalse($nodes->deletePanel((int) $this->secondary->id)['ok']);

        $mapping->save((int) $this->plan->id, [], []);
        $bundle = Bundle::query()->create([
            'token' => str_repeat('a', 32),
            'username' => 'bundle-user',
            'chat_id' => '555',
            'plan_id' => $this->plan->id,
            'primary_panel_id' => $this->primary->id,
            'plan_title' => '(2x) 10GB-30D Gold',
            'total_bytes' => 10737418240,
            'expire_ts' => time() + 86400,
            'devices' => 2,
            'status' => 'active',
        ]);
        BundleMember::query()->create([
            'bundle_id' => $bundle->id,
            'panel_id' => $this->secondary->id,
            'remote_key' => 'remote-user',
            'state' => 'ok',
        ]);

        $this->assertFalse($nodes->deletePanel((int) $this->secondary->id)['ok']);
        $this->assertDatabaseHas('panels', ['id' => $this->secondary->id]);
    }

    public function test_migration_rollback_refuses_to_drop_saved_plan_mapping(): void
    {
        app(PlanPanelService::class)->save((int) $this->plan->id, [$this->secondary->id], []);
        $migration = require database_path('migrations/2026_11_22_000009_create_bundle_tables.php');

        try {
            $migration->down();
            $this->fail('Rollback must preserve administrator-configured multi-panel mappings.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('plan_panels', $exception->getMessage());
        }

        $this->assertDatabaseHas('plan_panels', ['plan_id' => $this->plan->id, 'panel_id' => $this->secondary->id]);
    }

    private function panel(string $name): Panel
    {
        return Panel::query()->create([
            'name' => $name,
            'type' => 'marzban',
            'base_url' => 'https://'.strtolower($name).'.example',
            'username' => 'admin',
            'secret' => Crypt::encryptString('panel-secret'),
            'extra' => ['proxies_json' => '{"vless":{}}', 'inbounds_json' => '{}'],
            'is_active' => true,
        ]);
    }
}
