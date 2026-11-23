<?php

declare(strict_types=1);

namespace App\Services\Setup;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use RuntimeException;

/** Short-lived, browser-bound access to the otherwise hidden installer. */
final class SetupUnlockService
{
    public const COOKIE = 'zx_setup';

    public const FRESH_TTL = 3600;

    public const ADMIN_TTL = 900;

    public function __construct(private readonly SetupOperationLock $lock) {}

    public function grantFresh(Request $request): string
    {
        return $this->grant($request, 'fresh', self::FRESH_TTL, null);
    }

    public function grantAdmin(Request $request, int $adminId): string
    {
        return $this->grant($request, 'admin', self::ADMIN_TTL, $adminId);
    }

    /** @return array{mode:string, exp:int, hash:string, admin_id:int|null}|null */
    public function record(Request $request): ?array
    {
        $path = $this->path();
        $directory = dirname($path);
        if (is_link($directory) || ! is_dir($directory) || is_link($path) || ! is_file($path)
            || (filesize($path) !== false && filesize($path) > 4096)) {
            return null;
        }

        $record = json_decode((string) @file_get_contents($path), true);
        if (! is_array($record)
            || ! in_array($record['mode'] ?? null, ['fresh', 'admin'], true)
            || ! is_string($record['hash'] ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/', $record['hash'])
            || ! is_numeric($record['exp'] ?? null)
            || (int) $record['exp'] < time()
        ) {
            if ((int) ($record['exp'] ?? 0) < time()) {
                @unlink($path);
            }

            return null;
        }

        $token = $request->cookie(self::COOKIE);
        if (! is_string($token) || $token === '' || ! hash_equals($record['hash'], hash('sha256', $token))) {
            return null;
        }

        return [
            'mode' => $record['mode'],
            'exp' => (int) $record['exp'],
            'hash' => $record['hash'],
            'admin_id' => isset($record['admin_id']) ? (int) $record['admin_id'] : null,
        ];
    }

    public function sameOrigin(Request $request): bool
    {
        $source = (string) ($request->headers->get('Origin') ?: $request->headers->get('Referer') ?: '');
        if ($source === '') {
            return false;
        }

        $sourceHost = strtolower((string) parse_url($source, PHP_URL_HOST));
        $sourcePort = parse_url($source, PHP_URL_PORT);
        if ($sourcePort !== null) {
            $sourceHost .= ':'.$sourcePort;
        }

        return $sourceHost !== '' && hash_equals(strtolower($request->getHttpHost()), $sourceHost);
    }

    public function clear(): void
    {
        $result = $this->lock->run(function (): bool {
            $path = $this->path();

            return ! is_file($path) || @unlink($path);
        });

        if ($result === false) {
            throw new RuntimeException('The setup unlock could not be cleared while another setup operation is running.');
        }

        Cookie::queue(Cookie::forget(self::COOKIE, '/'));
    }

    private function grant(Request $request, string $mode, int $ttl, ?int $adminId): string
    {
        $token = bin2hex(random_bytes(32));
        $record = [
            'mode' => $mode,
            'exp' => time() + $ttl,
            'hash' => hash('sha256', $token),
            'admin_id' => $adminId,
        ];

        $written = $this->lock->run(function () use ($record): bool {
            $directory = dirname($this->path());
            if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new RuntimeException('The private setup unlock directory could not be created.');
            }
            if (is_link($directory) || is_link($this->path())) {
                throw new RuntimeException('The setup unlock path must not contain a symbolic link.');
            }
            @chmod($directory, 0700);

            $written = @file_put_contents($this->path(), json_encode($record, JSON_THROW_ON_ERROR), LOCK_EX);
            if ($written === false) {
                throw new RuntimeException('The setup unlock record could not be written.');
            }
            @chmod($this->path(), 0600);

            return true;
        });

        if ($written !== true) {
            throw new RuntimeException('Another setup operation is currently running.');
        }

        Cookie::queue(cookie(
            self::COOKIE,
            $token,
            (int) ceil($ttl / 60),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            'lax',
        ));

        return $token;
    }

    private function path(): string
    {
        return (string) config('setup.unlock_file', storage_path('app/private/setup/.unlock'));
    }
}
