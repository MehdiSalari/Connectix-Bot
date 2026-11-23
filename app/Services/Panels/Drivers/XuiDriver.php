<?php

declare(strict_types=1);

namespace App\Services\Panels\Drivers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 3x-ui (MHSanaei/3x-ui, legacy /panel/api/inbounds/* endpoints).
 *
 * base_url = panel address INCLUDING its random web base path, e.g.
 * https://host:2053/AbCdEf123 (what you see before /panel in the browser).
 * username / secret = panel login; the session cookie the login sets is what
 * authenticates the later calls, so the cookie jar must be shared between
 * the login and the API requests.
 * extra: inbound_id (required), flow, sub_base, otp.
 */
class XuiDriver implements PanelLifecycleDriverInterface
{
    public function __construct(
        private readonly array $panel,
    ) {}

    public function testConnection(): array
    {
        try {
            $inbound = $this->inbound();

            if ($inbound === null) {
                return ['ok' => false, 'msg' => 'ورود به 3x-ui ناموفق بود (آدرس، مسیر وب‌بیس یا رمز را بررسی کنید).'];
            }

            $proto = (string) ($inbound['protocol'] ?? '?');

            if (! in_array($proto, ['vless', 'vmess', 'trojan'], true)) {
                return ['ok' => false, 'msg' => "پروتکل inbound ({$proto}) پشتیبانی نمی‌شود؛ vless / vmess / trojan انتخاب کنید."];
            }

            $warn = $this->extra('sub_base') !== ''
                ? ''
                : ' — هشدار: «آدرس ساب» تنظیم نشده و لینک اشتراک نمایش داده نمی‌شود.';

            return ['ok' => true, 'msg' => 'اتصال برقرار شد (inbound: '.($inbound['remark'] ?? '#'.$this->inboundId())." / {$proto}){$warn}"];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => 'اتصال به پنل برقرار نشد: '.$e->getMessage()];
        }
    }

    public function listInbounds(): array
    {
        $response = $this->loggedInRequest('GET', '/panel/api/inbounds/list');

        if ($response === null || $response->status() !== 200) {
            return [];
        }

        $out = [];

        foreach ((array) ($response->json('obj') ?? []) as $inbound) {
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

    private function inbound(): ?array
    {
        $payload = $this->request('GET', '/panel/api/inbounds/get/'.$this->inboundId());
        $obj = $payload['obj'] ?? null;

        return is_array($obj) ? $obj : null;
    }

    /**
     * Login once (the panel answers set-cookie), then issue the real call
     * with the same cookie jar. Http::fake in tests matches per URL, and the
     * cookie persists across requests on the same client instance.
     */
    private function loggedInRequest(string $method, string $path, ?array $payload = null)
    {
        $extra = is_array($this->panel['extra'] ?? null) ? $this->panel['extra'] : [];
        $verify = ($extra['verify_ssl'] ?? true) !== false;
        $readOnly = strtoupper($method) === 'GET';
        $client = Http::asJson()->acceptJson()
            ->connectTimeout($readOnly ? 5 : 10)
            ->timeout($readOnly ? 15 : 30)
            ->withoutRedirecting()
            ->withOptions(['verify' => $verify]);

        $form = [
            'username' => (string) ($this->panel['username'] ?? ''),
            'password' => (string) ($this->panel['secret'] ?? ''),
        ];

        if (($otp = $this->extra('otp')) !== '') {
            $form['twoFactorCode'] = $otp;
        }

        try {
            $login = Http::asForm()->acceptJson()
                ->connectTimeout(10)
                ->timeout(30)
                ->withoutRedirecting()
                ->withOptions(['verify' => $verify])
                ->post($this->url('/login'), $form);
        } catch (ConnectionException) {
            // Authentication happens before the account mutation is sent.
            throw new PanelDriverException('ارتباط برای ورود به 3x-ui برقرار نشد؛ عملیات روی اکانت ارسال نشده است.', 0, false);
        }

        if ($login->status() !== 200 || ! $login->json('success')) {
            return null;
        }

        // The login response carries the session cookie; replay it on the
        // API call (Laravel stores cookies per client, so the same base URL
        // with cookies from the login response is what legacy's shared curl
        // handle did).
        $cookie = $login->header('Set-Cookie');

        $request = $client->when(
            $cookie !== null && $cookie !== '',
            fn ($http) => $http->withHeaders(['Cookie' => $this->cookiePair($cookie)]),
        );

        return $request->send($method, $this->url($path), $payload === null ? [] : ['json' => $payload]);
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        try {
            $response = $this->loggedInRequest($method, $path, $payload);
        } catch (ConnectionException $e) {
            throw new PanelDriverException('ارتباط با 3x-ui قطع شد؛ نتیجه درخواست قابل تعیین نیست.', 0,
                in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true));
        }

        if ($response === null) {
            throw new PanelDriverException('ورود به 3x-ui ناموفق بود.', 401);
        }

        if (! $response->successful()) {
            throw PanelDriverException::fromResponse('3x-ui', $method, $response->status(), $response->body());
        }

        $data = $response->json();
        if (! is_array($data)) {
            if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                throw new PanelDriverException('پاسخ 3x-ui پس از درخواست تغییردهنده قابل تأیید نیست.', $response->status(), true, $response->body());
            }

            return [];
        }
        if (array_key_exists('success', $data) && ! $data['success']) {
            throw new PanelDriverException('درخواست 3x-ui رد شد: '.(string) ($data['msg'] ?? 'unknown error'), 400, false, $response->body());
        }
        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true) && ! array_key_exists('success', $data)) {
            throw new PanelDriverException('پاسخ 3x-ui وضعیت موفقیت mutation را مشخص نمی‌کند؛ بررسی دستی لازم است.', $response->status(), true, $response->body());
        }

        return $data;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>}|null */
    private function find(string $email): ?array
    {
        $inbound = $this->inbound();
        if ($inbound === null) {
            throw new PanelDriverException('inbound پیدا نشد.', 404);
        }
        $settings = json_decode((string) ($inbound['settings'] ?? ''), true);
        foreach (($settings['clients'] ?? []) as $client) {
            if (is_array($client) && ($client['email'] ?? null) === $email) {
                return [$client, $inbound];
            }
        }

        return null;
    }

    private function clientKey(array $client): string
    {
        return (string) ($client['id'] ?? $client['password'] ?? $client['email'] ?? '');
    }

    private function gbToBytes(float $gb): int
    {
        return $gb > 0 ? (int) round($gb * 1073741824) : 0;
    }

    private function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    private function newExpire(int $currentExpire, int $days): int
    {
        return $days > 0 ? max(time(), $currentExpire) + $days * 86400 : 0;
    }

    public function create(string $username, int $days, float $gb, int $devices, string $note): string
    {
        $inbound = $this->inbound();
        if ($inbound === null) {
            throw new PanelDriverException('inbound پیدا نشد.', 404);
        }
        $protocol = (string) ($inbound['protocol'] ?? '');
        $client = [
            'email' => $username,
            'limitIp' => max(0, $devices),
            'totalGB' => $this->gbToBytes($gb),
            'expiryTime' => $days > 0 ? (time() + $days * 86400) * 1000 : 0,
            'enable' => true,
            'tgId' => '',
            'subId' => bin2hex(random_bytes(8)),
            'comment' => $note,
            'reset' => 0,
        ];
        if ($protocol === 'trojan') {
            $client['password'] = bin2hex(random_bytes(8));
        } elseif (in_array($protocol, ['vless', 'vmess'], true)) {
            $client['id'] = $this->uuid4();
            if ($protocol === 'vless') {
                $client['flow'] = $this->extra('flow');
            }
        } else {
            throw new PanelDriverException("پروتکل inbound ({$protocol}) پشتیبانی نمی‌شود.", 400);
        }

        $this->request('POST', '/panel/api/inbounds/addClient', [
            'id' => $this->inboundId(),
            'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $username;
    }

    public function get(string $remote): ?array
    {
        $found = $this->find($remote);
        if ($found === null) {
            return null;
        }
        [$client] = $found;
        $up = 0;
        $down = 0;
        $limit = (int) ($client['totalGB'] ?? 0);
        try {
            $traffic = $this->request('GET', '/panel/api/inbounds/getClientTraffics/'.rawurlencode($remote));
            if (is_array($traffic['obj'] ?? null)) {
                $up = (int) ($traffic['obj']['up'] ?? 0);
                $down = (int) ($traffic['obj']['down'] ?? 0);
                $limit = (int) ($traffic['obj']['total'] ?? $limit);
            }
        } catch (PanelDriverException $exception) {
            // Only an absent traffic row is equivalent to zero usage. A
            // transport/server failure must abort the snapshot so pooled
            // limits are never recalculated from invented zero counters.
            if ($exception->getCode() !== 404) {
                throw $exception;
            }
        }

        $expiryMs = (int) ($client['expiryTime'] ?? 0);
        $expiry = $expiryMs > 0 ? intdiv($expiryMs, 1000) : 0;
        $used = $up + $down;
        $status = empty($client['enable']) ? 'disabled'
            : (($expiry > 0 && $expiry < time()) ? 'expired'
                : (($limit > 0 && $used >= $limit) ? 'limited' : 'active'));
        $sub = '';
        if ($this->extra('sub_base') !== '' && ! empty($client['subId'])) {
            $sub = rtrim($this->extra('sub_base'), '/').'/'.$client['subId'];
        }

        return [
            'username' => $remote,
            'status' => $status,
            'used' => $used,
            'limit' => $limit,
            'expire' => $expiry,
            'sub' => $sub,
            'note' => (string) ($client['comment'] ?? ''),
            'created' => (int) (intdiv((int) ($client['created_at'] ?? 0), 1000)),
        ];
    }

    public function renew(string $remote, int $days, float $gb, int $devices, string $note): void
    {
        $found = $this->find($remote);
        if ($found === null) {
            throw new PanelDriverException('کاربر در 3x-ui پیدا نشد.', 404);
        }
        [$client] = $found;
        $currentExpiryMs = (int) ($client['expiryTime'] ?? 0);
        $currentExpiry = $currentExpiryMs > 0 ? intdiv($currentExpiryMs, 1000) : 0;
        $client['totalGB'] = $this->gbToBytes($gb);
        $client['expiryTime'] = $days > 0 ? $this->newExpire($currentExpiry, $days) * 1000 : 0;
        $client['limitIp'] = max(0, $devices);
        $client['enable'] = true;
        $client['comment'] = $note;
        $this->request('POST', '/panel/api/inbounds/updateClient/'.rawurlencode($this->clientKey($client)), [
            'id' => $this->inboundId(),
            'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        try {
            $this->request('POST', '/panel/api/inbounds/'.$this->inboundId().'/resetClientTraffic/'.rawurlencode($remote));
        } catch (PanelDriverException $exception) {
            if ($exception->ambiguous) {
                throw new PanelDriverException('تمدید تأیید شد اما نتیجه POST ریست ترافیک در 3x-ui نامشخص است؛ بررسی دستی لازم است.', $exception->getCode(), true, $exception->responseBody);
            }
            Log::warning('3x-ui traffic reset was definitely rejected after a confirmed renewal.', ['username' => $remote, 'status' => $exception->getCode()]);
        } catch (\Throwable $exception) {
            throw new PanelDriverException('تمدید تأیید شد اما نتیجه POST ریست ترافیک در 3x-ui نامشخص است؛ بررسی دستی لازم است.', 500, true);
        }
    }

    public function delete(string $remote): void
    {
        $found = $this->find($remote);
        if ($found === null) {
            return;
        }
        $this->request('POST', '/panel/api/inbounds/'.$this->inboundId().'/delClient/'.rawurlencode($this->clientKey($found[0])), []);
    }

    public function setEnabled(string $remote, bool $enabled): void
    {
        $found = $this->find($remote);
        if ($found === null) {
            throw new PanelDriverException('کاربر در 3x-ui پیدا نشد.', 404);
        }
        $client = $found[0];
        $client['enable'] = $enabled;
        $this->request('POST', '/panel/api/inbounds/updateClient/'.rawurlencode($this->clientKey($client)), [
            'id' => $this->inboundId(),
            'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    public function resetTraffic(string $remote): void
    {
        $this->request('POST', '/panel/api/inbounds/'.$this->inboundId().'/resetClientTraffic/'.rawurlencode($remote));
    }

    public function setLimit(string $remote, int $limitBytes): void
    {
        $found = $this->find($remote);
        if ($found === null) {
            throw new PanelDriverException('کاربر در 3x-ui پیدا نشد.', 404);
        }
        $client = $found[0];
        $client['totalGB'] = max(1, $limitBytes);
        $this->request('POST', '/panel/api/inbounds/updateClient/'.rawurlencode($this->clientKey($client)), [
            'id' => $this->inboundId(),
            'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    public function revokeSub(string $remote): bool
    {
        $found = $this->find($remote);
        if ($found === null) {
            throw new PanelDriverException('کاربر در 3x-ui پیدا نشد.', 404);
        }
        $client = $found[0];
        $client['subId'] = bin2hex(random_bytes(8));
        $this->request('POST', '/panel/api/inbounds/updateClient/'.rawurlencode($this->clientKey($client)), [
            'id' => $this->inboundId(),
            'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return true;
    }

    private function cookiePair(string $header): string
    {
        // Set-Cookie may arrive folded; the first pair is the session.
        $first = trim(explode(';', trim($header))[0]);

        return $first;
    }

    private function inboundId(): int
    {
        $id = (int) $this->extra('inbound_id', '0');

        if ($id <= 0) {
            throw new \InvalidArgumentException('شناسهٔ inbound برای این پنل تنظیم نشده است.');
        }

        return $id;
    }

    private function extra(string $key, ?string $default = null): string
    {
        $extra = is_array($this->panel['extra'] ?? null) ? $this->panel['extra'] : [];
        $value = $extra[$key] ?? $default;

        return $value === null ? '' : trim((string) $value);
    }

    private function url(string $path): string
    {
        return rtrim((string) ($this->panel['base_url'] ?? ''), '/').$path;
    }
}
