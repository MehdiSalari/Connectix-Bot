<?php

declare(strict_types=1);

namespace App\Services\Panels;

use App\Models\Client;
use App\Models\LocalPlan;
use App\Models\Panel;
use App\Services\Panels\Drivers\PanelDriverException;
use Carbon\Carbon;

/** Connectix-shaped account adapter for single-panel local plans and clients. */
class LocalPanelAccountService
{
    private readonly PlanPanelService $planPanels;

    private readonly BundleService $bundles;

    public function __construct(
        private readonly PanelNodeService $panels,
        ?PlanPanelService $planPanels = null,
        ?BundleService $bundles = null,
    ) {
        $this->planPanels = $planPanels ?? new PlanPanelService($panels);
        $this->bundles = $bundles ?? new BundleService($panels, $this->planPanels);
    }

    /** @return array<int, array<string, mixed>> */
    public function sellablePlans(): array
    {
        return $this->plans(includeCustom: false);
    }

    /** @return array<int, array<string, mixed>> */
    public function allPlans(): array
    {
        return $this->plans(includeCustom: true);
    }

    /** @return array<int, array<string, mixed>> */
    private function plans(bool $includeCustom): array
    {
        $plans = [];

        foreach ($this->panels->listPlans() as $plan) {
            if (! $plan['is_active'] || ! $plan['panel_active'] || (! $includeCustom && ! empty($plan['is_custom']))) {
                continue;
            }

            if ($this->planPanels->isBundlePlan((int) $plan['id'])) {
                $members = $this->planPanels->members((int) $plan['id']);
                if (count($members) < 2 || collect($members)->contains(static fn (array $member): bool => ! $member['is_active'])) {
                    continue;
                }
            }

            $title = $this->panels->planTitle($plan);
            $plans[] = [
                'id' => 'L'.(int) $plan['id'],
                'title' => $title,
                'name' => $title,
                'type' => $plan['is_free'] ? 'Free' : 'Premium',
                'is_displayed_in_robot' => true,
                'sell_price' => (int) $plan['price'],
                'count_of_devices' => (int) $plan['devices'],
                'group_name' => (string) $plan['group_name'],
                'group_name_translations' => ['en' => (string) $plan['group_name']],
                'gift_days' => 0,
                'is_local' => true,
                'panel_id' => (int) $plan['panel_id'],
                '_local_plan_id' => (int) $plan['id'],
            ];
        }

        return $plans;
    }

    /** @return array{client_id: string} */
    public function create(string $planId, string|int $chatId = '', ?int $paymentId = null, ?string $reservedUsername = null): array
    {
        $plan = $this->resolvePlan($planId);

        if ($plan === null || ! $plan->is_active) {
            throw new PanelDriverException('پلن محلی پیدا نشد یا غیرفعال است.', 404);
        }
        if ($this->planPanels->isBundlePlan((int) $plan->id)) {
            return $this->bundles->create($planId, $chatId, $paymentId);
        }

        $panel = Panel::query()->find((int) $plan->panel_id);
        if ($panel === null || ! $panel->is_active) {
            throw new PanelDriverException('پنل محلی این پلن غیرفعال یا حذف شده است.', 409);
        }

        $username = $reservedUsername ?? $this->newUsername();
        if (! preg_match('/^[A-Za-z0-9_-]{1,80}$/', $username)) {
            throw new PanelDriverException('نام کاربری رزروشده معتبر نیست.', 422);
        }
        $driver = $this->panels->accountDriver((int) $panel->id);
        try {
            $remote = $driver->create(
                $username,
                (int) $plan->days,
                (float) $plan->traffic_gb,
                (int) $plan->devices,
                $this->panels->planTitle($plan),
            );
        } catch (PanelDriverException $exception) {
            if ($exception->ambiguous) {
                throw new PanelDriverException(
                    $exception->getMessage().' نام کاربری رزروشده برای بررسی: '.$username,
                    $exception->getCode(),
                    true,
                    $exception->responseBody,
                );
            }

            throw $exception;
        }

        if (! preg_match('/^[A-Za-z0-9_-]{1,80}$/', $remote)) {
            throw new PanelDriverException('پنل شناسهٔ اکانت ایجادشده را با قالب قابل ذخیره برنگرداند؛ بررسی دستی لازم است.', 502, true);
        }

        return ['client_id' => 'P'.$panel->id.'_'.$remote];
    }

