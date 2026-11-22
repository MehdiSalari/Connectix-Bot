<?php

declare(strict_types=1);

namespace App\Services\Connectix;

use App\Exceptions\ConnectixApiException;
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
        $payload = $this->get('clients', ['username' => $username]);
        $rows = $payload['clients']['data'] ?? [];

        if (! is_array($rows)) {
            return null;
        }

        foreach ($rows as $row) {
            if (is_array($row) && strcasecmp((string) ($row['username'] ?? ''), $username) === 0) {
                return $this->normalizeClient($row);
            }
        }

        $first = $rows[0] ?? null;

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
    ): array {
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

        return $this->postMultipart('clients/store', $body);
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
    public function addPlanToClient(string $clientId, string $planId): array
    {
        return $this->post('clients/add-plan', [
            'id' => $clientId,
            'plan_id' => $planId,
        ]);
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
        try {
            return $this->post('clients/delete', ['id' => $clientId]);
        } catch (ConnectixApiException $e) {
            if ($e->statusCode() === 404) {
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
        return $this->get('clients', ['page' => $page]);
    }

    /** Add days to one client plan; client_plan_id is not the seller plan id. */
    public function extendClientPlan(string $clientId, string $clientPlanId, int $days): array
    {
        return $this->post('clients/extend-plan', [
            'id' => $clientId,
            'client_plan_id' => $clientPlanId,
            'extend_days' => $days,
        ]);
    }

    public function setClientActive(string $clientId, bool $active): array
    {
        return $this->post('clients/update-is-active', ['id' => $clientId, 'is_active' => $active]);
    }

    public function deleteClientPlan(string $clientId, string $clientPlanId): array
    {
        return $this->post('clients/delete-plan', ['id' => $clientId, 'client_plan_id' => $clientPlanId]);
    }

    public function updateClient(string $clientId, array $fields): array
    {
        if (isset($fields['chat_id']) && is_numeric($fields['chat_id'])) {
            $fields['chat_id'] = (int) $fields['chat_id'];
        }

        return $this->post('clients/update', ['id' => $clientId] + $fields);
    }

    public function getSellerBalance(): array
    {
        return $this->get('seller/balance');
    }

    public function checkSellerPlanPrice(array $body): array
    {
        return $this->post('plans/check-price', $body);
    }

    public function storeSellerPlan(array $body): array
    {
        return $this->post('plans/store', $body);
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
    public function getSellerPlansPayload(): array
    {
        $payload = $this->get('plans', ['is_archived' => 'false']);
        $plans = $payload['plans'] ?? null;

        // Accept the historical shape only for old installations being
        // upgraded; new Seller External API responses use `plans`.
        if (! is_array($plans) && is_array($payload['seller_plan_group'] ?? null)) {
            return $payload;
        }
        if (! is_array($plans)) {
            throw new ConnectixApiException('The Seller API returned an invalid plan catalogue.', 'plans');
        }

        $normalized = array_map(fn (mixed $plan): array => $this->normalizePlan(is_array($plan) ? $plan : []) + ['_panel_id' => 0], $plans);
        $groups = [];
        $periods = [];

        try {
            $options = $this->get('plans/options');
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
            foreach ($plans as $plan) {
                $group = is_array($plan['group'] ?? null) ? $plan['group'] : [];
                if (isset($group['id']) && ! collect($groups)->contains('id', $group['id'])) {
                    $groups[] = ['id' => $group['id'], 'name' => (string) ($group['name'] ?? ''), 'fa_name' => $group['fa_name'] ?? null];
                }
            }
        }

        return [
            'seller_plan_group' => [['seller_plans' => $normalized]],
            'groups' => $groups,
            'periods' => $periods,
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
    private function get(string $endpoint, array $query = []): array
    {
        return $this->send('get', $endpoint, ['query' => $query]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ConnectixApiException
     */
    private function post(string $endpoint, array $body): array
    {
        return $this->send('post', $endpoint, ['json' => $body]);
    }

    /** @param array<string, scalar|null> $body
     * @return array<string, mixed>
     */
    private function postMultipart(string $endpoint, array $body): array
    {
        return $this->send('multipart', $endpoint, ['multipart' => $body]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  string|null  $token  Overrides the configured bearer token.
     * @param  bool  $authenticated  False for the endpoints that are called before
     *                               a token exists, such as the login itself.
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
    ): array {
        $bearer = $token ?? config('connectix_bot.connectix.token');

        if ($authenticated && blank($bearer)) {
            throw new ConnectixApiException(
                'Connectix panel token is not configured.',
                $endpoint
            );
        }

        $request = $authenticated
            ? $this->client()->withToken($bearer)
            : $this->client();

        // A GET names an existing record, so a transient transport failure is
        // worth another attempt before the caller sees an error: a live paid
        // order was lost to one 10s connect timeout on clients/show. POSTs are
        // left alone - retrying clients/store would create a second account.
        if ($verb === 'get') {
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
        $groupName = (string) ($group['name'] ?? $plan['group_name'] ?? '');
        $plan['group_name'] = $groupName;
        $plan['name'] = (string) ($plan['title'] ?? $plan['name'] ?? '');
        $plan['group_name_translations'] = ['en' => $groupName, 'fa' => (string) ($group['fa_name'] ?? '')];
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
