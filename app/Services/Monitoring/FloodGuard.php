<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Models\PanelSetting;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** File-locked, per-Telegram-user rolling-window flood guard. */
class FloodGuard
{
    public function settings(): array
    {
        try {
            $values = PanelSetting::query()
                ->whereIn('setting_key', ['flood_on', 'flood_max', 'flood_window', 'flood_block'])
                ->pluck('setting_value', 'setting_key');

            return [
                'on' => (string) ($values['flood_on'] ?? '0') === '1',
                'max' => max(3, min(200, (int) ($values['flood_max'] ?? 15))),
                'window' => max(2, min(120, (int) ($values['flood_window'] ?? 10))),
                'block' => max(10, min(3600, (int) ($values['flood_block'] ?? 60))),
            ];
        } catch (Throwable $e) {
            // Missing/unavailable settings must never take the webhook down.
            Log::warning('Flood guard settings unavailable; protection is disabled for this update.', ['exception' => $e::class]);

            return ['on' => false, 'max' => 15, 'window' => 10, 'block' => 60];
        }
    }

    public function save(bool $on, int $max, int $window, int $block): void
    {
        foreach (['flood_on' => $on ? '1' : '0', 'flood_max' => (string) max(3, min(200, $max)), 'flood_window' => (string) max(2, min(120, $window)), 'flood_block' => (string) max(10, min(3600, $block))] as $key => $value) {
            $this->put($key, $value);
        }
    }

    /** @return array{blocked:bool,notify:bool,wait:int} Fail open if local state cannot be written. */
    public function check(string $userId, bool $isAdmin = false, ?float $now = null): array
    {
        $cfg = $this->settings();
        if ($userId === '' || $isAdmin || ! $cfg['on']) {
            return ['blocked' => false, 'notify' => false, 'wait' => 0];
        }
        $now ??= microtime(true);
        $dir = storage_path('app/private/flood-guard');
        try {
            if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new RuntimeException('Flood state directory unavailable.');
            }
            $path = $dir.'/u'.preg_replace('/\D/', '', $userId).'.json';
            @chmod($dir, 0700);
            $handle = fopen($path, 'c+');
            if ($handle === false) {
                throw new RuntimeException('Flood state file unavailable.');
            }
            try {
                if (! flock($handle, LOCK_EX)) {
                    throw new RuntimeException('Flood state lock unavailable.');
                }
                $state = json_decode((string) stream_get_contents($handle), true);
                $state = is_array($state) ? $state : ['times' => [], 'blocked_until' => 0, 'notified' => false];
                if ((float) ($state['blocked_until'] ?? 0) > $now) {
                    $notify = ! (bool) ($state['notified'] ?? false);
                    $state['notified'] = true;
                    $wait = (int) ceil($state['blocked_until'] - $now);
                } else {
                    $state['blocked_until'] = 0;
                    $state['notified'] = false;
                    $state['times'] = array_values(array_filter((array) ($state['times'] ?? []), fn ($stamp) => (float) $stamp > $now - $cfg['window']));
                    $state['times'][] = $now;
                    $notify = count($state['times']) > $cfg['max'];
                    if ($notify) {
                        $state['blocked_until'] = $now + $cfg['block'];
                        $state['notified'] = true;
                        $state['times'] = [];
                    }
                    $wait = $notify ? $cfg['block'] : 0;
                }
                rewind($handle);
                ftruncate($handle, 0);
                if (fwrite($handle, json_encode($state)) === false || ! fflush($handle)) {
                    throw new RuntimeException('Flood state write failed.');
                }
                flock($handle, LOCK_UN);
            } finally {
                fclose($handle);
            }

            if (mt_rand(1, 200) === 1) {
                $this->collectGarbage($dir);
            }

            return ['blocked' => $wait > 0, 'notify' => $notify, 'wait' => $wait];
        } catch (Throwable $e) {
            Log::warning('Flood guard failed open.', ['exception' => $e::class]);

            return ['blocked' => false, 'notify' => false, 'wait' => 0];
        }
    }

    private function collectGarbage(string $dir): void
    {
        foreach ((array) glob($dir.'/u*.json') as $file) {
            if (is_file($file) && time() - (int) filemtime($file) > 86400) {
                @unlink($file);
            }
        }
    }

    private function put(string $key, string $value): void
    {
        PanelSetting::query()->updateOrInsert(['setting_key' => $key], ['setting_value' => $value]);
    }
}
