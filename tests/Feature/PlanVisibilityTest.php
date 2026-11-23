<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PanelSetting;
use App\Services\Plan\PlanService;
use App\Services\Plan\PlanVisibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PlanVisibilityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function plan(string $id, string $group = 'default'): array
    {
        return [
            'id' => $id,
            'title' => '(1x) 30GB-1M '.$id,
            'type' => 'Premium',
            'is_displayed_in_robot' => true,
            'group_name' => $group,
            'count_of_devices' => 1,
            'sell_price' => 100000,
        ];
    }

    private function cachePlans(array $plans): void
    {
        Cache::put('connectix_bot.seller_plans', [
            'groups' => [['name' => 'default'], ['name' => 'Economic']],
            'seller_plan_group' => [[
                'group_name' => 'default',
                'seller_plans' => $plans,
            ]],
        ], now()->addMinutes(5));
    }

    public function test_hidden_plans_leave_customer_catalogues_but_remain_available_for_existing_renewals(): void
    {
        $visible = $this->plan('visible-plan');
        $hidden = $this->plan('hidden-plan');
        $this->cachePlans([$visible, $hidden]);
        PanelSetting::query()->create([
            'setting_key' => 'hidden_plan_ids',
            'setting_value' => json_encode(['hidden-plan']),
        ]);

        $plans = app(PlanService::class);

        $this->assertSame(['visible-plan'], array_column($plans->plansForGroup('default'), 'id'));
        $this->assertSame(['default'], array_column($plans->availableGroups(), 'name'));
        $this->assertSame('hidden-plan', $plans->findByTitle($hidden['title'])['id'] ?? null);
        $this->assertSame('hidden-plan', $plans->findSellableById('hidden-plan')['id'] ?? null);
    }

    public function test_hiding_every_plan_removes_the_group_but_preserves_hidden_ids_not_in_current_panel_response(): void
    {
        $this->cachePlans([$this->plan('plan-a')]);
        $service = app(PlanVisibilityService::class);
        $this->assertTrue($service->saveListed(['plan-a', 'offline-plan'], ['plan-a', 'offline-plan']));

        $this->assertSame(['plan-a', 'offline-plan'], $service->ids());
        $this->assertSame([], app(PlanService::class)->availableGroups());

        $this->assertTrue($service->saveListed(['plan-a'], []));
        $this->assertSame(['offline-plan'], $service->ids());
    }

    public function test_an_empty_or_unavailable_plan_list_cannot_clear_visibility_settings(): void
    {
        PanelSetting::query()->create([
            'setting_key' => 'hidden_plan_ids',
            'setting_value' => json_encode(['hidden-plan']),
        ]);

        $this->assertFalse(app(PlanVisibilityService::class)->saveListed([], []));
        $this->assertSame(['hidden-plan'], app(PlanVisibilityService::class)->ids());
    }
}
