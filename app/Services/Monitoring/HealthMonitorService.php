<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Models\GatewayOrder;
use App\Models\Panel;
use App\Services\Panel\PanelSettingsService;
use App\Services\Panels\PanelNodeService;
use App\Services\Telegram\TelegramService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** v8 health thresholds, per-problem cooldown and recovery notification state. */
class HealthMonitorService
{
    private const DEFAULTS = ['on' => true, 'interval' => 5, 'window' => 30, 'rate' => 50, 'min_orders' => 5, 'streak' => 3, 'panel_fails' => 2, 'cooldown' => 60, 'recovery' => true, 'target' => 'main'];

    private const SUCCESS = ['PAID', 'REVIEW', 'CREDITED', 'SUCCESS', 'COMPLETED'];

    public function __construct(private readonly PanelSettingsService $settings, private readonly PanelNodeService $panels, private readonly TelegramService $telegram) {}

    public function settings(): array
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $raw = $this->read('health_'.$key, $default);
            $out[$key] = is_bool($default) ? filter_var($raw, FILTER_VALIDATE_BOOL) : (is_int($default) ? max(1, min(match ($key) {
                'interval' => 120, 'window' => 720, 'rate' => 100, 'min_orders' => 100, 'streak' => 20, 'panel_fails' => 10, 'cooldown' => 1440, default => 1000
            }, (int) $raw)) : (string) $raw);
        }
        $out['target'] = in_array($out['target'], ['main', 'all'], true) ? $out['target'] : 'main';

        return $out;
    }

    public function save(array $input): void
    {
        $values = [
            'on' => $input['on'] ? '1' : '0', 'interval' => (string) max(2, min(120, (int) $input['interval'])),
            'window' => (string) max(5, min(720, (int) $input['window'])), 'rate' => (string) max(10, min(100, (int) $input['rate'])),
            'min_orders' => (string) max(2, min(100, (int) $input['min_orders'])), 'streak' => (string) max(2, min(20, (int) $input['streak'])),
            'panel_fails' => (string) max(1, min(10, (int) $input['panel_fails'])), 'cooldown' => (string) max(5, min(1440, (int) $input['cooldown'])),
            'recovery' => $input['recovery'] ? '1' : '0', 'target' => ($input['target'] ?? 'main') === 'all' ? 'all' : 'main',
        ];
        foreach ($values as $key => $value) {
            $this->write('health_'.$key, $value);
        }
    }

    public function runIfDue(?int $now = null): array
    {
        $now ??= time();
        $cfg = $this->settings();
        if (! $cfg['on'] || $now - (int) $this->read('health_ts', 0) < $cfg['interval'] * 60) {
            return ['skipped' => true, 'lines' => [], 'alerts' => 0];
        }
        $this->write('health_ts', (string) $now); // claim before slow checks

        return $this->check($now);
    }

    /** @return array{skipped:bool,lines:array,alerts:int} */
    public function check(?int $now = null, ?callable $panelCheck = null, float $panelCheckBudgetSeconds = 60.0): array
    {
        $now ??= time();
        $cfg = $this->settings();
        $state = $this->json('health_state');
        $lines = [];
        $alerts = 0;
        $handle = function (string $key, bool $bad, string $title, string $detail) use (&$state, &$lines, &$alerts, $cfg, $now): void {
            $item = is_array($state[$key] ?? null) ? $state[$key] : ['alerted' => 0, 'bad_since' => 0];
            if ($bad) {
                $item['bad_since'] = (int) ($item['bad_since'] ?: $now);
                if ($now - (int) $item['alerted'] >= $cfg['cooldown'] * 60) {
                    $this->notify("🔴 هشدار سلامت\n{$title}\n{$detail}", $cfg['target']);
                    $item['alerted'] = $now;
                    $alerts++;
                }
                $state[$key] = $item;
            } else {
                if (! empty($item['bad_since']) && ! empty($item['alerted']) && $cfg['recovery']) {
                    $minutes = max(1, (int) round(($now - (int) $item['bad_since']) / 60));
                    $this->notify("🟢 بازگشت به حالت عادی\n{$title}\nمدت مشکل: حدود {$minutes} دقیقه", $cfg['target']);
                }
                if ($now - (int) $item['alerted'] < $cfg['cooldown'] * 60 && (int) $item['alerted'] > 0) {
                    $item['bad_since'] = 0;
                    $state[$key] = $item;
                } else {
                    unset($state[$key]);
                }
            }
        };

        try {
            $active = Panel::query()->where('is_active', true)->whereIn('type', array_keys(PanelNodeService::TYPES))->get(['id', 'name']);
            $previous = $this->json('health_panel_fails');
            $activePanelIds = $active->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $activeKeys = array_map(static fn (int $id): string => 'panel:'.$id, $activePanelIds);
            $count = $active->count();
            $offset = $count > 0 ? ((int) $this->read('health_panel_off', 0) % $count) : 0;
            $startedAt = microtime(true);
            $done = 0;
            for ($index = 0; $index < $count; $index++) {
                if ($index > 0 && microtime(true) - $startedAt > $panelCheckBudgetSeconds) {
                    break;
                }
                $panel = $active[($offset + $index) % $count];
                $done++;
                try {
                    $result = $panelCheck ? $panelCheck((int) $panel->id) : $this->panels->testPanel((int) $panel->id);
                } catch (Throwable $e) {
                    Log::warning('Health monitor panel probe threw an exception.', ['panel_id' => $panel->id, 'exception' => $e::class]);
                    $result = ['ok' => false, 'msg' => 'Connection check failed.'];
                }
                $ok = (bool) ($result['ok'] ?? false);
                $fails = $ok ? 0 : ((int) ($previous[$panel->id] ?? 0) + 1);
                $previous[$panel->id] = $fails;
                $name = (string) $panel->name;
                $lines[] = ($ok ? '🟢 ' : '🔴 ').'پنل '.$name.($ok ? ': سالم' : ': خطا');
                $handle('panel:'.$panel->id, ! $ok && $fails >= $cfg['panel_fails'], 'پنل سرور «'.$name.'» در دسترس نیست', mb_substr((string) ($result['msg'] ?? 'نامشخص'), 0, 160));
            }
            foreach (array_keys($state) as $key) {
                if (str_starts_with($key, 'panel:') && ! in_array($key, $activeKeys, true)) {
                    unset($state[$key]);
                }
            }
            foreach (array_keys($previous) as $panelId) {
                if (! in_array((int) $panelId, $activePanelIds, true)) {
                    unset($previous[$panelId]);
                }
            }
            $this->write('health_panel_fails', json_encode($previous));
            $this->write('health_panel_off', (string) ($count > 0 ? ($offset + $done) % $count : 0));
        } catch (Throwable $e) {
            Log::warning('Health monitor panel check failed.', ['exception' => $e::class]);
            $lines[] = 'بررسی پنل‌ها انجام نشد.';
        }

        try {
            $from = date('Y-m-d H:i:s', $now - $cfg['window'] * 60);
            $from2h = date('Y-m-d H:i:s', $now - 7200);
            $rows = GatewayOrder::query()->where('created_at', '>=', $from2h)
                ->whereNotIn('status', ['PENDING', 'WAITING', 'CANCELED', 'CANCELLED', 'CANCLED_BY_USER'])
                ->orderByDesc('id')->get(['gateway', 'status', 'created_at', 'note']);
            foreach ($rows->groupBy('gateway') as $gateway => $orders) {
                $finishedWindow = $orders->filter(fn ($row) => (string) $row->created_at >= $from);
                // Expired payments are abandoned checkouts, not gateway failures;
                // they remain eligible for the separate two-hour no-sale rule.
                $window = $finishedWindow->reject(fn ($row) => $row->status === 'EXPIRED');
                $failed = $window->where('status', 'FAILED')->count();
                $total = $window->count();
                $success = $window->whereIn('status', self::SUCCESS)->count();
                $rate = $total > 0 ? (int) round($failed * 100 / $total) : 0;
                $streak = $window->take($cfg['streak'])->count() >= $cfg['streak'] && $window->take($cfg['streak'])->every(fn ($row) => $row->status === 'FAILED');
                $noSale = $orders->count() >= $cfg['min_orders'] && $orders->whereIn('status', self::SUCCESS)->isEmpty();
                $bad = $streak || ($total >= $cfg['min_orders'] && $rate >= $cfg['rate']) || $noSale;
                $detail = $streak ? 'آخرین '.$cfg['streak'].' سفارش پشت‌سرهم ناموفق بود.' : ($total >= $cfg['min_orders'] && $rate >= $cfg['rate'] ? "{$failed} از {$total} سفارش ناموفق بود ({$rate}٪)." : ($noSale ? 'در دو ساعت اخیر هیچ سفارش موفقی ثبت نشده است.' : ''));
                $lines[] = ($bad ? '🔴 ' : '🟢 ').'درگاه '.$gateway.': '.$total.' سفارش، '.$failed.' خطا، '.$success.' موفق';
                $handle('gw:'.$gateway, $bad, 'درگاه «'.$gateway.'» مشکل دارد', $detail);
            }
            foreach (array_keys($state) as $key) {
                if (str_starts_with($key, 'gw:') && ! $rows->contains(fn ($row) => (string) $row->gateway === substr($key, 3))) {
                    $handle($key, false, 'درگاه «'.substr($key, 3).'»', '');
                }
            }
        } catch (Throwable $e) {
            Log::warning('Health monitor gateway check failed.', ['exception' => $e::class]);
            $lines[] = 'بررسی درگاه‌ها انجام نشد.';
        }

        $this->write('health_state', json_encode($state, JSON_UNESCAPED_UNICODE));
        $this->write('health_last', date('Y-m-d H:i:s', $now)." — {$alerts} هشدار");

        return ['skipped' => false, 'lines' => $lines, 'alerts' => $alerts];
    }

    public function snapshot(): array
    {
        return ['settings' => $this->settings(), 'last' => (string) $this->read('health_last', ''), 'state' => $this->json('health_state')];
    }

    private function notify(string $message, string $target): void
    {
        foreach (array_unique($target === 'all' ? $this->settings->adminIds() : array_slice($this->settings->adminIds(), 0, 1)) as $chatId) {
            try {
                $this->telegram->sendMessage($chatId, $message);
            } catch (Throwable $e) {
                Log::warning('Health alert Telegram delivery failed.', ['exception' => $e::class]);
            }
        }
    }

    private function read(string $key, mixed $default = ''): mixed
    {
        try {
            return DB::table('panel_settings')->where('setting_key', $key)->value('setting_value') ?? $default;
        } catch (Throwable $e) {
            Log::debug('Health monitor setting read failed.', ['key' => $key, 'exception' => $e::class]);

            return $default;
        }
    }

    private function write(string $key, string $value): void
    {
        try {
            DB::table('panel_settings')->updateOrInsert(['setting_key' => $key], ['setting_value' => $value]);
        } catch (Throwable $e) {
            Log::debug('Health monitor setting write failed.', ['key' => $key, 'exception' => $e::class]);
        }
    }

    private function json(string $key): array
    {
        $value = json_decode((string) $this->read($key, ''), true);

        return is_array($value) ? $value : [];
    }
}
