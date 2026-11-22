<?php

declare(strict_types=1);

namespace App\Services\Connectix;

use App\Exceptions\ConnectixApiException;
use App\Models\Client;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Panels\LocalPanelAccountService;
use App\Services\Panels\PanelNodeService;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client for the Connectix seller panel API.
 *
 * Adapter for the v8 Connectix Seller External API. Endpoints live under
 * /externel/v1 and use a seller API bearer token (not seller email/password).
 * The normalizers keep the Laravel domain services independent of the
 * external API's renamed fields.
 *
 * The legacy calls disabled TLS peer verification in several places. That is
 * not reproduced: verification is on by default and can only be disabled
 * through CONNECTIX_VERIFY_TLS for troubleshooting.
 *
 * @see https://connectix.vip
 */
class ConnectixService
{
    /** Seller account ids that failed during this request; do not keep waiting on them. */
    private array $downAccounts = [];

    /** @var array<int, array<string, mixed>> Seller plan catalogue memoized per account. */
    private array $sellerPlansByAccount = [];

    /** @var array<int, resource> Half-open breaker locks held until the request finishes. */
    private array $probeLocks = [];

    private ?int $lastAccountId = null;

    private readonly ConnectixAccountService $accounts;

    private readonly LocalPanelAccountService $localPanels;

    public function __construct(?ConnectixAccountService $accounts = null, ?LocalPanelAccountService $localPanels = null)
    {
        // Keep direct construction used by the standalone plan-title parser
        // tests/legacy callers while Laravel still injects the service.
        $this->accounts = $accounts ?? new ConnectixAccountService;
        $this->localPanels = $localPanels ?? new LocalPanelAccountService(new PanelNodeService);
    }

    // -----------------------------------------------------------------
    // Clients
    // -----------------------------------------------------------------

    /**
     * Full client record, including its plans.
     *
     * Port of `getClientData()`. Returns null when the panel reports no client
     * or answers with an error envelope.
     *
     * @return array<string, mixed>|null
     *
     * @throws ConnectixApiException
     */
    public function getClientData(string $clientId): ?array
    {
        if ($this->localPanels->parseClientId($clientId) !== null || preg_match('/^BN\d+$/', $clientId) === 1) {
            return $this->localPanels->get($clientId);
        }

        $payload = $this->get('clients/show', ['id' => $clientId]);

        $client = $payload['client'] ?? null;

        if (! is_array($client)) {
            Log::warning('Connectix returned no client record.', ['client_id' => $clientId]);

            return null;
        }

        return $this->normalizeClient($client);
    }

    /**
     * Find a client by its Connectix username.
     *
     * Port of `getClientByUsername()`, which returns the first match.
     *
     * @return array<string, mixed>|null
     *
     * @throws ConnectixApiException
     */
    public function getClientByUsername(string $username): ?array
    {
        $local = Client::query()->where('username', $username)->first();
        if ($local !== null && ($this->localPanels->parseClientId((string) $local->id) !== null || preg_match('/^BN\d+$/', (string) $local->id) === 1)) {
            return $this->getClientData((string) $local->id);
        }

        $payload = $this->get('clients', ['username' => $username]);
        $rows = $payload['clients']['data'] ?? [];

        if (! is_array($rows)) {
            return null;
        }

        foreach ($rows as $row) {
            if (is_array($row) && strcasecmp((string) ($row['username'] ?? ''), $username) === 0) {
                $this->rememberClientOwner($row);

                return $this->normalizeClient($row);
            }
        }

        $first = $rows[0] ?? null;

        if (is_array($first)) {
            $this->rememberClientOwner($first);
        }

        return is_array($first) ? $this->normalizeClient($first) : null;
    }

    /**
     * Create a client together with its first plan.
     *
     * Port of `createClient()`. The random five character password is
     * generated here, exactly as legacy did with `rand(0, 35)`.
     *
     * @return array<string, mixed> The decoded response, containing `client_id`.
     *
     * @throws ConnectixApiException
     */
    public function createClient(
        ?string $name,
        string|int $chatId,
        ?string $telegramUsername,
        string $planId,
        ?string $password = null,
        ?int $originPanelId = null,
        ?string $planTitle = null,
        bool $pinOriginSeller = false,
        ?int $paymentId = null,
    ): array {
        if (preg_match('/^L\d+$/', $planId) === 1) {
            return $this->localPanels->create($planId, $chatId, $paymentId);
        }

        $password ??= $this->generatePassword();

        $body = [
            'password' => $password,
            'plan_id' => $planId,
            'enable_plan_after_first_login' => 1,
        ];

        if ($telegramUsername !== null && $telegramUsername !== '') {
            $body['telegram_id'] = $telegramUsername;
        }
        if ($name !== null && $name !== '') {
            $body['name'] = $name;
        }
        if ((string) $chatId !== '') {
            $body['chat_id'] = (string) $chatId;
        }

        return $this->postMultipart('clients/store', $body, $originPanelId, $planTitle, $pinOriginSeller);
    }

