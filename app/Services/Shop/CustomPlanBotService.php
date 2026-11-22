<?php

declare(strict_types=1);

namespace App\Services\Shop;

use App\Models\CustomPlanSetting;
use App\Services\Crypto\CryptoPayService;
use App\Services\Gateways\OnlineGatewayService;
use Illuminate\Support\Facades\Schema;

class CustomPlanBotService
{
    public static function settings(): array
    {
        if (! class_exists('App\\Models\\CustomPlanSetting')) {
            return self::defaults();
        }

        if (! Schema::hasTable('custom_plan_settings')) {
            return self::defaults();
        }

        $settings = CustomPlanSetting::query()->find(1);

        if ($settings === null) {
            return self::defaults();
        }

        $row = $settings->toArray();

        return [
            'is_enabled' => (bool) ($row['is_active'] ?? ($settings->is_active ?? true)),
            'is_active' => (bool) ($row['is_active'] ?? ($settings->is_active ?? true)),
            'price_per_gb' => (int) $row['price_per_gb'],
            'price_per_day' => (int) $row['price_per_day'],
            'min_gb' => (float) $row['min_gb'],
            'max_gb' => (float) $row['max_gb'],
            'min_days' => (int) $row['min_days'],
            'max_days' => (int) $row['max_days'],
            'default_devices' => (int) ($row['default_devices'] ?? 1),
            'days_options' => CustomPlanConfigService::normalizeDaysOptions($row['days_options'] ?? null),
            'special_active' => (bool) ($row['special_active'] ?? true),
            'eco_active' => (bool) ($row['eco_active'] ?? true),
            'price_per_gb_eco' => (int) ($row['price_per_gb_eco'] ?? round((int) $row['price_per_gb'] * 0.7)),
            'price_per_day_eco' => (int) ($row['price_per_day_eco'] ?? round((int) $row['price_per_day'] * 0.7)),
            'auto_provision' => (bool) ($row['auto_provision'] ?? true),
            'match_tolerance' => (int) ($row['match_tolerance'] ?? 50),
            'auto_create_panel' => (int) ($row['auto_create_panel'] ?? 0),
            'auto_create_panel_eco' => (int) ($row['auto_create_panel_eco'] ?? 0),
        ];
    }

    private static function defaults(): array
    {
        return [
            'is_enabled' => true,
            'is_active' => true,
            'price_per_gb' => 5000,
            'price_per_day' => 1000,
            'min_gb' => 1.0,
            'max_gb' => 1000.0,
            'min_days' => 1,
            'max_days' => 365,
            'default_devices' => 1,
            'days_options' => [7, 14, 30, 60, 90, 180, 270, 360],
            'special_active' => true,
            'eco_active' => true,
            'price_per_gb_eco' => 3500,
            'price_per_day_eco' => 700,
            'auto_provision' => true,
            'match_tolerance' => 50,
            'auto_create_panel' => 0,
            'auto_create_panel_eco' => 0,
        ];
    }

    public static function priceFor(float $gb, int $days, string $tier = 'default'): array
    {
        $s = self::settings();

        if (empty($s['is_enabled']) || empty($s['is_active'])) {
            return [
                'ok' => false,
                'error' => 'این قابلیت در حال حاضر غیرفعال است.',
            ];
        }

        $minGb = (float) $s['min_gb'];
        $maxGb = (float) $s['max_gb'];
        $minDays = (int) $s['min_days'];
        $maxDays = (int) $s['max_days'];

        if ($gb < $minGb) {
            return [
                'ok' => false,
                'error' => 'حداقل حجم قابل انتخاب '.self::fmt($s['min_gb']).' گیگابایت است.',
            ];
        }

        if ($gb > $maxGb) {
            return [
                'ok' => false,
                'error' => 'حداکثر حجم قابل انتخاب '.self::fmt($s['max_gb']).' گیگابایت است.',
            ];
        }

        if ($days < $minDays) {
            return [
                'ok' => false,
                'error' => 'این مدت دیگر در دسترس نیست، لطفاً از ابتدا شروع کنید.',
            ];
        }

        if ($days > $maxDays || ! in_array($days, $s['days_options'], true)) {
            return [
                'ok' => false,
                'error' => 'این مدت دیگر در دسترس نیست، لطفاً از ابتدا شروع کنید.',
            ];
        }

        if (! in_array($tier, ['default', 'Economic'], true)
            || ($tier === 'default' && ! $s['special_active'])
            || ($tier === 'Economic' && ! $s['eco_active'])) {
            return ['ok' => false, 'error' => 'این نوع سرویس دیگر در دسترس نیست، لطفاً از ابتدا شروع کنید.'];
        }

        $perGb = (int) ($tier === 'Economic' ? $s['price_per_gb_eco'] : $s['price_per_gb']);
        $perDay = (int) ($tier === 'Economic' ? $s['price_per_day_eco'] : $s['price_per_day']);
        $total = (int) (round(($gb * $perGb + $days * $perDay) / 1000) * 1000);

        return [
            'ok' => true,
            'total' => $total,
            'gb' => $gb,
            'days' => $days,
            'breakdown' => [
                'gb_price' => $perGb,
                'day_price' => $perDay,
            ],
        ];
    }

    private static function fmt($n): string
    {
        $f = (float) $n;
        if (floor($f) == $f) {
            return (string) (int) $f;
        }

        return rtrim(rtrim(number_format($f, 2, '.', ''), '0'), '.');
    }

    public static function buildOrderText(float $gb, int $days, int $total, string $tier = 'default'): string
    {
        return 'سفارش پلن سفارشی ('.($tier === 'Economic' ? 'اقتصادی' : 'ویژه').'): '.self::fmt($gb).' گیگابایت / '.$days.' روز - جمع: '.number_format($total).' تومان';
    }

    public static function paymentMethodsRows(string $mode = 'buy'): array
    {
        $rows = [
            [
                [
                    'text' => '💰 | کیف پول',
                    'callback_data' => 'pay_wallet:custom:'.$mode,
                ],
            ],
        ];

        try {
            if (class_exists('App\\Services\\Gateways\\OnlineGatewayService')) {
                $gwRows = OnlineGatewayService::buttonRows($mode);
                foreach ($gwRows as $r) {
                    $rows[] = $r;
                }
            }
        } catch (\Throwable $e) {
            // ignore if not loadable in test context
        }

        try {
            if (class_exists('App\\Services\\Crypto\\CryptoPayService')) {
                $netRows = CryptoPayService::nets();
                foreach ($netRows as $r) {
                    $rows[] = $r;
                }
            }
        } catch (\Throwable $e) {
            // ignore if not loadable in test context
        }

        return $rows;
    }
}
