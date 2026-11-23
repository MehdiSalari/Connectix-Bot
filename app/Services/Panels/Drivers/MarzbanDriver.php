<?php

declare(strict_types=1);

namespace App\Services\Panels\Drivers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Marzban (https://github.com/Gozargah/Marzban).
 *
 * base_url = panel address without /dashboard, e.g. https://panel.example.com:8000
 * username / secret = an admin account; login posts the OAuth2 password
 * grant to /api/admin/token and every later call carries the Bearer token.
 * extra: proxies_json, inbounds_json (both optional JSON objects/arrays).
 */
class MarzbanDriver implements PanelLifecycleDriverInterface
{
    private ?string $accessToken = null;

    public function __construct(
        private readonly array $panel,
    ) {}

    public function testConnection(): array
    {
        try {
            $me = $this->api('GET', '/api/admin');

            return ['ok' => true, 'msg' => 'اتصال برقرار شد (ادمین: '.($me['username'] ?? '?').')'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => 'اتصال به پنل برقرار نشد: '.mb_substr($e->getMessage(), 0, 240)];
        }
    }

    public function listInbounds(): array
    {
        $inbounds = $this->api('GET', '/api/inbounds');

        $out = [];

        foreach ((array) $inbounds as $inbound) {
            if (! is_array($inbound)) {
                continue;
            }

            $out[] = [
                'id' => $inbound['id'] ?? null,
                'remark' => (string) ($inbound['remark'] ?? ''),
                'protocol' => (string) ($inbound['protocol'] ?? ''),
                'port' => $inbound['port'] ?? null,
            ];
        }

        return $out;
    }

    private function token(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        try {
            $response = $this->client(readOnly: false)->asForm()->post($this->url('/api/admin/token'), [
                'username' => (string) ($this->panel['username'] ?? ''),
                'password' => $this->secret(),
                'grant_type' => 'password',
            ]);
        } catch (\Throwable $e) {
            throw new PanelDriverException('اتصال برای ورود به Marzban برقرار نشد.', 0, false);
        }

        $token = (string) ($response->json('access_token') ?? '');

        if (! $response->successful() || $token === '') {
            throw new PanelDriverException('ورود به Marzban ناموفق بود: HTTP '.$response->status(), $response->status());
        }

        return $this->accessToken = $token;
    }

    /** @return array<string, mixed> */
    private function api(string $method, string $path, ?array $payload = null): array
    {
        try {
            $request = $this->client(readOnly: strtoupper($method) === 'GET')->withToken($this->token());
            $options = $payload === null ? [] : ['json' => $payload];
            $response = $request->send(strtoupper($method), $this->url($path), $options);
        } catch (ConnectionException $e) {
            throw new PanelDriverException('ارتباط با Marzban قطع شد؛ نتیجه درخواست قابل تعیین نیست.', 0,
                in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true));
        }

        if (! $response->successful()) {
            throw PanelDriverException::fromResponse('Marzban', $method, $response->status(), $response->body());
        }

        $data = $response->json();

        return is_array($data) ? $data : [];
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

    public function create(string $username, int $days, float $gb, int $devices, string $note): string
    {
        $this->api('POST', '/api/user', [
            'username' => $username,
            'proxies' => $this->objExtra('proxies_json', '{"vless":{}}'),
            'inbounds' => $this->objExtra('inbounds_json', '{}'),
            'expire' => $days > 0 ? time() + $days * 86400 : 0,
            'data_limit' => $this->gbToBytes($gb),
            'data_limit_reset_strategy' => 'no_reset',
            'status' => 'active',
            'note' => $note,
        ]);

        return $username;
    }

    public function get(string $remote): ?array
    {
        try {
            $user = $this->api('GET', '/api/user/'.rawurlencode($remote));
        } catch (PanelDriverException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }

        $subscription = (string) ($user['subscription_url'] ?? '');
        if ($subscription !== '' && ! preg_match('#^https?://#i', $subscription)) {
            $subscription = $this->url('/').ltrim($subscription, '/');
        }

        $expiry = $user['expire'] ?? 0;
        $expiry = is_numeric($expiry) ? (int) $expiry : (int) (strtotime((string) $expiry) ?: 0);

        return [
            'username' => (string) ($user['username'] ?? $remote),
            'status' => match (strtolower((string) ($user['status'] ?? 'active'))) {
                'disabled' => 'disabled',
                'limited' => 'limited',
                'expired' => 'expired',
                default => 'active',
            },
            'used' => (int) ($user['used_traffic'] ?? 0),
            'limit' => (int) ($user['data_limit'] ?? 0),
            'expire' => $expiry,
            'sub' => $subscription,
            'note' => (string) ($user['note'] ?? ''),
            'created' => (int) (strtotime((string) ($user['created_at'] ?? '')) ?: 0),
        ];
    }

    public function renew(string $remote, int $days, float $gb, int $devices, string $note): void
    {
        $current = $this->get($remote);
        if ($current === null) {
            throw new PanelDriverException('کاربر در Marzban پیدا نشد.', 404);
        }

        $this->api('PUT', '/api/user/'.rawurlencode($remote), [
            'expire' => $days > 0 ? max(time(), (int) $current['expire']) + $days * 86400 : 0,
            'data_limit' => $this->gbToBytes($gb),
            'status' => 'active',
            'note' => $note,
        ]);

        try {
            $this->api('POST', '/api/user/'.rawurlencode($remote).'/reset');
        } catch (PanelDriverException $exception) {
            if ($exception->ambiguous) {
                throw new PanelDriverException('تمدید تأیید شد اما نتیجه POST ریست ترافیک نامشخص است؛ بررسی دستی لازم است.', $exception->getCode(), true, $exception->responseBody);
            }
            // The expiry/limit update is already confirmed; a definite reset rejection is best-effort.
        } catch (\Throwable $exception) {
            throw new PanelDriverException('تمدید تأیید شد اما نتیجه POST ریست ترافیک نامشخص است؛ بررسی دستی لازم است.', 500, true);
        }
    }

    public function delete(string $remote): void
    {
        try {
            $this->api('DELETE', '/api/user/'.rawurlencode($remote));
        } catch (PanelDriverException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    public function setEnabled(string $remote, bool $enabled): void
    {
        $this->api('PUT', '/api/user/'.rawurlencode($remote), ['status' => $enabled ? 'active' : 'disabled']);
    }

    public function resetTraffic(string $remote): void
    {
        $this->api('POST', '/api/user/'.rawurlencode($remote).'/reset');
    }

    public function setLimit(string $remote, int $limitBytes): void
    {
        $this->api('PUT', '/api/user/'.rawurlencode($remote), ['data_limit' => max(1, $limitBytes)]);
    }

    public function revokeSub(string $remote): bool
    {
        $this->api('POST', '/api/user/'.rawurlencode($remote).'/revoke_sub');

        return true;
    }

    private function objExtra(string $key, string $default): object
    {
        $extra = is_array($this->panel['extra'] ?? null) ? $this->panel['extra'] : [];
        $raw = (string) ($extra[$key] ?? '');
        $decoded = $raw !== '' ? json_decode($raw) : null;

        return is_object($decoded) ? $decoded : (json_decode($default) ?: new \stdClass);
    }

    private function gbToBytes(float $gb): int
    {
        return $gb > 0 ? (int) round($gb * 1073741824) : 0;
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
