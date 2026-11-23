<?php

declare(strict_types=1);

namespace App\Services\Local;

use App\Enums\WalletOperation;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\Admin;
use App\Models\AdminLocalServiceOperation;
use App\Models\Client;
use App\Models\LocalPlan;
use App\Models\Panel;
use App\Models\PlanPanel;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Features\PostConfigService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Panels\LocalPanelAccountService;
use App\Services\Panels\PanelNodeService;
use App\Services\Panels\PlanPanelService;
use App\Services\Telegram\TelegramService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Local (Connectix-independent) user & service management.
 *
 * Port of the feature fork's `services/LocalUserService.php`
 * (localservices/index.php + api.php). For installs that are NOT connected
 * to a Connectix seller panel: users are created by hand (Telegram chat id),
 * and services are local rows in `clients` whose ids point at a VPN panel
 * (P<panel id>_<remote key>).
 *
 * Admin lifecycle operations are persisted before remote writes. A request
 * key permanently identifies one attempt; ambiguous outcomes are frozen for
 * operator review and are never replayed.
 */
class LocalUserService
{
    public function __construct(
        private readonly PanelNodeService $panels,
        private readonly PlanPanelService $planPanels,
        private readonly LocalPanelAccountService $accounts,
        private readonly TelegramService $telegram,
        private readonly PostConfigService $postConfig,
        private readonly PanelSettingsService $settings,
    ) {}

    // -----------------------------------------------------------------
    // Users
    // -----------------------------------------------------------------

    /**
     * Create a user by hand — the same rows the bot creates on /start, plus
     * the wallet the purchase flow expects to find.
     *
     * @return array{ok: bool, msg: string, user?: User}
     */
    public function createUser(string $chatId, string $name, string $tgUsername = ''): array
    {
        $chatId = trim($chatId);
        $name = trim($name);
        $tgUsername = ltrim(trim($tgUsername), '@');

        if (! preg_match('/^-?\d{4,20}$/', $chatId)) {
            return ['ok' => false, 'msg' => 'شناسهٔ عددی تلگرام (Chat ID) نامعتبر است.'];
        }

        if ($name === '' || mb_strlen($name) > 100) {
            return ['ok' => false, 'msg' => 'نام باید بین ۱ تا ۱۰۰ کاراکتر باشد.'];
        }

        if ($tgUsername !== '' && ! preg_match('/^[A-Za-z0-9_]{3,64}$/', $tgUsername)) {
            return ['ok' => false, 'msg' => 'یوزرنیم تلگرام نامعتبر است.'];
        }

        if (User::query()->where('chat_id', $chatId)->exists()) {
            return ['ok' => false, 'msg' => 'کاربری با این Chat ID از قبل وجود دارد.'];
        }

        $user = DB::transaction(function () use ($chatId, $name, $tgUsername): User {
            $user = User::query()->create([
                'chat_id' => $chatId,
                'telegram_id' => $tgUsername,
                'name' => $name,
                'created_at' => now(),
            ]);

            // A user without a wallet cannot be credited later: open one at
            // zero here, exactly like the fork's wallet('create', ...).
            if (Wallet::query()->where('chat_id', $chatId)->doesntExist()) {
                Wallet::query()->create(['chat_id' => $chatId, 'balance' => '0']);
            }

            return $user;
        });

        return ['ok' => true, 'msg' => 'کاربر ساخته شد.', 'user' => $user];
    }

    /**
     * Block / unblock a user by local row id.
     *
     * @return array{ok: bool, msg: string}
     */
    public function setBlocked(int $userId, bool $blocked): array
    {
        $updated = User::query()->where('id', $userId)->update(['is_blocked' => $blocked]);

        if ($updated === 0) {
            return ['ok' => false, 'msg' => 'کاربر پیدا نشد.'];
        }

        return ['ok' => true, 'msg' => $blocked ? 'کاربر مسدود شد.' : 'کاربر آزاد شد.'];
    }

    /**
     * Small search used by the «pick a user» box: chat id, name or Telegram
     * username.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchUsers(string $q, int $limit = 10): array
    {
        $q = trim($q);

        if ($q === '') {
            return [];
        }

        return User::query()
            ->where(fn ($query) => $query
                ->where('chat_id', 'like', "%{$q}%")
                ->orWhere('name', 'like', "%{$q}%")
                ->orWhere('telegram_id', 'like', "%{$q}%"))
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'chat_id' => (string) $user->chat_id,
                'telegram_id' => (string) ($user->telegram_id ?? ''),
                'name' => (string) ($user->name ?? ''),
                'is_blocked' => (bool) ($user->is_blocked ?? false),
            ])
            ->all();
    }

    // -----------------------------------------------------------------
    // Services
    // -----------------------------------------------------------------

    /**
     * Local services (clients whose id points at a VPN panel), joined with
     * their owner, paginated.
     *
     * @param  array{q?: string, panel_id?: int, user_id?: int}  $filters
     * @return array{0: array<int, array<string, mixed>>, 1: int} rows, total
     */
    public function listServices(array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $query = Client::query()
            ->leftJoin('users', 'users.chat_id', '=', 'clients.chat_id')
            // Local services are the rows whose id is P<panel>_<remote>: the
            // literal underscore needs the ESCAPE clause to not match every
            // character (the fork matched with a REGEX; portable here).
            ->whereRaw("clients.id LIKE 'P%!_%' ESCAPE '!'")
            ->where(fn ($q) => $q->where('clients.is_deleted', false)->orWhereNull('clients.is_deleted'))
            ->select('clients.*', 'users.id as user_id', 'users.name as user_name', 'users.telegram_id', 'users.is_blocked');

        $panelId = (int) ($filters['panel_id'] ?? 0);

        if ($panelId > 0) {
            $query->whereRaw("clients.id LIKE ? ESCAPE '!'", ["P{$panelId}!_%"]);
        }

        $userId = (int) ($filters['user_id'] ?? 0);

        if ($userId > 0) {
            $query->where('users.id', $userId);
        }

        $q = trim((string) ($filters['q'] ?? ''));

        if ($q !== '') {
            $query->where(fn ($where) => $where
                ->where('clients.username', 'like', "%{$q}%")
                ->orWhere('clients.chat_id', 'like', "%{$q}%")
                ->orWhere('users.name', 'like', "%{$q}%")
                ->orWhere('users.telegram_id', 'like', "%{$q}%"));
        }

        $total = (clone $query)->count();

        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $rows = $query
            ->orderByDesc('clients.created_at')
            ->orderByDesc('clients.id')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (Client $client): array => [
                'id' => $client->id,
                'username' => (string) ($client->username ?? ''),
                'chat_id' => (string) ($client->chat_id ?? ''),
                'count_of_devices' => (int) ($client->count_of_devices ?? 1),
                'created_at' => $client->created_at,
                'user_id' => $client->getAttribute('user_id'),
                'user_name' => $client->getAttribute('user_name'),
                'telegram_id' => $client->getAttribute('telegram_id'),
                'is_blocked' => (bool) $client->getAttribute('is_blocked'),
            ])
            ->all();

