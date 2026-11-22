<?php

declare(strict_types=1);

namespace App\Services\Connectix;

use App\Models\ConnectixOwner;
use App\Models\Panel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Persistence and admin-safe presentation for Connectix seller accounts. */
class ConnectixAccountService
{
    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        return Panel::query()
            ->where('type', 'connectix')
            ->withCount(['connectixOwners as owner_count'])
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->map(fn (Panel $panel): array => $this->present($panel))
            ->all();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $panel = Panel::query()->where('type', 'connectix')->withCount(['connectixOwners as owner_count'])->find($id);

        return $panel === null ? null : $this->present($panel);
    }

    /**
     * Active seller credentials for the API router. This is the only method
     * that returns plaintext tokens; callers must keep the result in memory.
     *
     * @return array<int, array{id: int, name: string, token: string, priority: int, extra: array<string, mixed>}>
     */
    public function activeAccounts(): array
    {
        return Panel::query()
            ->where('type', 'connectix')
            ->where('is_active', true)
            ->whereNotNull('secret')
            ->where('secret', '!=', '')
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->map(function (Panel $panel): ?array {
                try {
                    $token = Crypt::decryptString((string) $panel->secret);
                } catch (\Throwable $e) {
                    // One corrupt/rotated secret must not take every other
                    // seller account out of the failover pool.
                    Log::warning('A Connectix seller account has an unreadable encrypted token.', [
                        'panel_id' => $panel->id,
                        'error' => $e->getMessage(),
                    ]);

                    return null;
                }

                if (trim($token) === '') {
                    return null;
                }

                return [
                    'id' => (int) $panel->id,
                    'name' => (string) $panel->name,
                    'token' => $token,
                    'priority' => (int) ($panel->priority ?? 0),
                    'extra' => is_array($panel->extra) ? $panel->extra : [],
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /** Merge per-account API state under a row lock, preserving unrelated settings. */
    public function updateExtra(int $id, array $extra): void
    {
        DB::transaction(function () use ($id, $extra): void {
            $panel = Panel::query()
                ->where('type', 'connectix')
                ->lockForUpdate()
                ->findOrFail($id);
            $panel->extra = array_merge(is_array($panel->extra) ? $panel->extra : [], $extra);
            $panel->save();
        });
    }

    /** @param array<int, string> $clientIds @return array<string, int> */
    public function ownerMap(array $clientIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $clientIds), fn (string $id): bool => $id !== '')));
        if ($ids === []) {
            return [];
        }

        return ConnectixOwner::query()
            ->whereIn('client_id', $ids)
            ->pluck('panel_id', 'client_id')
            ->map(fn ($panelId): int => (int) $panelId)
            ->all();
    }

    /** @param array<string, int|string> $owners client_id => seller panel id */
    public function rememberOwners(array $owners): void
    {
        $rows = [];
        foreach ($owners as $clientId => $panelId) {
            $clientId = trim((string) $clientId);
            $panelId = (int) $panelId;
            if ($clientId === '' || $panelId < 1) {
                continue;
            }
            $rows[] = [
                'client_id' => $clientId,
                'panel_id' => $panelId,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($rows === []) {
            return;
        }

        DB::transaction(function () use ($rows): void {
            $panelIds = array_values(array_unique(array_column($rows, 'panel_id')));
            $found = Panel::query()
                ->where('type', 'connectix')
                ->whereIn('id', $panelIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if (count($found) !== count($panelIds)) {
                throw new \InvalidArgumentException('Owner mapping references an unknown Connectix seller account.');
            }

            ConnectixOwner::query()->upsert($rows, ['client_id'], ['panel_id', 'updated_at']);
        });
    }

    public function forgetOwnersForPanel(int $id): void
    {
        ConnectixOwner::query()->where('panel_id', $id)->delete();
    }

    public function forgetOwner(string $clientId): void
    {
        ConnectixOwner::query()->where('client_id', $clientId)->delete();
    }

    public function tokenForTesting(int $id): ?string
    {
        $secret = Panel::query()->where('type', 'connectix')->whereKey($id)->value('secret');

        if (! filled($secret)) {
            return null;
        }

        try {
            return Crypt::decryptString((string) $secret);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Save a validated account. A blank secret on update preserves the
     * encrypted value already stored in panels.secret.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(?int $id, array $data): ?string
    {
        $panel = $id === null
            ? new Panel
            : Panel::query()->where('type', 'connectix')->find($id);

        if ($panel === null) {
            return 'حساب فروشنده پیدا نشد.';
        }

        $secret = trim((string) ($data['secret'] ?? ''));
        if ($secret === '' && ($id === null || blank($panel->secret))) {
            return 'توکن حساب فروشنده الزامی است.';
        }

        $baseUrl = rtrim(trim((string) config('connectix_bot.connectix.base_url')), '/');
        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        if (! filter_var($baseUrl, FILTER_VALIDATE_URL) || ! in_array($scheme, ['http', 'https'], true)) {
            return 'آدرس رسمی Seller API در تنظیمات برنامه معتبر نیست.';
        }

        $secretChanged = false;
        if ($secret !== '' && $panel->exists) {
            try {
                $secretChanged = ! hash_equals(Crypt::decryptString((string) $panel->secret), $secret);
            } catch (\Throwable) {
                $secretChanged = true;
            }
        }

        $extra = is_array($panel->extra) ? $panel->extra : [];
        if ($secretChanged) {
            foreach (['breaker_open', 'last_fail_at', 'last_fail_code', 'recovered_at'] as $breakerKey) {
                unset($extra[$breakerKey]);
            }
        }

        $panel->fill([
            'name' => trim((string) $data['name']),
            'type' => 'connectix',
            'base_url' => $baseUrl,
            'username' => null,
            'secret' => $secret !== '' ? Crypt::encryptString($secret) : $panel->secret,
            'extra' => $extra,
            'is_active' => (bool) ($data['is_active'] ?? false),
            'priority' => (int) ($data['priority'] ?? 0),
        ])->save();

        Cache::forget('connectix_bot.seller_plans');

        return null;
    }

    /**
     * Delete only when no client is pinned to this seller account.
     * Locking the seller row serializes this check with cooperating owner-map
     * writers, while the schema deliberately has no cascading foreign key.
     */
    public function delete(int $id): array
    {
        return DB::transaction(function () use ($id): array {
            $panel = Panel::query()
                ->where('type', 'connectix')
                ->lockForUpdate()
                ->find($id);

            if ($panel === null) {
                return ['ok' => false, 'msg' => 'حساب فروشنده پیدا نشد.'];
            }

            $owners = ConnectixOwner::query()->where('panel_id', $id)->count();
            if ($owners > 0) {
                return [
                    'ok' => false,
                    'msg' => "این حساب مالک {$owners} مشتری است؛ ابتدا مالکیت مشتری‌ها را به حساب دیگری منتقل کنید.",
                ];
            }

            $panel->delete();
            Cache::forget('connectix_bot.seller_plans');

            return ['ok' => true, 'msg' => 'حساب فروشنده حذف شد.'];
        });
    }

    public function hasLegacyFallback(): bool
    {
        return trim((string) config('connectix_bot.connectix.token', '')) !== '';
    }

    /** @return array<string, mixed> */
    private function present(Panel $panel): array
    {
        return [
            'id' => (int) $panel->id,
            'name' => (string) $panel->name,
            'base_url' => (string) $panel->base_url,
            'is_active' => (bool) $panel->is_active,
            'priority' => (int) ($panel->priority ?? 0),
            'has_secret' => filled($panel->secret),
            'owner_count' => (int) ($panel->owner_count ?? 0),
            'breaker_open' => ! empty($panel->extra['breaker_open']),
            'last_fail_at' => $panel->extra['last_fail_at'] ?? null,
            'last_fail_code' => $panel->extra['last_fail_code'] ?? null,
        ];
    }
}