    /**
     * Attach a plan to an existing client, which is how a renewal works.
     *
     * Port of `updateClient()`, which despite its name calls `clients/add-plan`.
     *
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    public function addPlanToClient(string $clientId, string $planId, ?int $originPanelId = null, ?string $planTitle = null): array
    {
        if ($this->localPanels->parseClientId($clientId) !== null || preg_match('/^BN\d+$/', $clientId) === 1) {
            return $this->localPanels->renew($clientId, $planId);
        }

        return $this->post('clients/add-plan', [
            'id' => $clientId,
            'plan_id' => $planId,
        ], $originPanelId, $planTitle);
    }

    /**
     * Update a client's editable credentials and Telegram linkage.
     *
     * Port of the inline cURL block in `addAccount()`.
     *
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    public function updateClientCredentials(
        string $clientId,
        string $password,
        int $countOfDevices,
        string|int $chatId,
        ?string $telegramUsername,
    ): array {
        if (preg_match('/^BN\d+$/', $clientId) === 1) {
            if ($password !== '') {
                throw new PanelDriverException('رمز عبور مستقل برای Bundle چندپنلی پشتیبانی نمی‌شود.', 409);
            }

            return $this->localPanels->updateBundleOwner($clientId, $chatId);
        }

        // Seller External API does not accept count_of_devices here; it is
        // controlled by the selected plan. Keep the argument for call-site
        // compatibility but deliberately do not send it.
        $body = ['id' => $clientId];
        if ($password !== '') {
            $body['password'] = $password;
        }
        if ((string) $chatId !== '') {
            $body['chat_id'] = is_numeric($chatId) ? (int) $chatId : $chatId;
        }
        if ($telegramUsername !== null && $telegramUsername !== '') {
            $body['telegram_id'] = $telegramUsername;
        }

        return $this->post('clients/update', $body);
    }

    /**
     * Delete a client from the panel.
     *
     * v8 Seller External API accepts `POST clients/delete` with the client id
     * under `id`; 404 is treated as already deleted, matching the legacy bot.
     *
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    public function deleteClient(string $clientId): array
    {
        if ($this->localPanels->parseClientId($clientId) !== null || preg_match('/^BN\d+$/', $clientId) === 1) {
            return $this->localPanels->delete($clientId);
        }

        try {
            $result = $this->post('clients/delete', ['id' => $clientId]);
            $this->forgetClientOwner($clientId);

            return $result;
        } catch (ConnectixApiException $e) {
            if ($e->statusCode() === 404) {
                $this->forgetClientOwner($clientId);

                return ['ok' => true, 'already_deleted' => true];
            }

            throw $e;
        }
    }

    /**
     * One page of the seller client list, used by the sync command.
     *
     * The v8 listing lives at `GET clients` and is paginated.
     *
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    public function listClients(int $page = 1): array
    {
        $poolReadable = false;
        try {
            $allAccounts = $this->accounts->all();
            $poolReadable = true;
            $accounts = $this->accounts->activeAccounts();
        } catch (\Throwable) {
            return $this->get('clients', ['page' => $page]);
        }

        $expectedActiveAccounts = count(array_filter($allAccounts, static fn (array $account): bool => (bool) ($account['is_active'] ?? false)));
        if ($expectedActiveAccounts !== count($accounts)) {
            throw new ConnectixApiException('One or more active Connectix seller tokens cannot be decrypted; client sync is deferred.', 'clients', 503);
        }

        if ($accounts === []) {
            throw new ConnectixApiException(
                $allAccounts !== [] || $poolReadable
                    ? 'No active Connectix seller account is configured.'
                    : 'The Connectix seller account pool is unavailable.',
                'clients',
            );
        }

        $usable = $this->usableAccounts($accounts);
        if ($usable === []) {
            throw ConnectixApiException::transport('clients', 'All Connectix seller accounts are temporarily unavailable.');
        }
        if (count($usable) !== count($accounts)) {
            throw ConnectixApiException::transport('clients', 'One or more Connectix seller accounts are in circuit-breaker cooldown; complete client sync is deferred.');
        }

        $rows = [];
        $owners = [];
        $seenIds = [];
        $total = 0;
        $failed = [];
        $lastFailure = null;
        $mergedPayload = null;

        try {
            foreach ($usable as $account) {
                try {
                    $payload = $this->sendWithToken(
                        'get',
                        'clients',
                        ['query' => ['page' => $page]],
                        (string) $account['token'],
                        true,
                        false,
                    );
                } catch (ConnectixApiException $exception) {
                    $lastFailure = $exception;
                    $this->markAccountFailure($account, $exception->statusCode() ?? 0);
                    $failed[] = (string) $account['name'];

                    continue;
                }

                $this->lastAccountId = (int) $account['id'];
                $this->markAccountRecovered($account);
                $mergedPayload ??= $payload;
                $clientEnvelope = is_array($payload['clients'] ?? null) ? $payload['clients'] : [];
                $accountRows = $clientEnvelope['data'] ?? null;
                if (! is_array($accountRows)) {
                    $failed[] = (string) $account['name'];
                    $lastFailure = new ConnectixApiException('Seller API returned an invalid client list.', 'clients', 502);

                    continue;
                }

                $total += (int) ($clientEnvelope['total'] ?? $payload['total_clients'] ?? count($accountRows));
                foreach ($accountRows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $id = trim((string) ($row['id'] ?? ''));
                    if ($id === '' || isset($seenIds[$id])) {
                        if ($id !== '' && isset($seenIds[$id]) && $owners[$id] !== (int) $account['id']) {
                            throw new ConnectixApiException(
                                'Seller API returned the same client id from multiple accounts; ownership is ambiguous and sync is deferred.',
                                'clients',
                                409,
                            );
                        }

                        continue;
                    }

                    $seenIds[$id] = true;
                    $rows[] = $row;
                    $owners[$id] = (int) $account['id'];
                }
            }

            if ($owners !== []) {
                try {
                    $this->accounts->rememberOwners($owners);
                } catch (\Throwable $e) {
                    throw new ConnectixApiException('Client list was fetched but seller ownership could not be persisted.', 'clients', 500, $e);
                }
            }
        } finally {
            $this->releaseProbeLocks();
        }

        if ($failed !== [] && $lastFailure !== null) {
            throw $lastFailure;
        }

        $mergedPayload ??= [];
        $mergedPayload['clients'] = array_merge(
            is_array($mergedPayload['clients'] ?? null) ? $mergedPayload['clients'] : [],
            ['data' => $rows, 'total' => $total],
        );
        $mergedPayload['total_clients'] = $total;
        $mergedPayload['_failed_accounts'] = $failed;

        return $mergedPayload;
    }

    /** Add days to one client plan; client_plan_id is not the seller plan id. */
    public function extendClientPlan(string $clientId, string $clientPlanId, int $days): array
    {
        if (preg_match('/^BN\d+$/', $clientId) === 1) {
            return $this->localPanels->extendDays($clientId, $days);
        }

        return $this->post('clients/extend-plan', [
            'id' => $clientId,
            'client_plan_id' => $clientPlanId,
            'extend_days' => $days,
        ]);
    }

