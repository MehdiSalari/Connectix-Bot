<?php

declare(strict_types=1);

namespace App\Services\Panels\Drivers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * PasarGuard panel connection and group discovery.
 *
 * Authentication supports either an admin username/password or an API key
 * stored in the secret field with an empty username. PasarGuard is group based
 * and has no inbound list, so listInbounds() intentionally returns an empty
 * list. Account lifecycle operations are implemented in a separate contract
 * before this driver is used for provisioning.
 */
class PasarGuardDriver implements PanelLifecycleDriverInterface
{
    private const DEVICE_LIMIT_WARNING = 'محدودیت تعداد دستگاه/HWID در این Driver برای PasarGuard پشتیبانی نمی‌شود و روی پنل اعمال نخواهد شد.';

    private ?string $accessToken = null;

    private ?string $pathStyle = null;

    private ?array $groupCache = null;

    public function __construct(private readonly array $panel) {}

    public function testConnection(): array
    {
        try {
            $admin = $this->api('GET', '/api/admin');
            $who = (string) ($admin['username'] ?? '');
        } catch (PanelDriverException $e) {
            if (! in_array((int) $e->getCode(), [403, 404, 405], true) || trim((string) ($this->panel['username'] ?? '')) !== '') {
                return ['ok' => false, 'msg' => 'اتصال یا احراز هویت PasarGuard ناموفق بود.'];
            }

            try {
                $this->api('GET', '/api/users', ['limit' => 1]);
                $who = '';
            } catch (\Throwable) {
                return ['ok' => false, 'msg' => 'احراز هویت کلید API در PasarGuard ناموفق بود.'];
            }
        }

        try {
            $groups = $this->groups();
            $groupInfo = ' · '.count($groups).' گروه';
        } catch (\Throwable) {
            $groupInfo = ' · فهرست گروه‌ها در دسترس نیست';
        }

        return [
            'ok' => true,
            'msg' => 'اتصال برقرار شد'.($who !== '' ? ' (ادمین: '.$who.')' : '').$groupInfo.' · '.$this::DEVICE_LIMIT_WARNING,
        ];
    }

    public function listInbounds(): array
    {
        return [];
    }

    /** @return array<int, array<string, mixed>> */
    private function groups(): array
    {
        foreach (['/api/groups/simple', '/api/groups'] as $path) {
            $response = $this->api('GET', $path);
            $groups = $response['groups'] ?? $response;

            if (! is_array($groups)) {
                continue;
            }

            $enabled = array_values(array_filter($groups, static fn (mixed $group): bool => is_array($group) && isset($group['id']) && empty($group['is_disabled'])
            ));

            if ($enabled !== []) {
                return $enabled;
            }
        }

        throw new \RuntimeException('PasarGuard groups are unavailable.');
    }

    private function request(string $method, string $path, array $query = [], ?array $payload = null): Response
    {
        $readOnly = strtoupper($method) === 'GET';
        $request = $this->client($readOnly);
        $username = trim((string) ($this->panel['username'] ?? ''));

        if ($username === '') {
            $request = $request->withHeaders(['X-Api-Key' => $this->secret()]);
        } else {
            $request = $request->withToken($this->login());
        }

        try {
            $response = $readOnly
                ? $request->get($this->url($path), $query)
                : $request->send(strtoupper($method), $this->url($path), $payload === null ? [] : ['json' => $payload]);
        } catch (ConnectionException) {
            throw new PanelDriverException('ارتباط با PasarGuard قطع شد؛ نتیجه درخواست قابل تعیین نیست.', 0,
                in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true));
        }

        if (! $response->successful()) {
            throw PanelDriverException::fromResponse('PasarGuard', $method, $response->status(), $response->body());
        }