    public function renew(string $clientId, string $planId): array
    {
        if (BundleService::bundleIdOf($clientId) !== null) {
            return $this->bundles->renew($clientId, $planId);
        }

        $parsed = $this->parseClientId($clientId);
        $plan = $this->resolvePlan($planId);

        if ($parsed === null || $plan === null || ! $plan->is_active || $this->planPanels->isBundlePlan((int) $plan->id)) {
            throw new PanelDriverException('شناسهٔ اکانت یا پلن محلی معتبر نیست.', 404);
        }
        if ((int) $plan->panel_id !== $parsed[0]) {
            throw new PanelDriverException('این پلن متعلق به پنل اکانت نیست؛ تمدید بین دو پنل مجاز نیست.', 409);
        }
        $panel = Panel::query()->find($parsed[0]);
        if ($panel === null || ! $panel->is_active) {
            throw new PanelDriverException('پنل محلی اکانت در دسترس نیست.', 409);
        }

        $this->panels->accountDriver($parsed[0])->renew(
            $parsed[1],
            (int) $plan->days,
            (float) $plan->traffic_gb,
            (int) $plan->devices,
            $this->panels->planTitle($plan),
        );

        return ['ok' => true];
    }

    /** @return array<string, mixed>|null */
    public function get(string $clientId): ?array
    {
        if (BundleService::bundleIdOf($clientId) !== null) {
            return $this->bundles->get($clientId);
        }

        $parsed = $this->parseClientId($clientId);
        if ($parsed === null) {
            return null;
        }

        $panel = Panel::query()->find($parsed[0]);
        if ($panel === null) {
            return null;
        }

        $account = $this->panels->accountDriver($parsed[0])->get($parsed[1]);
        if ($account === null) {
            return null;
        }

        $now = time();
        $created = max(0, (int) ($account['created'] ?? 0));
        $expire = max(0, (int) ($account['expire'] ?? 0));
        $limit = max(0, (int) ($account['limit'] ?? 0));
        $used = max(0, (int) ($account['used'] ?? 0));
        $title = trim((string) ($account['note'] ?? ''));
        if (! preg_match('/^\(\d+x\)\s*(?:Free-)?(?:[\d.]+GB-|Unlimited-)\d+[DWMY]/', $title)) {
            $traffic = $limit > 0 ? rtrim(rtrim(number_format($limit / 1073741824, 2, '.', ''), '0'), '.').'GB-' : 'Unlimited-';
            $days = max(1, (int) ceil(max(0, $expire - ($created ?: $now)) / 86400));
            $title = '(1x) '.$traffic.$days.'D';
        }

        preg_match('/^\((\d+)x\)/', $title, $matches);
        $fmt = static fn (int $timestamp): string => $timestamp > 0
            ? Carbon::createFromTimestamp($timestamp, 'Asia/Tehran')->format('Y-m-d H:i:s')
            : '';

        return [
            'id' => $clientId,
            'username' => (string) ($account['username'] ?? $parsed[1]),
            'password' => '',
            'count_of_devices' => (int) ($matches[1] ?? 1),
            'subscription_link' => ($account['sub'] ?? '') !== '' ? $account['sub'] : null,
            'plans' => [[
                'name' => $title,
                'is_active' => ($account['status'] ?? '') === 'active' ? 1 : 0,
                'is_in_queue' => 0,
                'expire_date' => $expire > 0 ? $fmt($expire) : 'نامحدود',
                'total_used_traffic' => sprintf('%.2f GB', $used / 1073741824),
                'activated_at' => $fmt($created),
                'created_at' => $fmt($created),
                'gift_days' => 0,
                'panel_status' => (string) ($account['status'] ?? 'unknown'),
            ]],
        ];
    }

    public function delete(string $clientId): array
    {
        if (BundleService::bundleIdOf($clientId) !== null) {
            return $this->bundles->delete($clientId);
        }

        $parsed = $this->parseClientId($clientId);
        if ($parsed === null) {
            throw new PanelDriverException('شناسهٔ اکانت محلی معتبر نیست.', 404);
        }

        $this->panels->accountDriver($parsed[0])->delete($parsed[1]);

        return ['ok' => true];
    }