    public function setClientActive(string $clientId, bool $active): array
    {
        if ($this->localPanels->parseClientId($clientId) !== null || preg_match('/^BN\d+$/', $clientId) === 1) {
            return $this->localPanels->setEnabled($clientId, $active);
        }

        return $this->post('clients/update-is-active', ['id' => $clientId, 'is_active' => $active]);
    }

    public function deleteClientPlan(string $clientId, string $clientPlanId): array
    {
        if (preg_match('/^BN\d+$/', $clientId) === 1) {
            return $this->localPanels->delete($clientId);
        }

        return $this->post('clients/delete-plan', ['id' => $clientId, 'client_plan_id' => $clientPlanId]);
    }

    public function updateClient(string $clientId, array $fields): array
    {
        if (preg_match('/^BN\d+$/', $clientId) === 1) {
            if (array_key_exists('chat_id', $fields)) {
                return $this->localPanels->updateBundleOwner($clientId, $fields['chat_id']);
            }

            throw new PanelDriverException('برای Bundle فقط تغییر مالکیت Telegram پشتیبانی می‌شود.', 409);
        }

        if (isset($fields['chat_id']) && is_numeric($fields['chat_id'])) {
            $fields['chat_id'] = (int) $fields['chat_id'];
        }

        return $this->post('clients/update', ['id' => $clientId] + $fields);
    }

    public function getSellerBalance(): array
    {
        return $this->get('seller/balance');
    }

    public function checkSellerPlanPrice(array $body, ?int $originPanelId = null): array
    {
        return $this->post('plans/check-price', $body, $originPanelId);
    }

    public function storeSellerPlan(array $body, ?int $originPanelId = null): array
    {
        return $this->post('plans/store', $body, $originPanelId);
    }

    public function deleteSellerPlan(string $planId): array
    {
        return $this->post('plans/delete', ['id' => $planId]);
    }

    // -----------------------------------------------------------------
    // Plans
    // -----------------------------------------------------------------

    /**
     * The full seller plan catalogue, including groups and periods.
     *
     * This is the single call behind every `getSellerPlans($type)` branch.
     *
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    public function getSellerPlansPayload(?int $originPanelId = null): array
    {
        $payload = $this->get('plans', ['is_archived' => 'false'], $originPanelId);
        $plans = $payload['plans'] ?? null;

        $originPanelId = $this->lastAccountId ?? $originPanelId ?? 0;

        // v8 can return grouped or flat seller plans. Preserve groups while
        // always fetching options: the plan builder needs both groups and periods.
        if (! is_array($plans) && is_array($payload['seller_plan_group'] ?? null)) {
            foreach ($payload['seller_plan_group'] as $groupIndex => $group) {
                if (! is_array($group) || ! is_array($group['seller_plans'] ?? null)) {
                    continue;
                }

                $payload['seller_plan_group'][$groupIndex]['seller_plans'] = array_map(
                    function (mixed $plan) use ($originPanelId): array {
                        $normalizedPlan = $this->normalizePlan(is_array($plan) ? $plan : []) + ['_panel_id' => $originPanelId];
                        $id = (string) ($normalizedPlan['id'] ?? '');
                        if ($id !== '') {
                            $this->sellerPlansByAccount[$originPanelId][$id] = $normalizedPlan;
                        }

                        return $normalizedPlan;
                    },
                    $group['seller_plans'],
                );
            }

            $plans = [];
            foreach ($payload['seller_plan_group'] as $group) {
                foreach ((array) ($group['seller_plans'] ?? []) as $plan) {
                    if (is_array($plan)) {
                        $plans[] = $plan;
                    }
                }
            }
        } elseif (! is_array($plans)) {
            throw new ConnectixApiException('The Seller API returned an invalid plan catalogue.', 'plans');
        } else {
            $normalized = array_map(fn (mixed $plan): array => $this->normalizePlan(is_array($plan) ? $plan : []) + ['_panel_id' => $originPanelId], $plans);
            foreach ($normalized as $plan) {
                $id = (string) ($plan['id'] ?? '');
                if ($id !== '') {
                    $this->sellerPlansByAccount[$originPanelId][$id] = $plan;
                }
            }
            $payload['seller_plan_group'] = [['seller_plans' => $normalized]];
        }
        $groups = [];
        $periods = [];

        try {
            $options = $this->get('plans/options', [], $originPanelId);
            foreach (($options['groups'] ?? []) as $group) {
                if (is_array($group) && isset($group['id'])) {
                    $groups[] = [
                        'id' => $group['id'],
                        'name' => (string) ($group['name'] ?? ''),
                        'fa_name' => $group['fa_name'] ?? null,
                    ];
                }
            }
            foreach (($options['credit_times'] ?? []) as $period) {
                if (! is_array($period)) {
                    continue;
                }
                $period['days_count'] = $this->periodDays($period);
                $periods[] = $period;
            }
        } catch (ConnectixApiException $e) {
            Log::warning('Connectix plan options are unavailable; deriving groups from the catalogue.', [
                'status' => $e->statusCode(),
            ]);
        }

        if ($groups === []) {
            foreach ((array) ($payload['groups'] ?? []) as $group) {
                if (is_array($group) && isset($group['name'])) {
                    $groups[] = [
                        'id' => $group['id'] ?? $group['name'],
                        'name' => (string) $group['name'],
                        'fa_name' => $group['fa_name'] ?? null,
                    ];
                }
            }
        }

        if ($groups === []) {
            foreach ($plans as $plan) {
                $group = is_array($plan['group'] ?? null) ? $plan['group'] : [];
                if (isset($group['id']) && ! collect($groups)->contains('id', $group['id'])) {
                    $groups[] = ['id' => $group['id'], 'name' => (string) ($group['name'] ?? ''), 'fa_name' => $group['fa_name'] ?? null];
                }
            }
        }

        return [
            'seller_plan_group' => $payload['seller_plan_group'] ?? [['seller_plans' => $normalized ?? []]],
            'groups' => $groups,
            'periods' => $periods,
            '_panel_id' => $originPanelId,
        ];
    }

    // -----------------------------------------------------------------
    // Coupons
    // -----------------------------------------------------------------

    /**
     * Coupons configured on the seller panel.
     *
     * Port of `checkCoupon()`; filtering by code happens in CouponService.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws ConnectixApiException
     */
    public function getCoupons(): array
    {
        $payload = $this->get('coupons');

        $coupons = $payload['coupons'] ?? [];

        if (! is_array($coupons)) {
            return [];
        }

        return array_values(array_map(function (mixed $coupon): array {
            if (! is_array($coupon)) {
                return [];
            }
            $coupon['plans_ids'] = is_array($coupon['plan_ids'] ?? null) ? $coupon['plan_ids'] : ($coupon['plans_ids'] ?? []);
            if (! array_key_exists('start_date_text', $coupon)) {
                $coupon['start_date_text'] = $this->couponDate($coupon['start_date'] ?? null);
            }
            if (! array_key_exists('end_date_text', $coupon)) {
                $coupon['end_date_text'] = $this->couponDate($coupon['end_date'] ?? null);
            }

            return $coupon;
        }, $coupons));
    }

