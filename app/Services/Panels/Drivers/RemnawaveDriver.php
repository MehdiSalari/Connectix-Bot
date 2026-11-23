<?php

declare(strict_types=1);

namespace App\Services\Panels\Drivers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Remnawave (https://remnawave.com).
 *
 * base_url = panel address, e.g. https://panel.example.com
 * Auth: leave «username» empty and put an API token (Bearer) in «secret»
 * (Panel → Settings → API tokens), or give username + password and the
 * driver logs in first. extra: squads (comma separated internal-squad UUIDs).
 */
class RemnawaveDriver implements PanelLifecycleDriverInterface
{
    private ?string $accessToken = null;

    public function __construct(
        private readonly array $panel,
    ) {}

    public function testConnection(): array
    {
        try {
            $this->api('GET', '/api/users?size=1&start=0');

            return ['ok' => true, 'msg' => 'اتصال برقرار شد.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => 'اتصال به پنل برقرار نشد: '.$e->getMessage()];
        }
    }

    public function listInbounds(): array
    {
        // Remnawave has no inbound concept; hosts/actives live in internal
        // squads, which the extra.squads field already carries.
        return [];
    }

    private function token(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        $user = trim((string) ($this->panel['username'] ?? ''));

        if ($user === '') {
            return $this->accessToken = (string) ($this->panel['secret'] ?? '');
        }

        try {
            $response = $this->client(readOnly: false)->post($this->url('/api/auth/login'), [
                'username' => $user,
                'password' => (string) ($this->panel['secret'] ?? ''),
            ]);
        } catch (\Throwable) {
            throw new PanelDriverException('ارتباط برای ورود به Remnawave برقرار نشد.', 0, false);
        }

        if (! $response->successful()) {
            throw new PanelDriverException('ورود به Remnawave ناموفق بود (HTTP '.$response->status().').', $response->status());
        }

        $token = (string) ($response->json('response.accessToken') ?? $response->json('accessToken') ?? '');
        if ($token === '') {
            throw new PanelDriverException('توکن ورود Remnawave دریافت نشد.', 401);
        }

        return $this->accessToken = $token;
    }

    /** @return array<string, mixed> */
    private function api(string $method, string $path, array|object|null $payload = null): array
    {
        try {
            $request = $this->client(readOnly: strtoupper($method) === 'GET')->withToken($this->token());
            $response = $request->send(strtoupper($method), $this->url($path), $payload === null ? [] : ['json' => $payload]);
        } catch (ConnectionException) {
            throw new PanelDriverException('ارتباط با Remnawave قطع شد؛ نتیجه درخواست قابل تعیین نیست.', 0,
                in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true));
        }

        if (! $response->successful()) {
            throw PanelDriverException::fromResponse('Remnawave', $method, $response->status(), $response->body());
        }

        $data = $response->json();
        $data = is_array($data) ? $data : [];

        return is_array($data['response'] ?? null) ? $data['response'] : $data;
    }

    private function client(bool $readOnly): PendingRequest
    {
        $extra = is_array($this->panel['extra'] ?? null) ? $this->panel['extra'] : [];
        $verify = ($extra['verify_ssl'] ?? true) !== false;

        return Http::acceptJson()
            ->connectTimeout($readOnly ? 5 : 10)
            ->timeout($readOnly ? 15 : 30)
            ->withoutRedirecting()
            ->withOptions(['verify' => $verify]);
    }

    private function iso(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $timestamp);
    }

    /** @return array<int, string> */
    private function squads(): array
    {
        $extra = is_array($this->panel['extra'] ?? null) ? $this->panel['extra'] : [];
        $raw = (string) ($extra['squads'] ?? '');

        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: [])));
    }

    private function gbToBytes(float $gb): int
    {
        return $gb > 0 ? (int) round($gb * 1073741824) : 0;
    }

    private function raw(string $remote): ?array
    {
        try {
            $user = $this->api('GET', '/api/users/by-username/'.rawurlencode($remote));
        } catch (PanelDriverException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }

        return ! empty($user['uuid']) ? $user : null;
    }

    public function create(string $username, int $days, float $gb, int $devices, string $note): string
    {
        $payload = [
            'username' => $username,
            'status' => 'ACTIVE',
            'trafficLimitBytes' => $this->gbToBytes($gb),
            'trafficLimitStrategy' => 'NO_RESET',
            'expireAt' => $this->iso($days > 0 ? time() + $days * 86400 : 4102444800),
            'description' => $note,
        ];
        if ($devices > 0) {
            $payload['hwidDeviceLimit'] = $devices;
        }
        if ($this->squads() !== []) {
            $payload['activeInternalSquads'] = $this->squads();
        }
        $this->api('POST', '/api/users', $payload);

        return $username;
    }

    public function get(string $remote): ?array
    {
        $user = $this->raw($remote);
        if ($user === null) {
            return null;
        }
        $expiry = (int) (strtotime((string) ($user['expireAt'] ?? '')) ?: 0);
        if ($expiry >= 4102444800 - 86400) {
            $expiry = 0;
        }

        return [
            'username' => (string) ($user['username'] ?? $remote),
            'status' => match (strtolower((string) ($user['status'] ?? 'active'))) {
                'disabled' => 'disabled',
                'limited' => 'limited',
                'expired' => 'expired',
                default => 'active',
            },
            'used' => (int) ($user['userTraffic']['usedTrafficBytes'] ?? $user['usedTrafficBytes'] ?? 0),
            'limit' => (int) ($user['trafficLimitBytes'] ?? 0),
            'expire' => $expiry,
            'sub' => (string) ($user['subscriptionUrl'] ?? ''),
            'note' => (string) ($user['description'] ?? ''),
            'created' => (int) (strtotime((string) ($user['createdAt'] ?? '')) ?: 0),
        ];
    }

    public function renew(string $remote, int $days, float $gb, int $devices, string $note): void
    {
        $user = $this->raw($remote);
        if ($user === null) {
            throw new PanelDriverException('کاربر در Remnawave پیدا نشد.', 404);
        }
        $current = $this->get($remote);
        $expiry = $days > 0 ? max(time(), (int) ($current['expire'] ?? 0)) + $days * 86400 : 4102444800;
        $payload = [
            'uuid' => $user['uuid'],
            'status' => 'ACTIVE',
            'trafficLimitBytes' => $this->gbToBytes($gb),
            'expireAt' => $this->iso($expiry),
            'description' => $note,
        ];
        if ($devices > 0) {
            $payload['hwidDeviceLimit'] = $devices;
        }
        $this->api('PATCH', '/api/users', $payload);

        try {
            $this->api('POST', '/api/users/'.rawurlencode((string) $user['uuid']).'/actions/reset-traffic');
        } catch (PanelDriverException $exception) {
            if ($exception->ambiguous) {
                throw new PanelDriverException('تمدید تأیید شد اما نتیجه POST ریست ترافیک در Remnawave نامشخص است؛ بررسی دستی لازم است.', $exception->getCode(), true, $exception->responseBody);
            }
            Log::warning('Remnawave traffic reset was definitely rejected after a confirmed renewal.', ['username' => $remote, 'status' => $exception->getCode()]);
        } catch (\Throwable $exception) {
            throw new PanelDriverException('تمدید تأیید شد اما نتیجه POST ریست ترافیک در Remnawave نامشخص است؛ بررسی دستی لازم است.', 500, true);
        }
    }

    public function delete(string $remote): void
    {
        $user = $this->raw($remote);
        if ($user !== null) {
            $this->api('DELETE', '/api/users/'.rawurlencode((string) $user['uuid']));
        }
    }

    public function setEnabled(string $remote, bool $enabled): void
    {
        $user = $this->raw($remote);
        if ($user === null) {
            throw new PanelDriverException('کاربر در Remnawave پیدا نشد.', 404);
        }
        $this->api('PATCH', '/api/users', ['uuid' => $user['uuid'], 'status' => $enabled ? 'ACTIVE' : 'DISABLED']);
    }

    public function setLimit(string $remote, int $limitBytes): void
    {
        $user = $this->raw($remote);
        if ($user === null) {
            throw new PanelDriverException('کاربر در Remnawave پیدا نشد.', 404);
        }
        $this->api('PATCH', '/api/users', ['uuid' => $user['uuid'], 'trafficLimitBytes' => max(1, $limitBytes)]);
    }

    public function revokeSub(string $remote): bool
    {
        $user = $this->raw($remote);
        if ($user === null) {
            throw new PanelDriverException('کاربر در Remnawave پیدا نشد.', 404);
        }
        $this->api('POST', '/api/users/'.rawurlencode((string) $user['uuid']).'/actions/revoke', (object) []);

        return true;
    }

    public function resetTraffic(string $remote): void
    {
        $user = $this->raw($remote);
        if ($user === null) {
            throw new PanelDriverException('کاربر در Remnawave پیدا نشد.', 404);
        }
        $this->api('POST', '/api/users/'.rawurlencode((string) $user['uuid']).'/actions/reset-traffic');
    }

    private function url(string $path): string
    {
        return rtrim((string) ($this->panel['base_url'] ?? ''), '/').$path;
    }
}
