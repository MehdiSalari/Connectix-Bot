<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\Payment;
use App\Services\Connectix\ConnectixPlanBuilder;
use App\Services\Plan\PlanService;
use App\Services\Shop\CustomPlanConfigService;

/** Resolves a custom request to a matching or builder-created Connectix plan. */
class CustomPlanProvisioningService
{
    public function __construct(
        private readonly CustomPlanConfigService $settings,
        private readonly PlanService $plans,
        private readonly ConnectixPlanBuilder $builder,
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
        if ($panelId > 0) {
            return ['status' => 'manual', 'reason' => 'The selected local VPN panel has no Laravel account-provisioning driver yet; manual delivery is required.'];
        }

        $tolerance = max(0, (int) $settings['match_tolerance']) / 100;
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
}
