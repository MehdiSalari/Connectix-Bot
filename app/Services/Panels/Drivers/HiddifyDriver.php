<?php

declare(strict_types=1);

namespace App\Services\Panels\Drivers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Hiddify Manager (admin API v2).
 *
 * base_url = admin panel address WITH the admin proxy path, e.g.
 * https://domain.com/ADMIN_PROXY_PATH (no trailing /admin/).
 * secret = the admin UUID, sent as the Hiddify-API-Key header. The username
 * is unused. extra: sub_base (client proxy path).
 */
class HiddifyDriver implements PanelLifecycleDriverInterface
{
    public function __construct(
        private readonly array $panel,
    ) {}

    public function testConnection(): array
    {
        try {
            $response = Http::withHeaders($this->headers())->acceptJson()->get($this->url('/api/v2/admin/me/'));

            if ($response->status() === 404) {
                // Older builds only answer /api/v2/panel/info/.
                $response = Http::withHeaders($this->headers())->acceptJson()->get($this->url('/api/v2/panel/info/'));
            }

            if ($response->status() === 401 || $response->status() === 403) {
                return ['ok' => false, 'msg' => 'احراز هویت Hiddify ناموفق بود (UUID ادمین را بررسی کنید).'];
            }

            if ($response->status() !== 200) {
                return ['ok' => false, 'msg' => 'پاسخ نامعتبر از Hiddify (HTTP '.$response->status().')'];
            }

            $warn = $this->extra('sub_base') !== ''
                ? ''
                : ' — هشدار: «آدرس ساب» (مسیر کلاینت) تنظیم نشده و لینک اشتراک نمایش داده نمی‌شود.';

            return ['ok' => true, 'msg' => 'اتصال برقرار شد.'.$warn];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => 'اتصال به پنل برقرار نشد: '.$e->getMessage()];
        }
    }

    public function listInbounds(): array
    {
        // Hiddify configures hosts per profile, not inbounds; the bot-side
        // provisioning (wave 4) talks to /api/v2/admin/user/ directly.
        return [];
    }

    private function headers(): array
    {
        return ['Hiddify-API-Key' => (string) ($this->panel['secret'] ?? '')];
    }

    private function extra(string $key): string
    {
        $extra = is_array($this->panel['extra'] ?? null) ? $this->panel['extra'] : [];
        $value = $extra[$key] ?? null;

        return $value === null ? '' : trim((string) $value);
    }

    private function url(string $path): string
    {
        return rtrim((string) ($this->panel['base_url'] ?? ''), '/').$path;
    }

    /** @return array<string, mixed> */
    private function api(string $method, string $path, ?array $payload = null): array
    {
        try {
            $request = $this->client(readOnly: strtoupper($method) === 'GET')->withHeaders($this->headers());
            $response = $request->send(strtoupper($method), $this->url($path), $payload === null ? [] : ['json' => $payload]);
        } catch (ConnectionException) {
            throw new PanelDriverException('ارتباط با Hiddify قطع شد؛ نتیجه درخواست قابل تعیین نیست.', 0,
                in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true));
        }

        if (! $response->successful()) {
            throw PanelDriverException::fromResponse('Hiddify', $method, $response->status(), $response->body());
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
        $user = $this->api('POST', '/api/v2/admin/user/', [
            'name' => $username,
            'package_days' => $days > 0 ? $days : 3650,
            'usage_limit_GB' => $gb > 0 ? $gb : 10000,
            'mode' => 'no_reset',
            'enable' => true,
            'comment' => $note,
        ]);
        $uuid = (string) ($user['uuid'] ?? '');
        if ($uuid === '') {
            throw new PanelDriverException('Hiddify شناسهٔ کاربر را برنگرداند.', 502, true);
        }

        return $uuid;
    }

    public function get(string $remote): ?array
    {
        try {
            $user = $this->api('GET', '/api/v2/admin/user/'.rawurlencode($remote).'/');
        } catch (PanelDriverException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }

        $limit = (int) round((float) ($user['usage_limit_GB'] ?? 0) * 1073741824);
        $used = (int) round((float) ($user['current_usage_GB'] ?? 0) * 1073741824);
        $days = (int) ($user['package_days'] ?? 0);
        $start = (string) ($user['start_date'] ?? '');
        $expire = ($start !== '' && $days > 0) ? ((int) strtotime($start) + $days * 86400) : 0;
        $unstarted = ($start === '' && $days > 0 && $days < 3650) ? $days : 0;
        $status = 'active';
        if (isset($user['enable']) && ! $user['enable']) {
            $status = 'disabled';
        } elseif ($expire > 0 && $expire < time()) {
            $status = 'expired';
        } elseif ($limit > 0 && $used >= $limit) {
            $status = 'limited';
        }
        $subBase = $this->extra('sub_base');

        return [
            'username' => (string) ($user['name'] ?? $remote),
            'status' => $status,
            'used' => $used,
            'limit' => $limit >= 10000 * 1073741824 ? 0 : $limit,
            'expire' => $days >= 3650 ? 0 : $expire,
            'sub' => $subBase !== '' ? rtrim($subBase, '/').'/'.$remote.'/' : '',
            'note' => (string) ($user['comment'] ?? ''),
            'created' => 0,
            'unstarted_days' => $unstarted,
        ];
    }

    public function renew(string $remote, int $days, float $gb, int $devices, string $note): void
    {
        $current = $this->get($remote);
        if ($current === null) {
            throw new PanelDriverException('کاربر در Hiddify پیدا نشد.', 404);
        }
        $left = ($current['unstarted_days'] ?? 0) > 0
            ? (int) $current['unstarted_days']
            : (($current['expire'] > time()) ? (int) ceil(($current['expire'] - time()) / 86400) : 0);
        $this->api('PATCH', '/api/v2/admin/user/'.rawurlencode($remote).'/', [
            'package_days' => $days > 0 ? $left + $days : 3650,
            'usage_limit_GB' => $gb > 0 ? $gb : 10000,
            'current_usage_GB' => 0,
            'start_date' => gmdate('Y-m-d'),
            'mode' => 'no_reset',
            'enable' => true,
            'comment' => $note,
        ]);
    }

    public function delete(string $remote): void
    {
        try {
            $this->api('DELETE', '/api/v2/admin/user/'.rawurlencode($remote).'/');
        } catch (PanelDriverException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    public function setEnabled(string $remote, bool $enabled): void
    {
        $this->api('PATCH', '/api/v2/admin/user/'.rawurlencode($remote).'/', ['enable' => $enabled]);
    }

    public function setLimit(string $remote, int $limitBytes): void
    {
        $this->api('PATCH', '/api/v2/admin/user/'.rawurlencode($remote).'/', [
            'usage_limit_GB' => max(0.001, $limitBytes / 1073741824),
        ]);
    }

    public function resetTraffic(string $remote): void
    {
        $this->api('PATCH', '/api/v2/admin/user/'.rawurlencode($remote).'/', ['current_usage_GB' => 0]);
    }

    public function revokeSub(string $remote): bool
    {
        // Hiddify has no direct equivalent in v8; retain the contract's false result.
        return false;
    }
}
