<?php

declare(strict_types=1);

namespace App\Services\Connectix;

use App\Exceptions\ConnectixApiException;
use App\Models\CustomPlanPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Creates or reuses Connectix seller plans for custom GB/day purchases. */
class ConnectixPlanBuilder
{
    private const PLACEHOLDER_PRICE = 120;

    public function __construct(private readonly ConnectixService $connectix) {}

    /**
     * @return array{status: 'ready', plan: array<string, mixed>}|array{status: 'manual_review', reason: string}|array{status: 'manual', reason: string}|array{status: 'in_progress', reason: string}
     */
    public function create(string $tier, float $gb, int $days, int $devices): array
    {
        $tier = $tier === 'Economic' ? 'Economic' : 'default';
        $devices = max(1, $devices);
        $traffic = ceil($gb * 100) / 100;
        $key = hash('sha256', implode('|', [$tier, number_format($traffic, 2, '.', ''), $days, $devices]));

        $claim = DB::transaction(function () use ($key, $tier, $traffic, $days, $devices): array {
            CustomPlanPlan::query()->insertOrIgnore([
                'request_key' => $key,
                'tier' => $tier,
                'traffic_gb' => $traffic,
                'days' => $days,
                'devices' => $devices,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = CustomPlanPlan::query()->where('request_key', $key)->lockForUpdate()->firstOrFail();
            if ($row->status === 'ready' && filled($row->seller_plan_id)) {
                return ['status' => 'ready', 'row' => $row->toArray()];
            }
            if ($row->status === 'manual_review') {
                return ['status' => 'manual_review', 'reason' => (string) $row->last_error];
            }
            if ($row->status === 'creating') {
                if ($row->updated_at !== null && $row->updated_at->lt(now()->subMinutes(5))) {
                    $row->forceFill([
                        'status' => 'manual_review',
                        'last_error' => 'The builder worker stopped while a seller-plan write may have been in flight.',
                    ])->save();

                    return ['status' => 'manual_review', 'reason' => (string) $row->last_error];
                }

                return ['status' => 'in_progress', 'reason' => 'A matching seller plan is already being prepared.'];
            }

            $row->forceFill(['status' => 'creating', 'last_error' => null])->save();

            return ['status' => 'claimed', 'row_id' => (int) $row->id];
        });

        if ($claim['status'] === 'ready') {
            return ['status' => 'ready', 'plan' => $this->planFromRegistry($claim['row'])];
        }
        if ($claim['status'] !== 'claimed') {
            return $claim;
        }

        $rowId = (int) $claim['row_id'];

        try {
            $catalogue = $this->connectix->getSellerPlansPayload();
        } catch (\Throwable $exception) {
            return $this->manualReview($rowId, 'Seller plan catalogue could not be read: '.$exception->getMessage());
        }

        $sellerPanelId = (int) ($catalogue['_panel_id'] ?? 0);
        if ($sellerPanelId <= 0) {
            return $this->manualReview($rowId, 'The seller account that supplied the plan metadata could not be identified.');
        }

        $groups = (array) ($catalogue['groups'] ?? []);
        $groupId = null;
        foreach ($groups as $group) {
            if (strcasecmp((string) ($group['name'] ?? ''), $tier) === 0) {
                $groupId = (int) ($group['id'] ?? 0);
                break;
            }
        }
        if (! $groupId) {
            return $this->manual($rowId, "The seller does not expose the required '{$tier}' plan group.");
        }

        $periods = array_values(array_filter((array) ($catalogue['periods'] ?? []), 'is_array'));
        usort($periods, fn (array $a, array $b): int => $this->periodDays($a) <=> $this->periodDays($b));
        if ($periods === []) {
            return $this->manual($rowId, 'The seller API returned no selectable credit periods.');
        }

        foreach ($periods as $period) {
            if ($this->periodDays($period) < $days) {
                continue;
            }
            $maxTraffic = (float) ($period['max_traffic_amount'] ?? 0);
            if ($maxTraffic > 0 && $traffic > $maxTraffic + 1e-9) {
                continue;
            }

            $existing = $this->findExactExisting($catalogue, $tier, $period, $traffic, $devices);
            if ($existing !== null) {
                return $this->ready($rowId, $sellerPanelId, (string) $existing['id'], (string) ($existing['title'] ?? ''), false);
            }

            $body = [
                'credit_time_id' => (int) ($period['id'] ?? 0),
                'count_of_devices' => $devices,
                'traffic_amount' => (float) $traffic,
                'is_unlimited' => false,
                'group_id' => $groupId,
                'include_gift_days' => (int) ($period['gift_days'] ?? 0) > 0,
            ];

            if ($body['credit_time_id'] <= 0) {
                continue;
            }

            try {
                $quote = $this->connectix->checkSellerPlanPrice($body, $sellerPanelId);
            } catch (ConnectixApiException $exception) {
                if ($exception->statusCode() === 422) {
                    continue;
                }
                if ($this->isDefiniteRejection($exception)) {
                    continue;
                }

                return $this->manualReview($rowId, 'Seller plan price-check outcome is uncertain: '.$exception->getMessage());
            }

            if (! isset($quote['price'])) {
                continue;
            }

            $storeBody = $body + [
                'net_profit' => self::PLACEHOLDER_PRICE,
                'sell_price' => self::PLACEHOLDER_PRICE,
                'seller_persian_title' => '',
                'seller_english_title' => '',
            ];

            try {
                $stored = $this->connectix->storeSellerPlan($storeBody, $sellerPanelId);
            } catch (ConnectixApiException $exception) {
                if ($this->isDefiniteRejection($exception)) {
                    continue;
                }

                // A GET may reconcile an uncertain POST, but no second store
                // request is ever sent after an ambiguous outcome.
                try {
                    $fresh = $this->connectix->getSellerPlansPayload($sellerPanelId);
                    $existing = $this->findExactExisting($fresh, $tier, $period, $traffic, $devices);
                } catch (\Throwable) {
                    $existing = null;
                }
                if ($existing !== null) {
                    return $this->ready($rowId, $sellerPanelId, (string) $existing['id'], (string) ($existing['title'] ?? ''), false);
                }

                return $this->manualReview($rowId, 'Seller plan creation may have succeeded but the response was ambiguous; automatic retry is disabled.');
            }

            $planId = trim((string) ($stored['plan']['id'] ?? ''));
            if ($planId === '') {
                // A 200 without a plan id is not proof that no plan was made.
                try {
                    $fresh = $this->connectix->getSellerPlansPayload($sellerPanelId);
                    $existing = $this->findExactExisting($fresh, $tier, $period, $traffic, $devices);
                } catch (\Throwable) {
                    $existing = null;
                }
                if ($existing !== null) {
                    return $this->ready($rowId, $sellerPanelId, (string) $existing['id'], (string) ($existing['title'] ?? ''), false);
                }

                return $this->manualReview($rowId, 'Seller plan store returned no plan id; automatic retry is disabled.');
            }

            return $this->ready(
                $rowId,
                $sellerPanelId,
                $planId,
                (string) ($stored['plan']['title'] ?? $quote['title'] ?? 'Custom'),
                true,
            );
        }

        return $this->manual($rowId, 'No Connectix period can satisfy the requested volume and duration.');
    }

    /** @param array<string, mixed> $catalogue @param array<string, mixed> $period @return array<string, mixed>|null */
    private function findExactExisting(array $catalogue, string $tier, array $period, float $traffic, int $devices): ?array
    {
        foreach ((array) ($catalogue['seller_plan_group'] ?? []) as $group) {
            foreach ((array) ($group['seller_plans'] ?? []) as $plan) {
                if (! is_array($plan) || ! empty($plan['is_local']) || ! empty($plan['is_manual']) || ! empty($plan['is_archived'])
                    || ($plan['type'] ?? '') !== 'Premium'
                    || (string) ($plan['group_name'] ?? '') !== $tier
                    || (int) ($plan['count_of_devices'] ?? 0) !== $devices
                    || abs((float) ($plan['traffic_amount'] ?? -1) - $traffic) > 0.001
                    || (int) ($plan['period'] ?? 0) !== (int) ($period['period'] ?? 0)
                    || strcasecmp((string) ($plan['period_unit'] ?? ''), (string) ($period['period_unit'] ?? '')) !== 0) {
                    continue;
                }

                return $plan;
            }
        }

        return null;
    }

    private function periodDays(array $period): int
    {
        if (isset($period['days_count'])) {
            return (int) $period['days_count'];
        }

        $count = (int) ($period['period'] ?? 0);
        $unit = strtolower((string) ($period['period_unit'] ?? ''));

        return match (true) {
            str_contains($unit, 'day') => $count,
            str_contains($unit, 'week') => $count * 7,
            str_contains($unit, 'year') => $count * 365,
            default => $count * 30,
        };
    }

    private function ready(int $rowId, int $sellerPanelId, string $planId, string $title, bool $created): array
    {
        $row = CustomPlanPlan::query()->findOrFail($rowId);
        $row->forceFill([
            'seller_panel_id' => $sellerPanelId,
            'seller_plan_id' => $planId,
            'plan_title' => $title,
            'created_by_builder' => $created,
            'status' => 'ready',
            'last_error' => null,
        ])->save();

        return ['status' => 'ready', 'plan' => $this->planFromRegistry($row->fresh()->toArray())];
    }

    private function manual(int $rowId, string $reason): array
    {
        CustomPlanPlan::query()->whereKey($rowId)->update(['status' => 'retryable_failed', 'last_error' => $reason, 'updated_at' => now()]);

        return ['status' => 'manual', 'reason' => $reason];
    }

    private function manualReview(int $rowId, string $reason): array
    {
        CustomPlanPlan::query()->whereKey($rowId)->update(['status' => 'manual_review', 'last_error' => $reason, 'updated_at' => now()]);
        Log::critical('Custom seller-plan creation paused for manual review.', ['registry_id' => $rowId, 'reason' => $reason]);

        return ['status' => 'manual_review', 'reason' => $reason];
    }

    private function isDefiniteRejection(ConnectixApiException $exception): bool
    {
        $status = $exception->statusCode();

        return $status !== null && $status >= 400 && $status < 500 && ! in_array($status, [408, 409, 425], true);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function planFromRegistry(array $row): array
    {
        return [
            'id' => (string) $row['seller_plan_id'],
            'title' => (string) ($row['plan_title'] ?? 'Custom'),
            'name' => (string) ($row['plan_title'] ?? 'Custom'),
            'type' => 'Premium',
            'sell_price' => self::PLACEHOLDER_PRICE,
            'count_of_devices' => (int) $row['devices'],
            'group_name' => (string) $row['tier'],
            'is_displayed_in_robot' => false,
            'is_cx_custom' => (bool) $row['created_by_builder'],
            '_panel_id' => (int) $row['seller_panel_id'],
        ];
    }
}
