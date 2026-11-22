<?php

declare(strict_types=1);

namespace App\Services\Panels;

use App\Models\Bundle;
use App\Models\LocalPlan;
use App\Models\Panel;
use App\Models\PlanPanel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Ordered extra-panel mapping for local plans; the plan's panel_id is primary. */
class PlanPanelService
{
    public function __construct(private readonly PanelNodeService $panels) {}

    /** @return array<int, string> panel id => configured label */
    public function rows(int $planId): array
    {
        return PlanPanel::query()
            ->where('plan_id', $planId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('label', 'panel_id')
            ->map(static fn ($label): string => (string) $label)
            ->all();
    }

    /** @return list<array{panel_id:int,label:string,primary:bool,name:string,is_active:bool}> */
    public function members(int $planId): array
    {
        $plan = LocalPlan::query()->find($planId);
        if ($plan === null) {
            return [];
        }

        $labels = $this->rows($planId);
        $panels = collect($this->panels->listPanels())->keyBy('id');
        $ids = [(int) $plan->panel_id];
        foreach (PlanPanel::query()->where('plan_id', $planId)->orderBy('sort_order')->orderBy('id')->pluck('panel_id') as $id) {
            $id = (int) $id;
            if ($id !== (int) $plan->panel_id && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        $members = [];
        foreach ($ids as $id) {
            $panel = $panels->get($id);
            if ($panel === null) {
                continue;
            }

            $label = trim((string) ($labels[$id] ?? ''));
            $members[] = [
                'panel_id' => $id,
                'label' => $label !== '' ? $label : (string) $panel['name'],
                'primary' => $id === (int) $plan->panel_id,
                'name' => (string) $panel['name'],
                'is_active' => (bool) $panel['is_active'],
            ];
        }

        return $members;
    }

    public function isBundlePlan(int $planId): bool
    {
        $plan = LocalPlan::query()->find($planId);
        if ($plan === null) {
            return false;
        }

        return PlanPanel::query()
            ->where('plan_id', $planId)
            ->where('panel_id', '<>', $plan->panel_id)
            ->exists();
    }

    /** @param list<int|string> $extraPanelIds @param array<int|string, string> $labels */
    public function save(int $planId, array $extraPanelIds, array $labels): ?string
    {
        $plan = LocalPlan::query()->find($planId);
        if ($plan === null) {
            return 'پلن پیدا نشد.';
        }

        $primary = (int) $plan->panel_id;
        $configured = Panel::query()
            ->whereIn('type', array_keys(PanelNodeService::TYPES))
            ->whereIn('id', array_values(array_unique(array_map('intval', $extraPanelIds))))
            ->get(['id', 'is_active'])
            ->keyBy('id');

        $ordered = [];
        foreach ($extraPanelIds as $rawId) {
            $id = (int) $rawId;
            if ($id === $primary || isset($ordered[$id])) {
                continue;
            }
            $panel = $configured->get($id);
            if ($panel === null || ! $panel->is_active) {
                return 'تمام پنل‌های اضافه باید موجود و فعال باشند.';
            }
            $ordered[$id] = true;
        }

        $all = [$primary, ...array_keys($ordered)];

        $saved = DB::transaction(function () use ($planId, $all, $labels): ?string {
            PlanPanel::query()->where('plan_id', $planId)->delete();
            $rows = [];
            foreach ($all as $order => $panelId) {
                $label = mb_substr(trim((string) ($labels[$panelId] ?? '')), 0, 100);
                if ($order === 0 && $label === '' && count($all) === 1) {
                    continue;
                }
                $rows[] = [
                    'plan_id' => $planId,
                    'panel_id' => $panelId,
                    'label' => $label,
                    'sort_order' => $order,
                ];
            }
            if ($rows !== []) {
                PlanPanel::query()->insert($rows);
            }

            return null;
        });

        if ($saved === null && Schema::hasTable('bundles')) {
            Bundle::query()->where('plan_id', $planId)->update(['cache_at' => 0]);
        }
        if ($saved === null) {
            Cache::forget('connectix_bot.seller_plans');
        }

        return $saved;
    }
}
