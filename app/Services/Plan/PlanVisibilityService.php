<?php

declare(strict_types=1);

namespace App\Services\Plan;

use App\Models\PanelSetting;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Persistent customer-catalogue visibility; hidden plans remain valid for existing owners. */
class PlanVisibilityService
{
    private const KEY = 'hidden_plan_ids';

    /** @return list<string> */
    public function ids(): array
    {
        try {
            $raw = PanelSetting::query()->where('setting_key', self::KEY)->value('setting_value');
            $decoded = json_decode((string) ($raw ?? '[]'), true);
            if (! is_array($decoded)) {
                return [];
            }

            return $this->normalize($decoded);
        } catch (Throwable) {
            // Visibility is a presentation preference; a failed read is fail-open.
            return [];
        }
    }

    public function isHidden(string|int $planId): bool
    {
        return in_array((string) $planId, $this->ids(), true);
    }

    /** @param array<int, array<string, mixed>> $plans
     * @return array<int, array<string, mixed>>
     */
    public function filter(array $plans): array
    {
        $hidden = array_fill_keys($this->ids(), true);
        if ($hidden === []) {
            return $plans;
        }

        return array_values(array_filter(
            $plans,
            static fn (array $plan): bool => ! isset($plan['id']) || ! isset($hidden[(string) $plan['id']]),
        ));
    }

    /** @param array<int, mixed> $listed
     * @param  array<int, mixed>  $hidden
     */
    public function saveListed(array $listed, array $hidden): bool
    {
        $listed = $this->normalize($listed);
        if ($listed === []) {
            return false;
        }

        $hidden = array_values(array_intersect($this->normalize($hidden), $listed));
        $keep = array_values(array_diff($this->ids(), $listed));
        $next = array_values(array_unique(array_merge($keep, $hidden)));

        try {
            DB::transaction(static function () use ($next): void {
                PanelSetting::query()->updateOrCreate(
                    ['setting_key' => self::KEY],
                    ['setting_value' => json_encode($next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
                );
            });

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<int, mixed> $ids
     * @return list<string>
     */
    private function normalize(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): string => is_scalar($id) ? trim((string) $id) : '', $ids),
            static fn (string $id): bool => $id !== '' && mb_strlen($id) <= 128,
        )));
    }
}
