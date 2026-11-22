<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\Admin;
use App\Models\Client;
use App\Services\Panel\AdminPermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Verify Telegram WebApp identity and enforce the legacy account ownership boundary. */
class WebAppAuthService
{
    /** @return array<string, mixed>|null */
    public function verifyInitData(string $initData, int $maxAgeSeconds = 86400, ?int $now = null): ?array
    {
        $token = (string) config('connectix_bot.telegram.token', '');
        if ($initData === '' || strlen($initData) > 8192 || $token === '') {
            return null;
        }

        parse_str($initData, $fields);
        if (! is_array($fields) || ! isset($fields['hash'], $fields['auth_date'])
            || ! is_string($fields['hash']) || preg_match('/^[a-f0-9]{64}$/i', $fields['hash']) !== 1
            || (! is_string($fields['auth_date']) && ! is_int($fields['auth_date']))
            || preg_match('/^\d{1,12}$/', (string) $fields['auth_date']) !== 1) {
            return null;
        }

        $hash = strtolower($fields['hash']);
        unset($fields['hash']);
        foreach ($fields as $value) {
            if (! is_string($value)) {
                return null;
            }
        }

        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }

        $secret = hash_hmac('sha256', $token, 'WebAppData', true);
        $calculated = hash_hmac('sha256', implode("\n", $pairs), $secret);
        if (! hash_equals($calculated, $hash)) {
            return null;
        }

        $authDate = (int) $fields['auth_date'];
        $now ??= time();
        if ($authDate <= 0 || $authDate > $now + 60 || ($now - $authDate) > max(1, $maxAgeSeconds)) {
            return null;
        }

        $user = json_decode((string) ($fields['user'] ?? ''), true);
        if (! is_array($user) || ! isset($user['id']) || ! is_scalar($user['id'])
            || preg_match('/^[1-9]\d{0,19}$/', (string) $user['id']) !== 1) {
            return null;
        }

        return $user;
    }

    /** @return array{via: 'telegram', chat_id: string}|array{via: 'admin', admin: Admin}|null */
    public function viewer(Request $request, string $permission = 'users', bool $allowAdmin = true): ?array
    {
        $rawInitData = $request->input('initData', '');
        $user = $this->verifyInitData(is_string($rawInitData) ? $rawInitData : '');
        if ($user !== null) {
            return ['via' => 'telegram', 'chat_id' => (string) $user['id']];
        }

        if (! $allowAdmin) {
            return null;
        }

        $admin = Auth::guard('admin')->user();
        if ($admin === null || ! AdminPermissionService::can($admin, $permission) || ! $this->sameOrigin($request)) {
            return null;
        }

        return ['via' => 'admin', 'admin' => $admin];
    }

    public function ownsClient(string $clientId, string $chatId): bool
    {
        return Client::query()
            ->whereKey($clientId)
            ->where(fn ($query) => $query
                ->where('chat_id', $chatId)
                ->orWhereHas('user', fn ($user) => $user->where('chat_id', $chatId)))
            ->exists();
    }

    private function sameOrigin(Request $request): bool
    {
        $source = (string) ($request->headers->get('Origin') ?: $request->headers->get('Referer'));
        if ($source === '') {
            return false;
        }

        $scheme = strtolower((string) parse_url($source, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($source, PHP_URL_HOST));
        $port = parse_url($source, PHP_URL_PORT);
        if ($scheme === '' || $host === '' || ! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $sourcePort = $port ?? ($scheme === 'https' ? 443 : 80);
        $requestScheme = strtolower($request->getScheme());
        $requestPort = $request->getPort();

        return $scheme === $requestScheme
            && $host === strtolower($request->getHost())
            && $sourcePort === $requestPort;
    }
}