    // -----------------------------------------------------------------
    // Authentication
    // -----------------------------------------------------------------

    /**
     * Deprecated compatibility method. v8 requires an API token issued by the
     * seller account UI and has no email/password login endpoint.
     *
     * @throws ConnectixApiException
     */
    public function login(string $email, string $password): string
    {
        throw new ConnectixApiException(
            'Seller External API v8 does not support email/password login; obtain an API token from the seller panel.',
            'auth/login',
        );
    }

    // -----------------------------------------------------------------
    // Wallets
    // -----------------------------------------------------------------

    /**
     * Legacy Telegram wallet import is unavailable in v8 Seller External API.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws ConnectixApiException
     */
    public function listWallets(): array
    {
        throw new ConnectixApiException('Seller External API v8 does not expose legacy Telegram wallet import.', 'telegram-wallets');
    }

    /**
     * One wallet with its transactions.
     *
     * @return array<string, mixed>|null
     *
     * @throws ConnectixApiException
     */
    public function getWallet(string $walletId, string $status = 'All'): ?array
    {
        throw new ConnectixApiException('Seller External API v8 does not expose legacy Telegram wallet details.', 'telegram-wallets');
    }

    // -----------------------------------------------------------------
    // Seller
    // -----------------------------------------------------------------

    /**
     * Removed seller-data endpoint. Use getSellerBalance() for v8 account details.
     *
     * @return array<string, mixed>|null
     *
     * @throws ConnectixApiException
     */
    public function getSellerData(): ?array
    {
        throw new ConnectixApiException('Seller External API v8 does not expose seller-data; use seller/balance.', 'seller-data');
    }