    public function setEnabled(string $clientId, bool $enabled): array
    {
        if (BundleService::bundleIdOf($clientId) !== null) {
            return $this->bundles->setEnabled($clientId, $enabled);
        }

        $parsed = $this->parseClientId($clientId);
        if ($parsed === null) {
            throw new PanelDriverException('شناسهٔ اکانت محلی معتبر نیست.', 404);
        }
        $this->panels->accountDriver($parsed[0])->setEnabled($parsed[1], $enabled);

        return ['ok' => true];
    }

    /** Add traffic to a finite local account without retrying an uncertain write. */
    public function addTraffic(string $clientId, int $bytes): array
    {
        if ($bytes < 1) {
            throw new PanelDriverException('حجم اضافه معتبر نیست.', 422);
        }
        if (BundleService::bundleIdOf($clientId) !== null) {
            return $this->bundles->addTraffic($clientId, $bytes);
        }

        $parsed = $this->parseClientId($clientId);
        if ($parsed === null) {
            throw new PanelDriverException('شناسه اکانت محلی معتبر نیست.', 404);
        }

        $panel = Panel::query()->find($parsed[0]);
        if ($panel === null || ! $panel->is_active) {
            throw new PanelDriverException('پنل اکانت محلی فعال یا در دسترس نیست.', 409);
        }

        $driver = $this->panels->accountDriver($parsed[0]);
        $account = $driver->get($parsed[1]);
        if ($account === null) {
            throw new PanelDriverException('اکانت روی پنل پیدا نشد.', 404);
        }

        $limit = max(0, (int) ($account['limit'] ?? 0));
        if ($limit <= 0) {
            throw new PanelDriverException('برای اکانت نامحدود امکان خرید حجم اضافه وجود ندارد.', 409);
        }

        $driver->setLimit($parsed[1], $limit + $bytes);

        if (($account['status'] ?? '') === 'limited') {
            try {
                $driver->setEnabled($parsed[1], true);
            } catch (\Throwable $exception) {
                // The limit has already changed. Even a definite rejection of
                // the second mutation leaves a partially applied purchase.
                throw new PanelDriverException(
                    'حجم افزایش یافت اما فعال‌سازی اکانت تأیید نشد؛ بررسی دستی لازم است. '.$exception->getMessage(),
                    $exception instanceof PanelDriverException ? $exception->getCode() : 500,
                    true,
                );
            }
        }

        return ['ok' => true, 'limit_bytes' => $limit + $bytes];
    }

    public function resetTraffic(string $clientId): array
    {
        if (BundleService::bundleIdOf($clientId) !== null) {
            return $this->bundles->resetTraffic($clientId);
        }

        $parsed = $this->parseClientId($clientId);
        if ($parsed === null) {
            throw new PanelDriverException('شناسهٔ اکانت محلی معتبر نیست.', 404);
        }
        $this->panels->accountDriver($parsed[0])->resetTraffic($parsed[1]);

        return ['ok' => true];
    }

    public function extendDays(string $clientId, int $days): array
    {
        if (BundleService::bundleIdOf($clientId) !== null) {
            return $this->bundles->extendDays($clientId, $days);
        }

        throw new PanelDriverException('تمدید روزانه برای اکانت محلی تک‌پنلی در این مسیر پشتیبانی نمی‌شود.', 409);
    }

    public function updateBundleOwner(string $clientId, string|int $chatId): array
    {
        if (BundleService::bundleIdOf($clientId) === null) {
            throw new PanelDriverException('شناسه Bundle معتبر نیست.', 404);
        }

        return $this->bundles->updateOwner($clientId, $chatId);
    }

    /** @return array{0: int, 1: string}|null */
    public function parseClientId(string $clientId): ?array
    {
        return preg_match('/^P(\d+)_([A-Za-z0-9_-]{1,80})$/', $clientId, $matches) === 1
            ? [(int) $matches[1], $matches[2]]
            : null;
    }

    private function resolvePlan(string $planId): ?LocalPlan
    {
        if (preg_match('/^L(\d+)$/', $planId, $matches) !== 1) {
            return null;
        }

        return LocalPlan::query()->find((int) $matches[1]);
    }

    private function newUsername(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $username = 'u'.bin2hex(random_bytes(4));
            if (! Client::query()->where('username', $username)->exists()) {
                return $username;
            }
        }

        throw new PanelDriverException('تولید نام کاربری یکتا برای پنل محلی ممکن نشد.', 409);
    }
}
