<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\LocalPlan;
use App\Models\Panel;
use App\Models\Payment;
use App\Services\Connectix\ConnectixPlanBuilder;
use App\Services\Panels\PanelNodeService;
use App\Services\Plan\PlanService;
use App\Services\Shop\CustomPlanConfigService;
use Illuminate\Support\Facades\DB;

/** Resolves a custom request to a matching or newly-created local/Connectix plan. */
class CustomPlanProvisioningService
{
    public function __construct(
        private readonly CustomPlanConfigService $settings,
        private readonly PlanService $plans,
        private readonly ConnectixPlanBuilder $builder,
        private readonly PanelNodeService $panels,
    ) {}

    /** @return array{status: 'ready', plan: array<string, mixed>}|array{status: 'manual'|'manual_review'|'in_progress', reason: string} */
    public function resolve(Payment $payment): array
    {
        $settings = $this->settings->all();
        $tier = (string) ($payment->custom_group ?? 'default') === 'Economic' ? 'Economic' : 'default';
        $gb = (float) $payment->custom_gb;
        $days = (int) $payment->custom_days;
        $devices = max(1, (int) $settings['default_devices']);

        if ($gb <= 0 || $days <= 0) {
            return ['status' => 'manual', 'reason' => 'Custom plan volume or duration is missing.'];
        }

        if (empty($settings['auto_provision'])) {
            return ['status' => 'manual', 'reason' => 'Automatic custom-plan provisioning is disabled.'];
        }

        $panelId = (int) ($tier === 'Economic' ? $settings['auto_create_panel_eco'] : $settings['auto_create_panel']);
        if ($panelId === 0) {
            return ['status' => 'manual', 'reason' => 'No automatic panel is selected for this custom-plan tier.'];
        }
        $tolerance = max(0, (int) $settings['match_tolerance']) / 100;
        if ($panelId > 0) {
            return $this->resolveLocalPlan($panelId, $tier, $gb, $days, $devices, $tolerance);
        }

        $best = null;
        $bestScore = null;

        foreach ($this->plans->allPlans() as $plan) {
            if (($plan['type'] ?? '') !== 'Premium'
                || ! empty($plan['is_local'])
                || ! empty($plan['is_manual'])
                || ! empty($plan['is_archived'])
                || $this->plans->groupNameFor($plan) !== $tier) {
                continue;
            }

            $info = $this->plans->parsePlanTitle((string) ($plan['title'] ?? ''));
            $planGb = $info['traffic_gb'] ?? null;
            $planDays = $info['period_days'] ?? null;
            if (! is_numeric($planGb) || ! is_numeric($planDays)
                || ! empty($info['is_free']) || ! empty($info['is_unlimited'])
                || (int) ($info['devices'] ?? 0) !== $devices
                || (float) $planGb + 1e-9 < $gb || (int) $planDays < $days) {
                continue;
            }

            $gbSurplus = ($planGb - $gb) / $gb;
            $daySurplus = ($planDays - $days) / $days;
            if ($gbSurplus > $tolerance + 1e-9 || $daySurplus > $tolerance + 1e-9) {
                continue;
            }

            $score = $gbSurplus + $daySurplus;
            if ($bestScore === null || $score < $bestScore) {
                $best = $plan;
                $bestScore = $score;
            }
        }

        if ($best !== null) {
            $best['_pin_seller'] = true;

            return ['status' => 'ready', 'plan' => $best];
        }

        $built = $this->builder->create($tier, $gb, $days, $devices);

        return match ($built['status']) {
            'ready' => ['status' => 'ready', 'plan' => $built['plan'] + ['_pin_seller' => true]],
            'manual_review' => ['status' => 'manual_review', 'reason' => $built['reason']],
            'in_progress' => ['status' => 'in_progress', 'reason' => $built['reason']],
            default => ['status' => 'manual', 'reason' => $built['reason']],
        };
    }

    /** Resolve or create a hidden local-panel plan, matching v8's positive panel-id path. */
    private function resolveLocalPlan(int $panelId, string $tier, float $gb, int $days, int $devices, float $tolerance): array
    {
        $panel = Panel::query()->whereKey($panelId)->where('is_active', true)->first();
        if ($panel === null || ! in_array($panel->type, array_keys(PanelNodeService::TYPES), true)) {
            return ['status' => 'manual', 'reason' => 'The selected local panel is missing or inactive.'];
        }

        $candidates = LocalPlan::query()
            ->where('panel_id', $panelId)
            ->where('group_name', $tier)
            ->where('is_active', true)
            ->where('is_free', false)
            ->where('devices', $devices)
            ->where('traffic_gb', '>=', $gb)
            ->where('days', '>=', $days)
            ->get();

        $best = null;
        $bestScore = null;
        foreach ($candidates as $candidate) {
            $gbSurplus = ((float) $candidate->traffic_gb - $gb) / $gb;
            $daySurplus = ((int) $candidate->days - $days) / $days;
            if ($gbSurplus > $tolerance + 1e-9 || $daySurplus > $tolerance + 1e-9) {
                continue;
            }

            $score = $gbSurplus + $daySurplus;
            if ($bestScore === null || $score < $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        if ($best === null) {
            $best = DB::transaction(function () use ($panelId, $tier, $gb, $days, $devices): LocalPlan {
                // Serialise identical custom-plan creation per panel.
                Panel::query()->whereKey($panelId)->lockForUpdate()->firstOrFail();

                $existing = LocalPlan::query()
                    ->where('panel_id', $panelId)
                    ->where('group_name', $tier)
                    ->where('days', $days)
                    ->where('devices', $devices)
                    ->where('is_custom', true)
                    ->where('traffic_gb', $gb)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }

                return LocalPlan::query()->create([
                    'name' => 'Custom',
                    'price' => $this->settings->priceFor($gb, $days, $tier),
                    'days' => $days,
                    'traffic_gb' => $gb,
                    'devices' => $devices,
                    'panel_id' => $panelId,
                    'group_name' => $tier,
                    'is_free' => false,
                    'is_active' => true,
                    'sort_order' => 9999,
                    'is_custom' => true,
                    'created_at' => now(),
                ]);
            });
        }

        return ['status' => 'ready', 'plan' => [
            'id' => 'L'.(int) $best->id,
            'title' => $this->panels->planTitle($best),
            'name' => $best->name,
            'type' => 'Premium',
            'sell_price' => (int) $best->price,
            'count_of_devices' => (int) $best->devices,
            'group_name' => $tier,
            'is_local' => true,
            'panel_id' => $panelId,
        ]];
    }
}