    /**
     * Whether a bearer token is accepted by the v8 Seller External API.
     * The balance payload is not interpreted; HTTP 200 with valid JSON is enough.
     *
     * This is the one endpoint that authenticates with a caller-supplied token
     * instead of the configured one, hence the separate path.
     */
    public function verifySellerToken(string $token): bool
    {
        try {
            $this->send('get', 'seller/balance', ['query' => []], $token);
        } catch (ConnectixApiException $e) {
            Log::warning('Seller token could not be verified on the panel.', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        // v8's verifyToken contract is HTTP 200 + valid JSON; the balance
        // payload fields are informational and may evolve independently.
        return true;
    }

    /**
     * Deprecated: v8 stores Telegram bot settings locally and has no remote endpoint.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    public function storeTelegramBot(array $body): array
    {
        throw new ConnectixApiException('Seller External API v8 does not support remote Telegram bot configuration.', 'telegram-bot');
    }

    /**
     * Deprecated: v8 does not expose a remote Telegram bot configuration endpoint.
     *
     * @return array{
     *     bot: array<string, mixed>,
     *     telegram_messages: array<string, string>
     * }
     *
     * @throws ConnectixApiException
     */
    public function getTelegramBotConfig(): array
    {
        throw new ConnectixApiException('Seller External API v8 does not expose remote Telegram bot configuration.', 'telegram-bot');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    public function updateTelegramBot(array $body): array
    {
        throw new ConnectixApiException('Seller External API v8 does not support remote Telegram bot configuration.', 'telegram-bot/update-bot');
    }

    // -----------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------

    /**
     * Five lowercase alphanumeric characters, matching legacy `createClient()`.
     */
    private function generatePassword(): string
    {
        $characters = '0123456789abcdefghijklmnopqrstuvwxyz';
        $password = '';

        for ($i = 0; $i < 5; $i++) {
            $password .= $characters[random_int(0, strlen($characters) - 1)];
        }

        return $password;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    private function get(string $endpoint, array $query = [], ?int $originPanelId = null): array
    {
        return $this->send('get', $endpoint, ['query' => $query], originPanelId: $originPanelId);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    private function post(string $endpoint, array $body, ?int $originPanelId = null, ?string $planTitle = null): array
    {
        return $this->send('post', $endpoint, ['json' => $body], null, true, $originPanelId, $planTitle);
    }

    /** @param array<string, scalar|null> $body
     * @return array<string, mixed>
     */
    private function postMultipart(string $endpoint, array $body, ?int $originPanelId = null, ?string $planTitle = null, bool $pinOriginSeller = false): array
    {
        return $this->send('multipart', $endpoint, ['multipart' => $body], null, true, $originPanelId, $planTitle, $pinOriginSeller);
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  string|null  $token  Overrides the configured bearer token.
     * @param  bool  $authenticated  False for the endpoints that are called before
     *                               a token exists, such as the login itself.
     * @param  int|null  $originPanelId  Seller account that supplied the selected plan id.
     * @param  string|null  $planTitle  Selected plan title, used when translating ids across sellers.
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    private function send(
        string $verb,
        string $endpoint,
        array $options,
        ?string $token = null,
        bool $authenticated = true,
        ?int $originPanelId = null,
        ?string $planTitle = null,
        bool $pinOriginSeller = false,
    ): array {
        // Explicit tokens are used by setup/test actions and must never silently
        // fall through to another seller account.
        if ($token !== null || ! $authenticated) {
            return $this->sendWithToken($verb, $endpoint, $options, $token, $authenticated, true);
        }

        $poolReadable = false;
        $hasStoredAccounts = false;
        try {
            $hasStoredAccounts = $this->accounts->all() !== [];
            $poolReadable = true;
            $accounts = $this->accounts->activeAccounts();
        } catch (\Throwable $e) {
            Log::warning('Connectix seller account pool is unavailable; falling back to the legacy token.', [
                'error' => $e->getMessage(),
            ]);
            $accounts = [];
        }

        // Preserve old installations until their seller token is moved into
        // the account pool. A configured legacy token is a single-account mode.
        if ($accounts === [] && $poolReadable) {
            throw new ConnectixApiException(
                $hasStoredAccounts
                    ? 'All configured Connectix seller accounts are inactive or unavailable.'
                    : 'No Connectix seller account is configured.',
                $endpoint,
            );
        }

        if ($accounts === []) {
            $legacyToken = trim((string) config('connectix_bot.connectix.token', ''));
            if ($legacyToken === '') {
                throw new ConnectixApiException('No active Connectix seller account is configured.', $endpoint);
            }

            $this->lastAccountId = 0;

            return $this->sendWithToken($verb, $endpoint, $options, $legacyToken, true, true);
        }

        $path = ltrim($endpoint, '/');
        $query = (array) ($options['query'] ?? []);
        $body = (array) ($options['json'] ?? $options['multipart'] ?? []);
        $clientId = trim((string) ($query['id'] ?? $body['id'] ?? ''));
        $clientScoped = $clientId !== '' || ($path === 'clients' && isset($query['username']));
        $pinned = (in_array($path, ['plans', 'plans/check-price', 'plans/store', 'plans/delete'], true) && $originPanelId !== null)
            || ($pinOriginSeller && in_array($path, ['clients/store', 'clients/add-plan'], true) && $originPanelId !== null)
            || ($path === 'plans/options' && $originPanelId !== null);

        if ($pinned) {
            $target = $originPanelId !== null
                ? collect($accounts)->first(static fn (array $account): bool => (int) $account['id'] === $originPanelId)
                : reset($accounts);
            if (! is_array($target)) {
                throw new ConnectixApiException('The seller account that supplied the custom plan metadata is no longer active.', $path, 503);
            }
            $accounts = [$target];
        } elseif ($clientId !== '') {
            try {
                $owner = $this->accounts->ownerMap([$clientId])[$clientId] ?? 0;
            } catch (\Throwable $e) {
                throw new ConnectixApiException(
                    'Unable to resolve the owning Connectix seller account for this client.',
                    $path,
                    503,
                    $e,
                );
            }
            if ($owner > 0) {
                $ownerAccount = collect($accounts)->first(
                    static fn (array $account): bool => (int) $account['id'] === (int) $owner,
                );

                // Client ids may collide between independent seller accounts.
                // Once ownership is known, never issue that id to another
                // seller, even when the owner is disabled or in cooldown.
                if (! is_array($ownerAccount)) {
                    throw new ConnectixApiException(
                        'The owning Connectix seller account is inactive or unavailable; client operation is deferred.',
                        $path,
                        503,
                    );
                }

                $accounts = [$ownerAccount];
            }
        }

        $usable = $this->usableAccounts($accounts);
        if ($usable === []) {
            throw ConnectixApiException::transport($path, 'All Connectix seller accounts are temporarily unavailable.');
        }

        // Every POST is a write. Even delete is only idempotent within one
        // seller account; an ambiguous result must not target a different
        // seller that may have a colliding client id.
        $strictWrite = strtoupper($verb) !== 'GET';
        $isPlanWrite = in_array($path, ['clients/store', 'clients/add-plan'], true) && isset($body['plan_id']);
        $firstFailure = null;
        $lastFailure = null;

        try {
            foreach ($usable as $index => $account) {
                $more = $index < count($usable) - 1;
                $accountId = (int) $account['id'];
                $requestOptions = $options;

                if ($isPlanWrite && count($accounts) > 1) {
                    $targetPlanId = $this->translatePlanId(
                        (string) $body['plan_id'],
                        $originPanelId,
                        $planTitle,
                        $account,
                        $accounts,
                    );

                    if ($targetPlanId === null) {
                        Log::notice('Connectix failover skipped a seller account because the selected plan is unavailable there.', [
                            'panel_id' => $accountId,
                            'endpoint' => $path,
                        ]);

                        continue;
                    }

                    $requestBody = $body;
                    $requestBody['plan_id'] = $targetPlanId;
                    $requestOptions = array_key_exists('multipart', $options)
                        ? ['multipart' => $requestBody]
                        : ['json' => $requestBody];
                }

                try {
                    $payload = $this->sendWithToken(
                        $verb,
                        $path,
                        $requestOptions,
                        (string) $account['token'],
                        true,
                        count($accounts) === 1,
                    );
                } catch (ConnectixApiException $exception) {
                    $lastFailure = $exception;
                    $status = $exception->statusCode();
                    $this->markAccountFailure($account, $status ?? 0);

                    if ($firstFailure === null && ($status === null || $status >= 500 || in_array($status, [401, 408, 429], true))) {
                        $firstFailure = $exception;
                    }

                    if ($more && $this->shouldFailover($exception, $path, $clientScoped, $strictWrite)) {
                        Log::notice('Connectix seller account failed; trying the next configured account.', [
                            'panel_id' => $accountId,
                            'endpoint' => $path,
                            'status' => $status,
                        ]);

                        continue;
                    }

                    if ($status === 404 && $firstFailure !== null) {
                        throw $firstFailure;
                    }

                    throw $exception;
                }

                $this->lastAccountId = $accountId;
                $this->markAccountRecovered($account);

                // Username search is account-wide: an empty page is not a
                // definitive miss until every active seller was checked.
                if ($path === 'clients' && isset($query['username'])
                    && empty($payload['clients']['data']) && $more) {
                    continue;
                }

                $createdId = trim((string) ($payload['client_id'] ?? ''));
                if ($path === 'clients/store' && $createdId !== '') {
                    try {
                        $this->accounts->rememberOwners([$createdId => $accountId]);
                    } catch (\Throwable $e) {
                        Log::critical('Connectix client was created but its seller ownership could not be persisted; manual review is required.', [
                            'client_id' => $createdId,
                            'panel_id' => $accountId,
                            'error' => $e->getMessage(),
                        ]);
                        throw new ConnectixApiException('Client was created but its seller ownership could not be persisted; manual review is required.', 'clients/store', 500, $e);
                    }
                } elseif ($clientScoped && $clientId !== '') {
                    try {
                        $this->accounts->rememberOwners([$clientId => $accountId]);
                    } catch (\Throwable $e) {
                        Log::critical('Connectix client operation succeeded but its seller ownership could not be persisted.', [
                            'client_id' => $clientId,
                            'panel_id' => $accountId,
                            'error' => $e->getMessage(),
                        ]);
                        throw new ConnectixApiException('Client operation succeeded but its seller ownership could not be persisted.', $path, 500, $e);
                    }
                }

                return $payload;
            }
        } finally {
            $this->releaseProbeLocks();
        }

        if ($lastFailure !== null) {
            if ($lastFailure->statusCode() === 404 && $firstFailure !== null) {
                throw $firstFailure;
            }

            throw $lastFailure;
        }

        throw new ConnectixApiException('The selected plan is not available on any active Connectix seller account.', $path, 422);
    }

    /** @param array<string, mixed> $options @return array<string, mixed> */
    private function sendWithToken(
        string $verb,
        string $endpoint,
        array $options,
        ?string $token,
        bool $authenticated,
        bool $retryGet,
    ): array {
        $bearer = $token ?? config('connectix_bot.connectix.token');

        if ($authenticated && blank($bearer)) {
            throw new ConnectixApiException('Connectix panel token is not configured.', $endpoint);
        }

        $request = $authenticated ? $this->client()->withToken((string) $bearer) : $this->client();

        if ($verb === 'get' && $retryGet) {
            $request = $request->retry(
                max(1, (int) config('connectix_bot.connectix.get_attempts', 3)),
                500,
                static fn (\Throwable $e): bool => $e instanceof ConnectionException,
                false,
            );
        }

        try {
            $response = match ($verb) {
                'get' => $request->get($this->url($endpoint), $options['query'] ?? []),
                'multipart' => $request->asMultipart()->post($this->url($endpoint), $options['multipart'] ?? []),
                default => $request->post($this->url($endpoint), $options['json'] ?? []),
            };
        } catch (ConnectionException $e) {
            Log::error('Connectix API transport failure.', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            throw ConnectixApiException::transport($endpoint, $e->getMessage(), $e);
        }

        return $this->decode($endpoint, $response);
    }

    private function shouldFailover(ConnectixApiException $exception, string $path, bool $clientScoped, bool $strictWrite): bool
    {
        $status = $exception->statusCode();

        if ($status === null) {
            return ! $strictWrite || $exception->isProvenNotSent();
        }

        if ($status === 0 || $status >= 500) {
            // A proxy 502/503 is still not proof that the upstream did not
            // commit a write. Only GET/idempotent operations may fail over on
            // a server-side error; POST writes require proven pre-send failure
            // or an explicit 4xx rejection handled below.
            return ! $strictWrite;
        }

        if ($status === 408) {
            return ! $strictWrite;
        }

        if (in_array($status, [401, 429], true)) {
            return true;
        }

        if ($status === 404 && $clientScoped) {
            return true;
        }

        return in_array($status, [402, 403], true) && $path === 'clients/store';
    }

    /** @param array<int, array<string, mixed>> $accounts @return array<int, array<string, mixed>> */
    private function usableAccounts(array $accounts): array
    {
        $usable = [];
        $now = now()->timestamp;

        foreach ($accounts as $account) {
            $id = (int) ($account['id'] ?? 0);
            if (isset($this->downAccounts[$id]) || trim((string) ($account['token'] ?? '')) === '') {
                continue;
            }

            $extra = (array) ($account['extra'] ?? []);
            if (! empty($extra['breaker_open'])) {
                $age = $now - (int) ($extra['last_fail_at'] ?? 0);
                if ($age < 20 || ! $this->acquireProbe($id)) {
                    continue;
                }
            }

            $usable[] = $account;
        }

        return $usable;
    }

    private function acquireProbe(int $accountId): bool
    {
        if (isset($this->probeLocks[$accountId])) {
            return true;
        }

        $directory = storage_path('framework/cache/connectix-probes');
        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            return false;
        }

        $handle = @fopen($directory.DIRECTORY_SEPARATOR.'seller-'.$accountId.'.lock', 'c');
        if ($handle === false) {
            return false;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->probeLocks[$accountId] = $handle;

        return true;
    }

    private function releaseProbeLocks(): void
    {
        foreach ($this->probeLocks as $handle) {
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }

        $this->probeLocks = [];
    }

    /** @param array<string, mixed> $account */
    private function markAccountFailure(array $account, int $status): void
    {
        $id = (int) ($account['id'] ?? 0);
        if ($id <= 0 || ! ($status === 0 || $status >= 500 || in_array($status, [401, 408, 429], true))) {
            return;
        }

        // Auth failures and throttling must also leave the hot path: otherwise
        // every new request keeps hitting a seller that has already rejected
        // its credential or rate-limited this client.
        $outage = $status === 0 || $status >= 500 || in_array($status, [401, 408, 429], true);
        if ($outage) {
            $this->downAccounts[$id] = true;
        }

        $accountExtra = (array) ($account['extra'] ?? []);
        $wasOpen = ! empty($accountExtra['breaker_open']);
        $age = now()->timestamp - (int) ($accountExtra['last_fail_at'] ?? 0);
        if (($outage && $wasOpen && $age < 3) || (! $outage && $age < 20)) {
            return;
        }

        $extra = [
            'last_fail_at' => now()->timestamp,
            'last_fail_code' => $status,
        ];
        if ($outage) {
            $extra['breaker_open'] = true;
        }

        try {
            $this->accounts->updateExtra($id, $extra);
        } catch (\Throwable $e) {
            Log::warning('Connectix circuit-breaker state could not be persisted.', [
                'panel_id' => $id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($outage && ! $wasOpen) {
            Log::critical('A Connectix seller account is unavailable; its circuit breaker has opened.', [
                'panel_id' => $id,
                'http_status' => $status,
            ]);
        }
    }

    /** @param array<string, mixed> $account */
    private function markAccountRecovered(array $account): void
    {
        $id = (int) ($account['id'] ?? 0);
        $accountExtra = (array) ($account['extra'] ?? []);
        if ($id <= 0 || empty($accountExtra['breaker_open'])) {
            return;
        }

        $extra = [
            'breaker_open' => false,
            'recovered_at' => now()->timestamp,
        ];
        try {
            $this->accounts->updateExtra($id, $extra);
        } catch (\Throwable $e) {
            Log::warning('Connectix circuit-breaker recovery state could not be persisted.', [
                'panel_id' => $id,
                'error' => $e->getMessage(),
            ]);
        }
        Log::info('A Connectix seller account recovered; its circuit breaker was closed.', ['panel_id' => $id]);
    }

    /**
     * Translate a plan id from the catalogue's seller to the target seller by
     * exact normalized title. A missing plan skips that target account.
     *
     * @param  array<string, mixed>  $target
     * @param  array<int, array<string, mixed>>  $accounts
     */
    private function translatePlanId(
        string $planId,
        ?int $originPanelId,
        ?string $planTitle,
        array $target,
        array $accounts,
    ): ?string {
        $originPanelId ??= (int) ($accounts[0]['id'] ?? 0);
        $targetPanelId = (int) ($target['id'] ?? 0);
        if ($originPanelId <= 0 || $targetPanelId === $originPanelId) {
            return $planId;
        }

        $title = trim((string) $planTitle);
        if ($title === '') {
            $origin = $this->sellerPlansByAccount[$originPanelId][$planId] ?? null;
            $title = trim((string) ($origin['title'] ?? $origin['name'] ?? ''));
        }

        if ($title === '') {
            $originAccount = collect($accounts)->firstWhere('id', $originPanelId);
            if (is_array($originAccount)) {
                $originPlans = $this->plansForAccount($originAccount);
                $origin = collect($originPlans)->first(fn (array $plan): bool => (string) ($plan['id'] ?? '') === $planId);
                $title = trim((string) ($origin['title'] ?? $origin['name'] ?? ''));
            }
        }

        if ($title === '') {
            // Never assume numeric/string seller plan ids are portable across
            // accounts. Without the origin title there is no safe translation.
            return null;
        }

        foreach ($this->plansForAccount($target) as $plan) {
            $candidate = trim((string) ($plan['title'] ?? $plan['name'] ?? ''));
            if ($candidate !== '' && mb_strtolower($candidate) === mb_strtolower($title)) {
                return (string) ($plan['id'] ?? '');
            }
        }

        return null;
    }

    /** @param array<string, mixed> $account @return array<int, array<string, mixed>> */
    private function plansForAccount(array $account): array
    {
        $id = (int) ($account['id'] ?? 0);
        if (isset($this->sellerPlansByAccount[$id])) {
            return $this->sellerPlansByAccount[$id];
        }

        try {
            $payload = $this->sendWithToken(
                'get',
                'plans',
                ['query' => ['is_archived' => 'false']],
                (string) $account['token'],
                true,
                false,
            );
        } catch (ConnectixApiException $exception) {
            $this->markAccountFailure($account, $exception->statusCode() ?? 0);

            return $this->sellerPlansByAccount[$id] = [];
        }

        $this->markAccountRecovered($account);
        $plans = [];
        if (is_array($payload['seller_plan_group'] ?? null)) {
            foreach ($payload['seller_plan_group'] as $group) {
                foreach ((array) ($group['seller_plans'] ?? []) as $plan) {
                    if (is_array($plan)) {
                        $plans[] = $this->normalizePlan($plan) + ['_panel_id' => $id];
                    }
                }
            }
        } elseif (is_array($payload['plans'] ?? null)) {
            $plans = array_map(
                fn (array $plan): array => $this->normalizePlan($plan) + ['_panel_id' => $id],
                array_values(array_filter($payload['plans'], 'is_array')),
            );
        }

        $this->sellerPlansByAccount[$id] = $plans;

        return $plans;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    private function decode(string $endpoint, Response $response): array
    {
        $payload = $response->json();

        if ($response->failed() || ! is_array($payload)) {
            $exception = ConnectixApiException::fromResponse(
                $endpoint,
                $response->status(),
                $response->body()
            );

            Log::error('Connectix API call failed.', [
                'endpoint' => $endpoint,
                'status' => $response->status(),
            ]);

            throw $exception;
        }

        return $payload;
    }

    private function client(): PendingRequest
    {
        return Http::acceptJson()
            ->withHeaders([
                'User-Agent' => (string) config('connectix_bot.connectix.user_agent'),
            ])
            ->connectTimeout((int) config('connectix_bot.connectix.connect_timeout'))
            ->timeout((int) config('connectix_bot.connectix.timeout'))
            ->withOptions([
                'verify' => (bool) config('connectix_bot.connectix.verify_tls', true),
            ]);
    }

    private function url(string $endpoint): string
    {
        $base = rtrim((string) config('connectix_bot.connectix.base_url'), '/');
        $parts = parse_url($base);

        // Existing .env files may still pin the v6 host. Preserve the setting
        // name but transparently move that official host to the v8 API root.
        if (($parts['host'] ?? '') === 'api.connectix.vip' && in_array($parts['path'] ?? '', ['', '/', '/v1/seller'], true)) {
            $base = 'https://seller-api.connectix.vip/externel/v1';
        }

        return $base.'/'.ltrim($endpoint, '/');
    }

    /** @param array<string, mixed> $client
     * @return array<string, mixed>
     */
    private function normalizeClient(array $client): array
    {
        $client['id'] = (string) ($client['id'] ?? $client['client_id'] ?? '');
        $client['username'] = (string) ($client['username'] ?? '');
        $client['password'] = (string) ($client['password'] ?? '');
        $client['count_of_devices'] = (int) ($client['count_of_devices'] ?? 0);

        $plans = $client['plans'] ?? [];
        if (is_array($plans)) {
            $client['plans'] = array_map(function (mixed $plan): array {
                if (! is_array($plan)) {
                    return [];
                }

                return $this->normalizeClientPlan($plan);
            }, $plans);
            usort($client['plans'], static fn (array $a, array $b): int => ((int) ! empty($b['is_active'])) <=> ((int) ! empty($a['is_active'])));
        }

        if (is_array($client['active_plan'] ?? null)) {
            $client['active_plan'] = $this->normalizeClientPlan($client['active_plan']);
        }
        if (array_key_exists('expire_date', $client)) {
            $client['expire_date'] = $this->formatDate($client['expire_date']);
        }

        return $client;
    }

    /** @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function normalizePlan(array $plan): array
    {
        $group = is_array($plan['group'] ?? null) ? $plan['group'] : [];
        $translations = is_array($plan['group_name_translations'] ?? null)
            ? $plan['group_name_translations']
            : [];
        $groupName = (string) ($group['name'] ?? $plan['group_name'] ?? $translations['en'] ?? '');
        $plan['group_name'] = $groupName;
        $plan['name'] = (string) ($plan['title'] ?? $plan['name'] ?? '');
        $plan['group_name_translations'] = [
            'en' => $groupName,
            'fa' => (string) ($group['fa_name'] ?? $translations['fa'] ?? ''),
        ];
        $plan['title'] = (string) ($plan['title'] ?? $plan['name'] ?? '');
        $plan['count_of_devices'] = (int) ($plan['count_of_devices'] ?? 0);
        $plan['sell_price'] = (string) ($plan['sell_price'] ?? $plan['price'] ?? '0');
        $plan['is_displayed_in_robot'] = (bool) ($plan['is_displayed_in_robot'] ?? true);

        return $plan;
    }

    private function periodDays(array $period): int
    {
        if (isset($period['days_count'])) {
            return (int) $period['days_count'];
        }

        $value = (int) ($period['period'] ?? $period['value'] ?? $period['count'] ?? 0);
        $unit = strtolower((string) ($period['period_unit'] ?? $period['unit'] ?? $period['type'] ?? ''));

        return match ($unit) {
            'days', 'day', 'd' => $value,
            'weeks', 'week', 'w' => $value * 7,
            'years', 'year', 'y' => $value * 365,
            default => $value * 30,
        };
    }

    /** @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function normalizeClientPlan(array $plan): array
    {
        $plan['name'] = (string) ($plan['title'] ?? $plan['name'] ?? '');
        if (array_key_exists('used_traffic', $plan)) {
            $traffic = rtrim(rtrim(number_format((float) $plan['used_traffic'], 2, '.', ''), '0'), '.');
            $plan['total_used_traffic'] = ($traffic === '' ? '0' : $traffic).' GB';
        } elseif (! array_key_exists('total_used_traffic', $plan)) {
            $plan['total_used_traffic'] = '0 GB';
        }
        foreach (['expire_date', 'activated_at', 'queued_at', 'expired_at', 'created_at'] as $field) {
            if (array_key_exists($field, $plan)) {
                $plan[$field] = $this->formatDate($plan[$field]);
            }
        }
        $plan['is_active'] = (bool) ($plan['is_active'] ?? false);
        $plan['is_in_queue'] = (bool) ($plan['is_in_queue'] ?? false);

        return $plan;
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value, 'Asia/Tehran')->setTimezone('Asia/Tehran')->format('Y-m-d H:i');
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    /** @param array<string, mixed> $client */
    private function rememberClientOwner(array $client): void
    {
        $clientId = trim((string) ($client['id'] ?? $client['client_id'] ?? ''));
        $panelId = (int) ($this->lastAccountId ?? 0);

        if ($clientId === '' || $panelId <= 0) {
            return;
        }

        try {
            $this->accounts->rememberOwners([$clientId => $panelId]);
        } catch (\Throwable $e) {
            throw new ConnectixApiException('Client was found but its seller ownership could not be persisted.', 'clients', 500, $e);
        }
    }

    private function forgetClientOwner(string $clientId): void
    {
        try {
            $this->accounts->forgetOwner($clientId);
        } catch (\Throwable $e) {
            Log::warning('A deleted Connectix client still has a stale seller ownership mapping.', [
                'client_id' => $clientId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function couponDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, 'Asia/Tehran')
                ->setTimezone('Asia/Tehran')
                ->format('Y-m-d\\TH:i:s.000\\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Deep link to one account inside the seller UI. The UI host remains
     * separate from the Seller External API host.
     */
    public function clientPanelUrl(string $clientId): string
    {
        return rtrim((string) config('connectix_bot.connectix.panel_url'), '/').'/client/'.rawurlencode($clientId);
    }
}