        return $response;
    }

    private function api(string $method, string $path, ?array $payload = null): array
    {
        $response = $this->request($method, $path, strtoupper($method) === 'GET' ? ($payload ?? []) : [], strtoupper($method) === 'GET' ? null : $payload);
        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function login(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }
        try {
            $login = $this->client(readOnly: false)->asForm()->post($this->url('/api/admin/token'), [
                'username' => trim((string) ($this->panel['username'] ?? '')),
                'password' => $this->secret(),
                'grant_type' => 'password',
            ]);
        } catch (ConnectionException) {
            throw new PanelDriverException('ارتباط برای ورود به PasarGuard قطع شد.', 0, false);
        }
        $token = (string) $login->json('access_token');
        if (! $login->successful() || $token === '') {
            throw new PanelDriverException('ورود به PasarGuard ناموفق بود (HTTP '.$login->status().').', $login->status());
        }

        return $this->accessToken = $token;
    }

    private function client(bool $readOnly): PendingRequest
    {
        $extra = is_array($this->panel['extra'] ?? null) ? $this->panel['extra'] : [];

        return Http::acceptJson()
            ->connectTimeout($readOnly ? 5 : 10)
            ->timeout($readOnly ? 15 : 30)
            ->withoutRedirecting()
            ->withOptions(['verify' => ($extra['verify_ssl'] ?? true) !== false]);
    }

    /** @return array{byid?: string, byname?: string, name?: string, id?: string} */
    private function paths(string $remote): array
    {
        [$id, $name] = $this->split($remote);
        $paths = [];
        if ($id !== null) {
            $paths['byid'] = '/api/user/by-id/'.$id;
        }
        if ($name !== '') {
            $paths['byname'] = '/api/user/by-username/'.rawurlencode($name);
            $paths['name'] = '/api/user/'.rawurlencode($name);
        }
        if ($id !== null) {
            $paths['id'] = '/api/user/'.$id;
        }
        if ($this->pathStyle !== null && isset($paths[$this->pathStyle])) {
            $paths = [$this->pathStyle => $paths[$this->pathStyle]] + $paths;
        }

        return $paths;
    }

    /** @return array{0: int|null, 1: string} */
    private function split(string $remote): array
    {
        if (preg_match('/^(\d+)-(.+)$/', $remote, $matches) === 1) {
            return [(int) $matches[1], $matches[2]];
        }
        if (preg_match('/^\d+$/', $remote) === 1) {
            return [(int) $remote, ''];
        }

        return [null, $remote];
    }

    private function routeMissing(PanelDriverException $exception, string $style): bool
    {
        $status = $exception->getCode();
        $body = trim((string) $exception->responseBody);
        $decoded = json_decode($body, true);
        $detail = is_array($decoded) ? (string) ($decoded['detail'] ?? $decoded['message'] ?? '') : $body;
        if ($status === 405 || ($status === 404 && preg_match('/^Not Found$/i', trim($detail)) === 1)) {
            return true;
        }

        return $status === 422 && $style === 'name'
            && preg_match('/int_parsing|valid integer|integer/i', $body) === 1;
    }

    private function userMissing(PanelDriverException $exception): bool
    {
        return $exception->getCode() === 404 && ! $this->routeMissing($exception, '');
    }

    private function userApi(string $method, string $remote, string $suffix = '', ?array $payload = null): array
    {
        $first = null;
        foreach ($this->paths($remote) as $style => $path) {
            try {
                $result = $this->api($method, $path.$suffix, $payload);
                $this->pathStyle = $style;

                return $result;
            } catch (PanelDriverException $e) {
                if (! $this->routeMissing($e, $style)) {
                    throw $e;
                }
                $first ??= $e;
            }
        }

        throw $first ?? new PanelDriverException('مسیر API کاربر در PasarGuard پیدا نشد.', 404);
    }

    private function groupIds(): array
    {
        $extra = is_array($this->panel['extra'] ?? null) ? $this->panel['extra'] : [];
        $configured = trim((string) ($extra['group_ids'] ?? ''));
        if ($configured !== '') {
            $ids = array_values(array_filter(array_unique(array_map('intval', preg_split('/[\s,]+/', $configured, -1, PREG_SPLIT_NO_EMPTY))), static fn (int $id): bool => $id > 0));
            if ($ids !== []) {
                return $ids;
            }
        }
        if ($this->groupCache !== null) {
            return $this->groupCache;
        }
        $ids = [];
        foreach (['/api/groups/simple', '/api/groups'] as $path) {
            try {
                $response = $this->api('GET', $path);
            } catch (PanelDriverException) {
                continue;
            }
            $groups = $response['groups'] ?? $response;
            foreach ((array) $groups as $group) {
                if (is_array($group) && isset($group['id']) && empty($group['is_disabled'])) {
                    $ids[] = (int) $group['id'];
                }
            }
            if ($ids !== []) {
                break;
            }
        }
        if ($ids === []) {
            throw new PanelDriverException('هیچ گروهی در PasarGuard پیدا نشد؛ شناسه گروه‌ها را در تنظیمات پنل وارد کنید.', 422);
        }

        return $this->groupCache = $ids;
    }

    private function timestamp(mixed $value): int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return 0;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        $date = (string) $value;
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $date) !== 1) {
            $date .= ' UTC';
        }

        return (int) (strtotime($date) ?: 0);
    }

    private function newExpire(int $currentExpire, int $days): int
    {
        return $days > 0 ? max(time(), $currentExpire) + $days * 86400 : 0;
    }

    private function gbToBytes(float $gb): int
    {
        return $gb > 0 ? (int) round($gb * 1073741824) : 0;
    }

    public function create(string $username, int $days, float $gb, int $devices, string $note): string
    {
        $user = $this->api('POST', '/api/user', [
            'username' => $username,
            'status' => 'active',
            'expire' => $days > 0 ? time() + $days * 86400 : 0,
            'data_limit' => $this->gbToBytes($gb),
            'data_limit_reset_strategy' => 'no_reset',
            'group_ids' => $this->groupIds(),
            'note' => $note,
        ]);
        $name = (string) ($user['username'] ?? $username);
        $id = (int) ($user['id'] ?? 0);

        return $id > 0 ? $id.'-'.$name : $name;
    }

    public function get(string $remote): ?array
    {
        try {
            $user = $this->userApi('GET', $remote);
        } catch (PanelDriverException $e) {
            if ($this->userMissing($e)) {
                return null;
            }
            throw $e;
        }
        $subscription = (string) ($user['subscription_url'] ?? '');
        if ($subscription !== '' && ! preg_match('#^https?://#i', $subscription)) {
            $subscription = $this->url('/').ltrim($subscription, '/');
        }

        return [
            'username' => (string) ($user['username'] ?? $this->split($remote)[1]),
            'status' => match (strtolower((string) ($user['status'] ?? 'active'))) {
                'disabled' => 'disabled',
                'limited' => 'limited',
                'expired' => 'expired',
                default => 'active',
            },
            'used' => (int) ($user['used_traffic'] ?? 0),
            'limit' => (int) ($user['data_limit'] ?? 0),
            'expire' => $this->timestamp($user['expire'] ?? 0),
            'sub' => $subscription,
            'note' => (string) ($user['note'] ?? ''),
            'created' => $this->timestamp($user['created_at'] ?? ''),
        ];
    }

    public function renew(string $remote, int $days, float $gb, int $devices, string $note): void
    {
        $current = $this->get($remote);
        if ($current === null) {
            throw new PanelDriverException('کاربر در PasarGuard پیدا نشد.', 404);
        }
        $this->userApi('PUT', $remote, '', [
            'expire' => $this->newExpire((int) $current['expire'], $days),
            'data_limit' => $this->gbToBytes($gb),
            'status' => 'active',
            'note' => $note,
        ]);
        try {
            $this->userApi('POST', $remote, '/reset');
        } catch (PanelDriverException $exception) {
            if ($exception->ambiguous) {
                throw new PanelDriverException('تمدید تأیید شد اما نتیجه POST ریست ترافیک در PasarGuard نامشخص است؛ بررسی دستی لازم است.', $exception->getCode(), true, $exception->responseBody);
            }
            // Expiry and limit are already applied; a definite reset rejection is best-effort.
        } catch (\Throwable $exception) {
            throw new PanelDriverException('تمدید تأیید شد اما نتیجه POST ریست ترافیک در PasarGuard نامشخص است؛ بررسی دستی لازم است.', 500, true);
        }
    }

    public function delete(string $remote): void
    {
        try {
            $this->userApi('DELETE', $remote);
        } catch (PanelDriverException $e) {
            if (! $this->userMissing($e)) {
                throw $e;
            }
        }
    }

    public function setEnabled(string $remote, bool $enabled): void
    {
        $this->userApi('PUT', $remote, '', ['status' => $enabled ? 'active' : 'disabled']);
    }

    public function resetTraffic(string $remote): void
    {
        $this->userApi('POST', $remote, '/reset');
    }

    public function setLimit(string $remote, int $limitBytes): void
    {
        $this->userApi('PUT', $remote, '', ['data_limit' => max(1, $limitBytes)]);
    }

    public function revokeSub(string $remote): bool
    {
        $this->userApi('POST', $remote, '/revoke_sub');

        return true;
    }

    private function secret(): string
    {
        return (string) ($this->panel['secret'] ?? '');
    }

    private function url(string $path): string
    {
        return rtrim((string) ($this->panel['base_url'] ?? ''), '/').$path;
    }
}
