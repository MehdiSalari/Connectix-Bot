<?php

declare(strict_types=1);

namespace App\Services\Panels\Drivers;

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
class PasarGuardDriver implements PanelDriverInterface
{
    public function __construct(private readonly array $panel) {}

    public function testConnection(): array
    {
        try {
            $admin = $this->request('get', '/api/admin');
            $who = (string) ($admin->json('username') ?? '');
        } catch (\Throwable $e) {
            if (! in_array((int) $e->getCode(), [403, 404, 405], true) || trim((string) ($this->panel['username'] ?? '')) !== '') {
                return ['ok' => false, 'msg' => 'اتصال یا احراز هویت PasarGuard ناموفق بود.'];
            }

            try {
                $this->request('get', '/api/users', query: ['limit' => 1]);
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
            'msg' => 'اتصال برقرار شد'.($who !== '' ? ' (ادمین: '.$who.')' : '').$groupInfo,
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
            $response = $this->request('get', $path);
            $groups = $response->json('groups');
            $groups = is_array($groups) ? $groups : $response->json();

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

    private function request(string $method, string $path, array $query = []): Response
    {
        $request = $this->client();
        $username = trim((string) ($this->panel['username'] ?? ''));

        if ($username === '') {
            $request = $request->withHeaders(['X-Api-Key' => $this->secret()]);
        } else {
            $login = $this->client()->asForm()->post($this->url('/api/admin/token'), [
                'username' => $username,
                'password' => $this->secret(),
                'grant_type' => 'password',
            ]);

            $token = (string) $login->json('access_token');

            if (! $login->successful() || $token === '') {
                throw new \RuntimeException('PasarGuard authentication failed.', $login->status());
            }

            $request = $request->withToken($token);
        }

        $response = $request->{$method}($this->url($path), $query);

        if (! $response->successful()) {
            throw new \RuntimeException('PasarGuard request failed.', $response->status());
        }

        return $response;
    }

    private function client(): PendingRequest
    {
        $extra = is_array($this->panel['extra'] ?? null) ? $this->panel['extra'] : [];

        return Http::acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->withoutRedirecting()
            ->withOptions(['verify' => ($extra['verify_ssl'] ?? true) !== false]);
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