        return [$rows, $total];
    }

    /** Read current panel state for the admin's live-status modal. */
    public function liveStatus(string $clientId): array
    {
        if (! $this->isLocalClientId($clientId) || ! Client::query()->whereKey($clientId)->exists()) {
            return ['ok' => false, 'msg' => 'سرویس پیدا نشد.'];
        }

        try {
            $data = $this->accounts->get($clientId);
        } catch (\Throwable $exception) {
            return ['ok' => false, 'msg' => 'دریافت وضعیت از پنل ناموفق بود: '.$exception->getMessage()];
        }
        if ($data === null) {
            return ['ok' => false, 'msg' => 'اکانت روی پنل پیدا نشد.'];
        }

        $plan = $data['plans'][0] ?? [];

        return [
            'ok' => true,
            'msg' => 'ok',
            'status' => (string) ($plan['panel_status'] ?? 'unknown'),
            'plan' => (string) ($plan['name'] ?? ''),
            'expire' => (string) ($plan['expire_date'] ?? ''),
            'traffic' => (string) ($plan['total_used_traffic'] ?? ''),
            'subscription_link' => (string) ($data['subscription_link'] ?? ''),
        ];
    }

    /**
     * Create a service for a user from a local plan.
     *
     * The request key, reservation and optional debit are committed before
     * the single remote create call.
     *
     * @param  array{charge_wallet?: bool, note?: string, request_key?: string}  $opts
     * @return array{ok: bool, msg: string, client_id?: string, username?: string}
     */
    public function createService(string $chatId, LocalPlan|array $plan, array $opts = []): array
    {
        $chatId = trim($chatId);
        $plan = $this->resolvePlan($plan);

        if ($plan === null) {
            return ['ok' => false, 'msg' => 'پلن پیدا نشد.'];
        }
        if ($this->planPanels->isBundlePlan((int) $plan->id)) {
            return ['ok' => false, 'msg' => 'ساخت مستقیم Bundle از این بخش پشتیبانی نمی‌شود؛ از مسیر امن خرید Bundle استفاده کنید.'];
        }
        if (PlanPanel::query()->where('plan_id', $plan->id)->where('panel_id', '<>', $plan->panel_id)->exists()) {
            return ['ok' => false, 'msg' => 'ساخت مستقیم پلن چندپنلی از این بخش پشتیبانی نمی‌شود.'];
        }
        if (($panelError = $this->lifecyclePanelError((int) $plan->panel_id, true)) !== null) {
            return ['ok' => false, 'msg' => $panelError];
        }

        $user = User::query()->where('chat_id', $chatId)->first();

        if ($user === null) {
            return ['ok' => false, 'msg' => 'کاربر پیدا نشد.'];
        }

        $requestKey = (string) ($opts['request_key'] ?? '');
        $price = ! empty($opts['charge_wallet']) ? (int) $plan->price : 0;
        $claimed = $this->claimOperation($requestKey, 'create', [
            'chat_id' => $chatId, 'plan_id' => (int) $plan->id,
            'charge_wallet' => $price > 0, 'note' => (string) ($opts['note'] ?? ''),
        ], $chatId, $price);
        if (isset($claimed['error'])) {
            return ['ok' => false, 'msg' => $claimed['error']];
        }
        if ($claimed['existing']) {
            return $this->operationResult($claimed['operation']);
        }
        /** @var AdminLocalServiceOperation $operation */
        $operation = $claimed['operation'];

        try {
            // claimOperation persisted this username before returning; even a
            // crash immediately before/after the POST can be reconciled by it.
            $username = (string) $operation->username;
            $created = $this->accounts->create('L'.$plan->id, $chatId, null, $username);
            $clientId = (string) ($created['client_id'] ?? '');
            if ($clientId === '') {
                throw new PanelDriverException('پنل شناسه اکانت ساخته‌شده را برنگرداند.', 502, true);
            }
            $operation->forceFill(['client_id' => $clientId, 'username' => substr(strrchr($clientId, '_') ?: $clientId, 1)])->save();
            try {
                $remote = $this->accounts->get($clientId);
            } catch (\Throwable $exception) {
                return $this->manual($operation, AdminLocalServiceOperation::MANUAL_DELIVERY, 'ساخت روی پنل تأیید شد اما دریافت جزئیات اکانت برای ثبت محلی ناموفق بود: '.$exception->getMessage());
            }
            if ($remote === null) {
                return $this->manual($operation, AdminLocalServiceOperation::MANUAL_DELIVERY, 'ساخت اکانت پاسخ موفق داشت اما دریافت اکانت از پنل تأیید نشد.');
            }
            try {
                Client::query()->create(array_merge(
                    ['id' => $clientId, 'chat_id' => $chatId, 'user_id' => $user->id, 'created_at' => now()],
                    $this->clientSnapshot($remote, $plan),
                ));
            } catch (\Throwable $exception) {
                return $this->manual($operation, AdminLocalServiceOperation::MANUAL_DELIVERY, 'اکانت روی پنل ساخته شد اما ذخیره محلی ناموفق بود: '.$exception->getMessage());
            }
            $operation->forceFill(['state' => AdminLocalServiceOperation::SUCCEEDED, 'client_id' => $clientId, 'error' => null])->save();
            $this->notifyProvisioned($chatId, $remote, $this->panels->planTitle($plan), 'buy');

            return ['ok' => true, 'msg' => 'سرویس ساخته شد.', 'client_id' => $clientId, 'username' => (string) ($remote['username'] ?? $operation->username)];
        } catch (PanelDriverException $exception) {
            return $exception->ambiguous
                ? $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, $exception->getMessage())
                : $this->failAndRefund($operation, $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, 'نتیجه ساخت روی پنل قطعی نیست: '.$exception->getMessage());
        }
    }

    /**
     * Attach an existing account after confirming it through the panel GET API.
     *
     * @return array{ok: bool, msg: string, client_id?: string}
     */
    public function attach(int $panelId, string $remoteKey, string $chatId): array
    {
        $remoteKey = trim($remoteKey);

        if (! preg_match('/^[A-Za-z0-9_\-]{1,80}$/', $remoteKey)) {
            return ['ok' => false, 'msg' => 'شناسهٔ اکانت فقط می‌تواند شامل حروف انگلیسی، عدد، _ و - باشد.'];
        }

        if (Panel::query()->where('id', $panelId)->doesntExist()) {
            return ['ok' => false, 'msg' => 'پنل پیدا نشد.'];
        }
        if (($panelError = $this->lifecyclePanelError($panelId)) !== null) {
            return ['ok' => false, 'msg' => $panelError];
        }

        $user = User::query()->where('chat_id', trim($chatId))->first();

        if ($user === null) {
            return ['ok' => false, 'msg' => 'کاربر پیدا نشد.'];
        }

        $clientId = 'P'.$panelId.'_'.$remoteKey;

        if (Client::query()->where('id', $clientId)->exists()) {
            return ['ok' => false, 'msg' => 'این اکانت قبلاً به کاربری متصل شده است.'];
        }

        try {
            $remote = $this->accounts->get($clientId);
        } catch (\Throwable $exception) {
            return ['ok' => false, 'msg' => 'دریافت اکانت از پنل ناموفق بود: '.$exception->getMessage()];
        }
        if ($remote === null) {
            return ['ok' => false, 'msg' => 'اکانت روی پنل پیدا نشد.'];
        }

        Client::query()->create(array_merge(
            ['id' => $clientId, 'chat_id' => $user->chat_id, 'user_id' => $user->id, 'created_at' => now()],
            $this->clientSnapshot($remote),
        ));

        return ['ok' => true, 'msg' => 'اکانت به کاربر متصل شد.', 'client_id' => $clientId];
    }

    /**
     * Renew through the panel lifecycle driver with durable request tracking.
     *
     * @return array{ok: bool, msg: string}
     */
    public function renew(string $clientId, LocalPlan|array $plan, bool $chargeWallet = false, string $requestKey = ''): array
    {
        $client = Client::query()->find($clientId);

        if ($client === null) {
            return ['ok' => false, 'msg' => 'سرویس پیدا نشد.'];
        }

        $plan = $this->resolvePlan($plan);

        if ($plan === null) {
            return ['ok' => false, 'msg' => 'پلن پیدا نشد.'];
        }
        if ($this->planPanels->isBundlePlan((int) $plan->id)) {
            return ['ok' => false, 'msg' => 'تمدید مستقیم Bundle از این بخش پشتیبانی نمی‌شود؛ از مسیر امن تمدید Bundle استفاده کنید.'];
        }
        if (PlanPanel::query()->where('plan_id', $plan->id)->where('panel_id', '<>', $plan->panel_id)->exists()) {
            return ['ok' => false, 'msg' => 'تمدید مستقیم پلن چندپنلی از این بخش پشتیبانی نمی‌شود.'];
        }

        $parsed = $this->parseClientId($clientId);

        if ($parsed === null || (int) $plan->panel_id !== $parsed[0]) {
            return ['ok' => false, 'msg' => 'این پلن مربوط به پنل دیگری است؛ فقط پلن‌های همان پنل سرویس قابل انتخاب‌اند.'];
        }
        if (($panelError = $this->lifecyclePanelError($parsed[0], true)) !== null) {
            return ['ok' => false, 'msg' => $panelError];
        }

        $price = (int) $plan->price;
        $charge = $chargeWallet && $price > 0;

        $claimed = $this->claimOperation($requestKey, 'renew', ['client_id' => $clientId, 'plan_id' => (int) $plan->id, 'charge_wallet' => $charge], (string) $client->chat_id, $charge ? $price : 0);
        if (isset($claimed['error'])) {
            return ['ok' => false, 'msg' => $claimed['error']];
        }
        if ($claimed['existing']) {
            return $this->operationResult($claimed['operation']);
        }
        $operation = $claimed['operation'];
        try {
            // Keep a durable pre-write snapshot so an operator can later
            // distinguish a rejected renewal from one that actually landed.
            $before = $this->accounts->get($clientId);
            if ($before === null) {
                return $this->failAndRefund($operation, 'اکانت پیش از تمدید روی پنل پیدا نشد؛ هیچ درخواست تغییری ارسال نشد.');
            }
            $beforeExpiry = $this->expiryTimestamp($before['plans'][0]['expire_date'] ?? null);
            $operation->forceFill(['pre_state' => ['expire_at' => $beforeExpiry]])->save();

            $this->accounts->renew($clientId, 'L'.$plan->id);
            $client->forceFill(['count_of_devices' => (int) $plan->devices])->save();
            $operation->forceFill(['state' => AdminLocalServiceOperation::SUCCEEDED])->save();
            try {
                $remote = $this->accounts->get($clientId);
                if ($remote !== null) {
                    $client->forceFill($this->clientSnapshot($remote, $plan))->save();
                    $this->notifyProvisioned((string) $client->chat_id, $remote, $this->panels->planTitle($plan), 'renew');
                } else {
                    $this->notifyRenewedWithoutDetails($client);
                }
            } catch (\Throwable) {
                // A post-success GET or notification failure cannot change the confirmed renewal.
                $this->notifyRenewedWithoutDetails($client);
            }

            return ['ok' => true, 'msg' => 'سرویس تمدید شد.'];
        } catch (PanelDriverException $exception) {
            return $exception->ambiguous ? $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, $exception->getMessage()) : $this->failAndRefund($operation, $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, 'نتیجه تمدید روی پنل قطعی نیست: '.$exception->getMessage());
        }
    }

    /**
     * Enable or disable the remote account, then update its local status.
     *
     * @return array{ok: bool, msg: string}
     */
    public function setEnabled(string $clientId, bool $enabled, string $requestKey = ''): array
    {
        $client = Client::query()->find($clientId);

        if ($client === null) {
            return ['ok' => false, 'msg' => 'سرویس پیدا نشد.'];
        }
        $parsed = $this->parseClientId($clientId);
        if ($parsed === null) {
            return ['ok' => false, 'msg' => 'شناسهٔ سرویس محلی معتبر نیست.'];
        }
        if (($panelError = $this->lifecyclePanelError($parsed[0])) !== null) {
            return ['ok' => false, 'msg' => $panelError];
        }

        $claimed = $this->claimOperation($requestKey, 'enabled', ['client_id' => $clientId, 'enabled' => $enabled]);
        if (isset($claimed['error'])) {
            return ['ok' => false, 'msg' => $claimed['error']];
        }
        if ($claimed['existing']) {
            return $this->operationResult($claimed['operation']);
        }
        $operation = $claimed['operation'];
        try {
            $this->accounts->setEnabled($clientId, $enabled);
            $client->fill(['plan_status' => $enabled ? 'active' : 'inactive'])->save();
            $operation->forceFill(['state' => AdminLocalServiceOperation::SUCCEEDED])->save();

            return ['ok' => true, 'msg' => $enabled ? 'سرویس فعال شد.' : 'سرویس غیرفعال شد.'];
        } catch (PanelDriverException $exception) {
            return $exception->ambiguous ? $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, $exception->getMessage()) : $this->failAndRefund($operation, $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, 'نتیجه تغییر وضعیت روی پنل قطعی نیست: '.$exception->getMessage());
        }
    }

    /**
     * Reset traffic on the remote panel.
     *
     * @return array{ok: bool, msg: string}
     */
    public function resetTraffic(string $clientId, string $requestKey = ''): array
    {
        if (Client::query()->where('id', $clientId)->doesntExist()) {
            return ['ok' => false, 'msg' => 'سرویس پیدا نشد.'];
        }
        $parsed = $this->parseClientId($clientId);
        if ($parsed === null) {
            return ['ok' => false, 'msg' => 'شناسهٔ سرویس محلی معتبر نیست.'];
        }
        if (($panelError = $this->lifecyclePanelError($parsed[0])) !== null) {
            return ['ok' => false, 'msg' => $panelError];
        }

        $claimed = $this->claimOperation($requestKey, 'reset', ['client_id' => $clientId]);
        if (isset($claimed['error'])) {
            return ['ok' => false, 'msg' => $claimed['error']];
        }
        if ($claimed['existing']) {
            return $this->operationResult($claimed['operation']);
        }
        $operation = $claimed['operation'];
        try {
            $this->accounts->resetTraffic($clientId);
            $operation->forceFill(['state' => AdminLocalServiceOperation::SUCCEEDED])->save();

            return ['ok' => true, 'msg' => 'حجم مصرفی صفر شد.'];
        } catch (PanelDriverException $exception) {
            return $exception->ambiguous ? $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, $exception->getMessage()) : $this->failAndRefund($operation, $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, 'نتیجه ریست ترافیک روی پنل قطعی نیست: '.$exception->getMessage());
        }
    }

    /**
     * Delete remotely and retain the local row as a historical tombstone.
     *
     * @return array{ok: bool, msg: string}
     */
    public function delete(string $clientId, string $requestKey = ''): array
    {
        $client = Client::query()->find($clientId);

        if ($client === null) {
            return ['ok' => false, 'msg' => 'سرویس پیدا نشد.'];
        }
        $parsed = $this->parseClientId($clientId);
        if ($parsed === null) {
            return ['ok' => false, 'msg' => 'شناسهٔ سرویس محلی معتبر نیست.'];
        }
        if (($panelError = $this->lifecyclePanelError($parsed[0])) !== null) {
            return ['ok' => false, 'msg' => $panelError];
        }

        $claimed = $this->claimOperation($requestKey, 'delete', ['client_id' => $clientId]);
        if (isset($claimed['error'])) {
            return ['ok' => false, 'msg' => $claimed['error']];
        }
        if ($claimed['existing']) {
            return $this->operationResult($claimed['operation']);
        }
        $operation = $claimed['operation'];
        try {
            $this->accounts->delete($clientId);
            $client->fill(['is_deleted' => true])->save();
            $operation->forceFill(['state' => AdminLocalServiceOperation::SUCCEEDED])->save();

            return ['ok' => true, 'msg' => 'سرویس از پنل و سامانه حذف شد.'];
        } catch (PanelDriverException $exception) {
            return $exception->ambiguous ? $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, $exception->getMessage()) : $this->failAndRefund($operation, $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->manual($operation, AdminLocalServiceOperation::MANUAL_REVIEW, 'نتیجه حذف از پنل قطعی نیست: '.$exception->getMessage());
        }
    }

    /**
     * The profile text shape the fork's bot sends
     * (LocalUserService::accountText()): plan, username, expiry, subscription
     * link — HTML for Telegram's parse_mode.
     *
     * @param  array<string, mixed>  $data  username, subscription_link, plans[]
     */
    public function accountText(string $title, array $data, string $planTitle = ''): string
    {
        $t = $title."\n";

        if ($planTitle !== '') {
            $t .= "\n📦 پلن: <code>".htmlspecialchars($planTitle, ENT_QUOTES, 'UTF-8').'</code>';
        }

        if (! empty($data['username'])) {
            $t .= "\n👤 نام کاربری: <code>".htmlspecialchars((string) $data['username'], ENT_QUOTES, 'UTF-8').'</code>';
        }

        $plan = $data['plans'][0] ?? [];

        if (! empty($plan['expire_date'])) {
            $t .= "\n⏳ انقضا: ".htmlspecialchars((string) $plan['expire_date'], ENT_QUOTES, 'UTF-8');
        }

        if (! empty($data['subscription_link'])) {
            $t .= "\n\n🔗 لینک اشتراک:\n<code>".htmlspecialchars((string) $data['subscription_link'], ENT_QUOTES, 'UTF-8').'</code>';
        }

        return $t;
    }

    /**
     * Whether a client id points at a VPN panel: P<panel id>_<key>.
     */
    public function isLocalClientId(string $clientId): bool
    {
        return $this->parseClientId($clientId) !== null;
    }

    /**
     * @return array{0: int, 1: string}|null [panelId, remoteKey]
     */
    public function parseClientId(string $clientId): ?array
    {
        if (preg_match('/^P(\d+)_([A-Za-z0-9_\-]+)$/', $clientId, $m) === 1) {
            return [(int) $m[1], $m[2]];
        }

        return null;
    }

    private function resolvePlan(LocalPlan|array $plan): ?LocalPlan
    {
        if ($plan instanceof LocalPlan) {
            return $plan;
        }

        if (isset($plan['id']) && is_numeric($plan['id'])) {
            return LocalPlan::query()->find((int) $plan['id']);
        }

        return null;
    }

    /** @return array{operation: AdminLocalServiceOperation|null, existing: bool, error?: string} */
    private function claimOperation(string $requestKey, string $kind, array $payload, ?string $chatId = null, int $amount = 0): array
    {
        if (! Str::isUuid($requestKey)) {
            return ['operation' => null, 'existing' => false, 'error' => 'شناسه درخواست معتبر نیست.'];
        }

        try {
            return DB::transaction(function () use ($requestKey, $kind, $payload, $chatId, $amount): array {
                $existing = AdminLocalServiceOperation::query()->where('request_key', $requestKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    $existingPayload = $existing->payload ?? [];
                    if ($kind === 'create') {
                        unset($existingPayload['username']);
                    }
                    if ($existing->operation !== $kind || $existingPayload !== $payload) {
                        throw new \InvalidArgumentException('این شناسه درخواست قبلاً برای عملیات دیگری استفاده شده است.');
                    }

                    return ['operation' => $existing, 'existing' => true];
                }

                // Lock the durable resource row before checking for another
                // active operation. This closes the MySQL/InnoDB phantom race
                // where two distinct UUIDs could otherwise both observe an
                // empty pending-operation query and send duplicate POSTs.
                if ($kind === 'create') {
                    $lockedUser = User::query()->where('chat_id', (string) $chatId)->lockForUpdate()->first();
                    if ($lockedUser === null) {
                        return ['operation' => null, 'existing' => false, 'error' => 'کاربر پیدا نشد.'];
                    }
                } elseif (! empty($payload['client_id'])) {
                    $lockedClient = Client::query()->whereKey((string) $payload['client_id'])->lockForUpdate()->first();
                    if ($lockedClient === null) {
                        return ['operation' => null, 'existing' => false, 'error' => 'سرویس پیدا نشد.'];
                    }
                }

                // A refreshed page creates a fresh UUID. Resource-level
                // fencing is therefore also required: a new key must not
                // bypass an earlier ambiguous attempt for the same user or
                // client and send another remote POST.
                $activeStates = [
                    AdminLocalServiceOperation::PROCESSING,
                    AdminLocalServiceOperation::MANUAL_REVIEW,
                    AdminLocalServiceOperation::MANUAL_DELIVERY,
                ];
                $pendingQuery = AdminLocalServiceOperation::query()->whereIn('state', $activeStates);
                if ($kind === 'create') {
                    $pendingQuery->where('operation', 'create')->where('chat_id', (string) $chatId);
                } elseif (! empty($payload['client_id'])) {
                    $pendingQuery->where('client_id', (string) $payload['client_id']);
                }
                $pending = $pendingQuery->lockForUpdate()->first();
                if ($pending !== null) {
                    return ['operation' => $pending, 'existing' => true];
                }

                if ($kind === 'create') {
                    $payload['username'] = 'u'.bin2hex(random_bytes(4));
                }

                $debitId = null;
                if ($amount > 0) {
                    $wallet = Wallet::query()->where('chat_id', (string) $chatId)->lockForUpdate()->first();
                    if ($wallet === null || $wallet->balanceAmount() < $amount) {
                        return ['operation' => null, 'existing' => false, 'error' => 'موجودی کیف پول کاربر کافی نیست.'];
                    }
                    $wallet->forceFill(['balance' => (string) ($wallet->balanceAmount() - $amount)])->save();
                    $debit = WalletTransaction::query()->create([
                        'wallet_id' => $wallet->id,
                        'amount' => (string) $amount,
                        'operation' => WalletOperation::Decrease->value,
                        'chat_id' => (string) $chatId,
                        'status' => WalletTransactionStatus::Success->value,
                        'type' => WalletTransactionType::Buy->value,
                    ]);
                    $debitId = $debit->id;
                }

                $operation = AdminLocalServiceOperation::query()->create([
                    'request_key' => $requestKey,
                    'operation' => $kind,
                    'state' => AdminLocalServiceOperation::PROCESSING,
                    'chat_id' => $chatId,
                    'client_id' => $payload['client_id'] ?? null,
                    'username' => $payload['username'] ?? null,
                    'payload' => $payload,
                    'amount' => $amount,
                    'debit_transaction_id' => $debitId,
                    'processing_started_at' => now(),
                ]);

                return ['operation' => $operation, 'existing' => false];
            });
        } catch (\InvalidArgumentException $exception) {
            return ['operation' => null, 'existing' => false, 'error' => $exception->getMessage()];
        } catch (QueryException $exception) {
            $existing = AdminLocalServiceOperation::query()->where('request_key', $requestKey)->first();
            $existingPayload = $existing?->payload ?? [];
            if ($kind === 'create') {
                unset($existingPayload['username']);
            }
            if ($existing !== null && $existing->operation === $kind && $existingPayload === $payload) {
                return ['operation' => $existing, 'existing' => true];
            }

            return ['operation' => null, 'existing' => false, 'error' => 'ثبت هم‌زمان درخواست ناموفق بود؛ همین شناسه درخواست را دوباره بررسی کنید.'];
        }
    }

    private function operationResult(AdminLocalServiceOperation $operation): array
    {
        if ($operation->state === AdminLocalServiceOperation::SUCCEEDED) {
            return ['ok' => true, 'msg' => 'این درخواست قبلاً با موفقیت انجام شده است.', 'client_id' => $operation->client_id];
        }

        $message = match ($operation->state) {
            AdminLocalServiceOperation::FAILED => 'این درخواست قبلاً رد شده است؛ برای تلاش تازه شناسه درخواست جدید بسازید.',
            AdminLocalServiceOperation::MANUAL_DELIVERY => 'اکانت نیازمند بررسی و تکمیل تحویل دستی است.',
            AdminLocalServiceOperation::MANUAL_REVIEW => 'نتیجه عملیات قطعی نیست و برای بررسی دستی قفل شده است.',
            default => 'این درخواست قبلاً ثبت شده و هنوز در وضعیت پردازش است؛ عملیات دوباره ارسال نشد.',
        };

        return ['ok' => false, 'msg' => $message, 'manual_review' => str_starts_with($operation->state, 'manual_')];
    }

    private function manual(AdminLocalServiceOperation $operation, string $state, string $reason): array
    {
        $changed = DB::transaction(function () use ($operation, $state, $reason): bool {
            $locked = AdminLocalServiceOperation::query()->lockForUpdate()->find($operation->id);
            if ($locked === null || ! in_array($locked->state, [AdminLocalServiceOperation::PROCESSING, AdminLocalServiceOperation::MANUAL_REVIEW, AdminLocalServiceOperation::MANUAL_DELIVERY], true)) {
                return false;
            }
            if (in_array($locked->state, [AdminLocalServiceOperation::MANUAL_REVIEW, AdminLocalServiceOperation::MANUAL_DELIVERY], true)) {
                return false;
            }
            $locked->forceFill(['state' => $state, 'error' => mb_substr($reason, 0, 5000)])->save();

            return true;
        });
        if ($changed) {
            $fresh = $operation->fresh();
            if ($fresh !== null) {
                $this->notifyManualReview($fresh);
            }
        }

        return $this->operationResult($operation->fresh());
    }

    /** Refund only a definite rejection, guarded by the operation row lock. */
    private function failAndRefund(AdminLocalServiceOperation $operation, string $reason): array
    {
        DB::transaction(function () use ($operation, $reason): void {
            $locked = AdminLocalServiceOperation::query()->lockForUpdate()->find($operation->id);
            if ($locked === null || $locked->state !== AdminLocalServiceOperation::PROCESSING) {
                return;
            }
            if ((int) $locked->amount > 0 && $locked->refund_transaction_id === null) {
                $wallet = Wallet::query()->where('chat_id', (string) $locked->chat_id)->lockForUpdate()->first();
                if ($wallet === null) {
                    $locked->forceFill(['state' => AdminLocalServiceOperation::MANUAL_REVIEW, 'error' => 'عملیات پنل رد شد اما کیف پول برای بازپرداخت پیدا نشد. '.$reason])->save();

                    return;
                }
                $wallet->forceFill(['balance' => (string) ($wallet->balanceAmount() + (int) $locked->amount)])->save();
                $refund = WalletTransaction::query()->create([
                    'wallet_id' => $wallet->id,
                    'amount' => (string) $locked->amount,
                    'operation' => WalletOperation::Increase->value,
                    'chat_id' => (string) $locked->chat_id,
                    'status' => WalletTransactionStatus::Success->value,
                    'type' => WalletTransactionType::Refund->value,
                ]);
                $locked->refund_transaction_id = $refund->id;
            }
            $locked->forceFill(['state' => AdminLocalServiceOperation::FAILED, 'error' => mb_substr($reason, 0, 5000)])->save();
        });

        $fresh = $operation->fresh();
        if ($fresh !== null && $fresh->state === AdminLocalServiceOperation::MANUAL_REVIEW) {
            $this->notifyManualReview($fresh);
        } elseif ($fresh !== null && $fresh->state === AdminLocalServiceOperation::FAILED && (int) $fresh->amount > 0) {
            try {
                $this->telegram->sendMessage((string) $fresh->chat_id, 'عملیات سرویس توسط پنل رد شد و مبلغ به کیف پول شما بازگشت داده شد.');
            } catch (\Throwable) {
                // The wallet refund is durable; notification is best effort.
            }
        }

        return $this->operationResult($fresh ?? $operation);
    }

    /** @return array<int, AdminLocalServiceOperation> */
    public function manualReviewOperations(): array
    {
        return AdminLocalServiceOperation::query()
            ->whereIn('state', [AdminLocalServiceOperation::MANUAL_REVIEW, AdminLocalServiceOperation::MANUAL_DELIVERY])
            ->latest('id')->limit(100)->get()->all();
    }

    /** Freeze abandoned requests. This job never repeats remote writes or refunds. */
    public function reconcileStaleProcessing(int $minutes = 10): int
    {
        $stale = AdminLocalServiceOperation::query()
            ->where('state', AdminLocalServiceOperation::PROCESSING)
            ->where('processing_started_at', '<', now()->subMinutes(max(1, $minutes)))
            ->orderBy('id')->limit(500)->get();
        $count = 0;
        foreach ($stale as $operation) {
            $result = $this->manual(
                $operation,
                AdminLocalServiceOperation::MANUAL_REVIEW,
                'درخواست پس از ثبت durable بدون نتیجه قطعی باقی مانده است؛ پنل را بررسی کنید.',
            );
            if (! empty($result['manual_review'])) {
                $count++;
            }
        }

        return $count;
    }

    /** Resolve only after an operator has independently checked the panel. */
    public function resolveManualOperation(int $id, string $resolution, ?string $clientId = null, ?int $adminId = null): array
    {
        if (! in_array($resolution, ['confirm_success', 'confirm_absent'], true)) {
            return ['ok' => false, 'msg' => 'تصمیم بررسی دستی معتبر نیست.'];
        }

        $operation = AdminLocalServiceOperation::query()->find($id);
        if ($operation === null || ! in_array($operation->state, [AdminLocalServiceOperation::MANUAL_REVIEW, AdminLocalServiceOperation::MANUAL_DELIVERY], true)) {
            return ['ok' => false, 'msg' => 'عملیات در وضعیت بررسی دستی نیست.'];
        }
        $payload = $operation->payload ?? [];
        $clientId = trim((string) ($clientId ?: ($operation->client_id ?: ($payload['client_id'] ?? ''))));
        if ($clientId === '' && $operation->operation === 'create' && $operation->username !== null) {
            $plan = LocalPlan::query()->find((int) (($operation->payload ?? [])['plan_id'] ?? 0));
            if ($plan !== null) {
                $clientId = 'P'.$plan->panel_id.'_'.$operation->username;
            }
        }
        // A create operation with no reserved username never reached the
        // remote POST. This is the only stale-create case that can be safely
        // released without a panel lookup.
        $prePostCreate = $operation->operation === 'create' && $clientId === '' && empty($operation->username);
        if ($clientId === '' && ! ($resolution === 'confirm_absent' && $prePostCreate)) {
            return ['ok' => false, 'msg' => 'Client ID برای بررسی پنل مشخص نیست.'];
        }
        $remote = null;
        if (! $prePostCreate) {
            try {
                $remote = $this->accounts->get($clientId);
            } catch (\Throwable $exception) {
                return ['ok' => false, 'msg' => 'بررسی GET پنل ناموفق بود: '.$exception->getMessage()];
            }
        }
        if ($operation->operation === 'delete') {
            if ($resolution === 'confirm_success' && $remote !== null) {
                return ['ok' => false, 'msg' => 'اکانت هنوز روی پنل وجود دارد؛ حذف تأیید نشد.'];
            }
            if ($resolution === 'confirm_absent' && $remote === null) {
                return ['ok' => false, 'msg' => 'اکانت حذف شده است؛ گزینه تأیید موفقیت را انتخاب کنید.'];
            }
        } elseif ($operation->operation === 'create') {
            if (($resolution === 'confirm_success' && $remote === null) || ($resolution === 'confirm_absent' && $remote !== null)) {
                return ['ok' => false, 'msg' => 'وضعیت اکانت با تصمیم انتخاب‌شده سازگار نیست؛ ابتدا پنل را بررسی کنید.'];
            }
        } elseif ($remote === null) {
            return ['ok' => false, 'msg' => 'اکانت روی پنل پیدا نشد؛ وضعیت عملیات را پیش از تعیین تکلیف بررسی کنید.'];
        } elseif ($resolution === 'confirm_success' && $operation->operation === 'enabled') {
            $remoteStatus = strtolower((string) ($remote['plans'][0]['panel_status'] ?? ''));
            $expectedEnabled = ! empty($payload['enabled']);
            $disabledStates = ['disabled', 'inactive', 'paused', 'expired', 'deactivated'];
            $matches = $expectedEnabled
                ? $remoteStatus === 'active'
                : in_array($remoteStatus, $disabledStates, true);
            if (! $matches) {
                return ['ok' => false, 'msg' => 'وضعیت زنده پنل با فعال/غیرفعال مورد انتظار مطابقت ندارد.'];
            }
        } elseif ($resolution === 'confirm_absent' && $operation->operation === 'enabled') {
            $remoteStatus = strtolower((string) ($remote['plans'][0]['panel_status'] ?? ''));
            $expectedEnabled = ! empty($payload['enabled']);
            $disabledStates = ['disabled', 'inactive', 'paused', 'expired', 'deactivated'];
            $stillOpposite = $expectedEnabled
                ? in_array($remoteStatus, $disabledStates, true)
                : $remoteStatus === 'active';
            if (! $stillOpposite) {
                return ['ok' => false, 'msg' => 'وضعیت زنده پنل اجرا نشدن تغییر وضعیت را تأیید نمی‌کند.'];
            }
        } elseif ($resolution === 'confirm_success' && $operation->operation === 'reset') {
            $usedTraffic = (float) preg_replace('/[^0-9.]/', '', (string) ($remote['plans'][0]['total_used_traffic'] ?? '0'));
            if ($usedTraffic > 0.01) {
                return ['ok' => false, 'msg' => 'مصرف ترافیک در پنل صفر نیست؛ ریست تأیید نشد.'];
            }
        } elseif ($resolution === 'confirm_absent' && $operation->operation === 'reset') {
            $usedTraffic = (float) preg_replace('/[^0-9.]/', '', (string) ($remote['plans'][0]['total_used_traffic'] ?? '0'));
            if ($usedTraffic <= 0.01) {
                return ['ok' => false, 'msg' => 'مصرف ترافیک پنل صفر است؛ اجرا نشدن ریست قابل تأیید نیست.'];
            }
        } elseif ($resolution === 'confirm_absent' && $operation->operation === 'renew') {
            $beforeExpiry = $operation->pre_state['expire_at'] ?? null;
            $currentExpiry = $this->expiryTimestamp($remote['plans'][0]['expire_date'] ?? null);
            if (! is_int($beforeExpiry) || ! is_int($currentExpiry) || $currentExpiry > $beforeExpiry + 60) {
                return ['ok' => false, 'msg' => 'انقضای زنده پنل عدم اعمال تمدید را تأیید نمی‌کند؛ بازپرداخت انجام نشد.'];
            }
        } elseif ($resolution === 'confirm_success' && $operation->operation === 'renew') {
            $beforeExpiry = $operation->pre_state['expire_at'] ?? null;
            $hasExpiryBaseline = array_key_exists('expire_at', $operation->pre_state ?? []);
            $currentExpiry = $this->expiryTimestamp($remote['plans'][0]['expire_date'] ?? null);
            $usedTraffic = (float) preg_replace('/[^0-9.]/', '', (string) ($remote['plans'][0]['total_used_traffic'] ?? '0'));
            $plan = LocalPlan::query()->find((int) ($payload['plan_id'] ?? 0));
            $verified = $hasExpiryBaseline && $plan !== null
                && ($remote['plans'][0]['panel_status'] ?? null) === 'active'
                && $usedTraffic <= 0.01;
            if ($verified && (int) $plan->days > 0) {
                $minimumExpiry = max(is_int($beforeExpiry) ? $beforeExpiry : 0, now()->subHour()->timestamp)
                    + (int) $plan->days * 86400 - 120;
                $verified = is_int($currentExpiry) && $currentExpiry >= $minimumExpiry;
            } elseif ($verified && is_int($beforeExpiry)) {
                // An unlimited plan can be confirmed only when the expiry
                // actually changed from a finite timestamp to no expiry.
                $verified = $currentExpiry === null;
            } else {
                // If the account was already unlimited, GET cannot prove that
                // a zero-day renewal mutation landed; keep it in manual review.
                $verified = false;
            }
            if (! $verified) {
                return ['ok' => false, 'msg' => 'انقضای زنده یا وضعیت پنل تمدید موفق را تأیید نمی‌کند؛ بررسی دستی باقی می‌ماند.'];
            }
        }

        $result = DB::transaction(function () use ($operation, $resolution, $clientId, $remote, $adminId): array {
            $locked = AdminLocalServiceOperation::query()->lockForUpdate()->find($operation->id);
            if ($locked === null || ! in_array($locked->state, [AdminLocalServiceOperation::MANUAL_REVIEW, AdminLocalServiceOperation::MANUAL_DELIVERY], true)) {
                return ['ok' => false, 'msg' => 'وضعیت عملیات هم‌زمان تغییر کرده است.'];
            }
            if ($resolution === 'confirm_absent') {
                if ((int) $locked->amount > 0 && $locked->refund_transaction_id === null) {
                    $wallet = Wallet::query()->where('chat_id', (string) $locked->chat_id)->lockForUpdate()->first();
                    if ($wallet === null) {
                        return ['ok' => false, 'msg' => 'کیف پول برای بازپرداخت پیدا نشد.'];
                    }
                    $wallet->forceFill(['balance' => (string) ($wallet->balanceAmount() + (int) $locked->amount)])->save();
                    $refund = WalletTransaction::query()->create([
                        'wallet_id' => $wallet->id, 'amount' => (string) $locked->amount,
                        'operation' => WalletOperation::Increase->value, 'chat_id' => (string) $locked->chat_id,
                        'status' => WalletTransactionStatus::Success->value, 'type' => WalletTransactionType::Refund->value,
                    ]);
                    $locked->refund_transaction_id = $refund->id;
                }
                $locked->forceFill(['state' => AdminLocalServiceOperation::FAILED, 'resolution' => $resolution, 'resolved_at' => now(), 'resolved_by' => $adminId ?: null, 'error' => 'ادمین پس از بررسی پنل، اجرا نشدن عملیات را تأیید کرد.'])->save();

                return ['ok' => true, 'msg' => 'اجرا نشدن عملیات ثبت و در صورت وجود مبلغ، بازپرداخت یک‌باره انجام شد.'];
            }

            $payload = $locked->payload ?? [];
            if ($locked->operation === 'create') {
                $user = User::query()->where('chat_id', (string) ($payload['chat_id'] ?? $locked->chat_id))->first();
                if ($user === null) {
                    return ['ok' => false, 'msg' => 'کاربر محلی پیدا نشد؛ وضعیت بررسی دستی باقی ماند.'];
                }
                $existingClient = Client::query()->find($clientId);
                if ($existingClient !== null && (string) $existingClient->chat_id !== (string) $user->chat_id) {
                    return ['ok' => false, 'msg' => 'این Client ID قبلاً به کاربر دیگری متصل شده است؛ وضعیت بررسی دستی باقی ماند.'];
                }
                if ($existingClient === null) {
                    $plan = LocalPlan::query()->find((int) ($payload['plan_id'] ?? 0));
                    Client::query()->create(array_merge(
                        ['id' => $clientId, 'chat_id' => $user->chat_id, 'user_id' => $user->id, 'created_at' => now()],
                        $this->clientSnapshot($remote, $plan),
                    ));
                } else {
                    $plan = LocalPlan::query()->find((int) ($payload['plan_id'] ?? 0));
                    $existingClient->forceFill($this->clientSnapshot($remote, $plan))->save();
                }
            }
            if ($locked->operation === 'delete') {
                Client::query()->whereKey($clientId)->update(['is_deleted' => true]);
            }
            if ($locked->operation === 'enabled') {
                Client::query()->whereKey($clientId)->update(['plan_status' => ! empty($payload['enabled']) ? 'active' : 'inactive']);
            }
            if ($locked->operation === 'renew' && isset($payload['plan_id'])) {
                $plan = LocalPlan::query()->find((int) $payload['plan_id']);
                if ($plan !== null && is_array($remote)) {
                    Client::query()->whereKey($clientId)->update($this->clientSnapshot($remote, $plan));
                }
            }
            $locked->forceFill(['state' => AdminLocalServiceOperation::SUCCEEDED, 'client_id' => $clientId, 'resolution' => $resolution, 'resolved_at' => now(), 'resolved_by' => $adminId ?: null, 'error' => null])->save();

            return ['ok' => true, 'msg' => 'موفقیت عملیات پس از بررسی GET پنل ثبت شد.'];
        });

        if (! empty($result['ok']) && $resolution === 'confirm_success' && in_array($operation->operation, ['create', 'renew'], true) && is_array($remote)) {
            $plan = LocalPlan::query()->find((int) (($operation->payload ?? [])['plan_id'] ?? 0));
            $this->notifyProvisioned(
                (string) $operation->chat_id,
                $remote,
                $plan !== null ? $this->panels->planTitle($plan) : '',
                $operation->operation === 'create' ? 'buy' : 'renew',
            );
        } elseif (! empty($result['ok']) && $resolution === 'confirm_absent' && (int) $operation->amount > 0) {
            try {
                $this->telegram->sendMessage((string) $operation->chat_id, 'مبلغ سرویس پس از بررسی دستی به کیف پول شما بازگردانده شد.');
            } catch (\Throwable) {
                // Refund state is durable; customer notification is best effort.
            }
        }

        return $result;
    }

    private function notifyProvisioned(string $chatId, array $data, string $planTitle, string $context): void
    {
        try {
            $title = $context === 'buy' ? '✅ سرویس شما ساخته شد' : '🔄 سرویس شما تمدید شد';
            $this->telegram->sendMessage($chatId, $this->accountText($title, $data, $planTitle), ['parse_mode' => 'HTML']);
        } catch (\Throwable) {
            // Notifications are optional and must never change provisioning state.
        }
        try {
            $this->postConfig->send($chatId, $context, ['username' => (string) ($data['username'] ?? '')]);
        } catch (\Throwable) {
            // Post-config delivery is independently best effort.
        }
    }

    private function expiryTimestamp(mixed $value): ?int
    {
        $value = trim((string) $value);
        if ($value === '' || $value === 'نامحدود') {
            return null;
        }
        try {
            return Carbon::parse($value, 'Asia/Tehran')->timestamp;
        } catch (\Throwable) {
            return null;
        }
    }

    private function notifyManualReview(AdminLocalServiceOperation $operation): void
    {
        $customerMessage = '⚠️ عملیات سرویس شما نیازمند بررسی دستی است. برای جلوگیری از ساخت یا تغییر تکراری، تا بررسی پنل عملیات متوقف شده است.';
        try {
            if (filled($operation->chat_id)) {
                $this->telegram->sendMessage((string) $operation->chat_id, $customerMessage);
            }
        } catch (\Throwable) {
            // A notification failure must not release or replay the operation.
        }

        $adminMessage = "⚠️ <b>بررسی دستی سرویس محلی</b>\n"
            .'Operation: <code>'.(int) $operation->id.'</code>'."\n"
            .'Action: <code>'.htmlspecialchars((string) $operation->operation, ENT_QUOTES, 'UTF-8').'</code>'."\n"
            .'State: <code>'.htmlspecialchars((string) $operation->state, ENT_QUOTES, 'UTF-8').'</code>';
        if (filled($operation->chat_id)) {
            $adminMessage .= "\nChat ID: <code>".htmlspecialchars((string) $operation->chat_id, ENT_QUOTES, 'UTF-8').'</code>';
        }
        if (filled($operation->client_id)) {
            $adminMessage .= "\nClient ID: <code>".htmlspecialchars((string) $operation->client_id, ENT_QUOTES, 'UTF-8').'</code>';
        } elseif (filled($operation->username)) {
            $adminMessage .= "\nReserved username: <code>".htmlspecialchars((string) $operation->username, ENT_QUOTES, 'UTF-8').'</code>';
        }
        $adminMessage .= "\nبررسی پنل الزامی است؛ POST مجدد انجام ندهید.";

        try {
            $adminIds = array_merge(
                $this->settings->adminIds(),
                Admin::query()->whereNotNull('chat_id')->pluck('chat_id')->all(),
            );
        } catch (\Throwable) {
            try {
                $adminIds = $this->settings->adminIds();
            } catch (\Throwable) {
                $adminIds = [];
            }
        }
        foreach (array_unique(array_filter($adminIds, static fn ($id): bool => (string) $id !== '')) as $adminId) {
            try {
                $this->telegram->sendMessage((string) $adminId, $adminMessage, ['parse_mode' => 'HTML']);
            } catch (\Throwable) {
                // The durable manual-review row remains visible in Admin UI.
            }
        }
    }

    /** @return array<string, mixed> */
    private function clientSnapshot(array $remote, ?LocalPlan $plan = null): array
    {
        $planData = $remote['plans'][0] ?? [];

        return [
            'count_of_devices' => (int) ($remote['count_of_devices'] ?? $plan?->devices ?? 1),
            'username' => (string) ($remote['username'] ?? ''),
            'password' => (string) ($remote['password'] ?? ''),
            'plan_status' => Client::planStatusFromPlans($remote['plans'] ?? []),
            'expire_date' => $planData['expire_date'] ?? null,
        ];
    }

    private function notifyRenewedWithoutDetails(Client $client): void
    {
        try {
            $this->telegram->sendMessage((string) $client->chat_id, '🔄 تمدید سرویس با موفقیت انجام شد؛ دریافت جزئیات پنل موقتاً ممکن نبود. لینک و وضعیت سرویس را از بخش حساب کاربری بررسی کنید.');
        } catch (\Throwable) {
            // The remote renewal is already confirmed.
        }
        try {
            $this->postConfig->send((string) $client->chat_id, 'renew', ['username' => (string) $client->username]);
        } catch (\Throwable) {
            // Optional post-config notification.
        }
    }

    private function lifecyclePanelError(int $panelId, bool $requireActive = false): ?string
    {
        $panel = Panel::query()->find($panelId);
        if ($panel === null) {
            return 'پنل محلی پیدا نشد.';
        }
        if ($requireActive && ! $panel->is_active) {
            return 'پنل محلی غیرفعال است.';
        }

        try {
            $this->panels->accountDriver($panelId);
        } catch (\Throwable $exception) {
            return $exception->getMessage();
        }

        return null;
    }
}
