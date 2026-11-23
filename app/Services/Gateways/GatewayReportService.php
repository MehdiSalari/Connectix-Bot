<?php

declare(strict_types=1);

namespace App\Services\Gateways;

use App\Services\Panel\PanelSettingsService;
use App\Services\Telegram\TelegramService;
use App\Support\JalaliCalendar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Read-only daily sales and gateway health report ported from v8. */
class GatewayReportService
{
    private const DEFAULT_TIME = '23:55';

    public function __construct(
        private readonly PanelSettingsService $settings,
        private readonly TelegramService $telegram,
    ) {}

    /** @return array{enabled:bool,chat:string,time:string,last:string,status:string} */
    public function settingsView(): array
    {
        $values = $this->settings->overrides();
        $time = trim((string) ($values['gw_report_time'] ?? self::DEFAULT_TIME));

        return [
            'enabled' => ($values['gw_report_on'] ?? '0') === '1',
            'chat' => self::normalizeChat((string) ($values['gw_report_chat'] ?? '')),
            'time' => preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) === 1 ? $time : self::DEFAULT_TIME,
            'last' => (string) ($values['gw_report_last'] ?? ''),
            'status' => (string) ($values['gw_report_status'] ?? ''),
        ];
    }

    /** @return array<string,string> */
    public function save(array $input): array
    {
        $chat = self::normalizeChat((string) ($input['chat'] ?? ''));
        if ($chat !== '' && preg_match('/^(?:@[A-Za-z][A-Za-z0-9_]{4,31}|-?\d{5,20})$/', $chat) !== 1) {
            throw new \InvalidArgumentException('شناسهٔ کانال نامعتبر است (مثل -1001234567890 یا @channel).');
        }

        $time = trim((string) ($input['time'] ?? self::DEFAULT_TIME));
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $time = self::DEFAULT_TIME;
        }

        $this->settings->saveOverrides([
            'gw_report_on' => ! empty($input['enabled']) ? '1' : '0',
            'gw_report_chat' => $chat,
            'gw_report_time' => $time,
        ]);

        return $this->settingsView();
    }

    /** Convert Persian/Arabic digits and bare numeric channel ids like v8. */
    public static function normalizeChat(string $value): string
    {
        $value = strtr(trim($value), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $value = preg_replace('/\s+/u', '', $value) ?? '';
        if ($value === '' || str_starts_with($value, '@') || str_starts_with($value, '-')) {
            return $value;
        }
        if (! ctype_digit($value)) {
            return $value;
        }

        return str_starts_with($value, '100') && strlen($value) >= 13 ? '-'.$value : '-100'.$value;
    }

    public static function methodLabel(string $method): string
    {
        $method = strtolower(trim($method));
        if ($method === '' || $method === 'null') {
            return 'نامشخص';
        }

        return match ($method) {
            'card' => 'کارت به کارت',
            'wallet' => 'کیف پول',
            'loyalty' => 'امتیاز وفاداری',
            'crypto', 'crypto_ton', 'crypto_trx' => 'ارز دیجیتال',
            'zarinpal' => 'درگاه زرین‌پال',
            'nextpay' => 'درگاه نکست‌پی',
            'nowpayments' => 'درگاه NOWPayments',
            'tetraminator' => 'درگاه تترامینیتور',
            'tetrapay' => 'درگاه تتراپی',
            default => $method,
        };
    }

    /** @return array<string,array<string,int|string>> */
    public function gatewayStats(string $from, string $to): array
    {
        $out = [];
        $rows = DB::table('gateway_orders')
            ->select('gateway', 'status', DB::raw('COUNT(*) AS count'), DB::raw('COALESCE(SUM(amount_toman),0) AS amount'))
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->groupBy('gateway', 'status')
            ->get();

        foreach ($rows as $row) {
            $gateway = (string) $row->gateway;
            $status = strtoupper((string) $row->status);
            $out[$gateway] ??= [
                'title' => GatewayConfigService::TITLES[$gateway] ?? $gateway,
                'total' => 0, 'paid' => 0, 'paid_sum' => 0, 'expired' => 0,
                'canceled' => 0, 'failed' => 0, 'late' => 0, 'late_sum' => 0, 'open' => 0,
            ];
            $count = (int) $row->count;
            $amount = (int) $row->amount;
            $out[$gateway]['total'] += $count;
            switch ($status) {
                case 'PAID':
                    $out[$gateway]['paid'] += $count;
                    $out[$gateway]['paid_sum'] += $amount;
                    break;
                case 'CREDITED':
                    $out[$gateway]['paid'] += $count;
                    $out[$gateway]['paid_sum'] += $amount;
                    $out[$gateway]['late'] += $count;
                    break;
                case 'REVIEW':
                    $out[$gateway]['late'] += $count;
                    $out[$gateway]['late_sum'] += $amount;
                    break;
                case 'DISMISSED':
                    $out[$gateway]['late'] += $count;
                    break;
                case 'EXPIRED':
                    $out[$gateway]['expired'] += $count;
                    break;
                case 'CANCELED':
                case 'CANCLED_BY_USER':
                    $out[$gateway]['canceled'] += $count;
                    break;
                case 'FAILED':
                    $out[$gateway]['failed'] += $count;
                    break;
                case 'PENDING':
                    $out[$gateway]['open'] += $count;
                    break;
            }
        }

        foreach ($out as &$gateway) {
            $gateway['rate'] = $gateway['total'] > 0 ? (int) round($gateway['paid'] * 100 / $gateway['total']) : 0;
        }
        unset($gateway);

        return $out;
    }

    /** Build an HTML report for [from,to), with all customer-level data aggregated away. */
    public function build(string $from, string $to, string $title): string
    {
        $payments = DB::table('payments')
            ->whereIn('is_paid', ['1', 'APPROVED'])
            ->whereRaw('COALESCE(approved_at, created_at) >= ?', [$from])
            ->whereRaw('COALESCE(approved_at, created_at) < ?', [$to])
            ->get(['method', 'price']);
        $byMethod = [];
        $salesCount = 0;
        $salesSum = 0;
        foreach ($payments as $payment) {
            $label = self::methodLabel((string) $payment->method);
            $amount = JalaliCalendar::amount(str_replace('٬', '', (string) $payment->price));
            $byMethod[$label] ??= [0, 0];
            $byMethod[$label][0]++;
            $byMethod[$label][1] += $amount;
            $salesCount++;
            $salesSum += $amount;
        }
        uasort($byMethod, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        $walletRows = DB::table('wallet_transactions')
            ->where('operation', 'INCREASE')
            ->where('status', 'SUCCESS')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->get(['type', 'amount']);
        $topups = [];
        $topCount = 0;
        $topSum = 0;
        $walletLabels = [
            'BUY' => 'خرید', 'CARD_TO_CARD' => 'کارت به کارت', 'DONE_BY_ADMIN' => 'توسط ادمین',
            'CRYPTO' => 'ارز دیجیتال', 'ZARINPAL' => 'درگاه زرین‌پال', 'NEXTPAY' => 'درگاه نکست‌پی',
            'NOWPAYMENTS' => 'درگاه NOWPayments', 'TETRAMINATOR' => 'درگاه تترامینیتور',
            'TETRAPAY' => 'درگاه تتراپی', 'GIFT' => 'خرید کد هدیه', 'GIFT_REFUND' => 'بازگشت وجه هدیه',
        ];
        foreach ($walletRows as $transaction) {
            $label = $walletLabels[strtoupper((string) $transaction->type)] ?? 'نامشخص';
            $amount = JalaliCalendar::amount(str_replace('٬', '', (string) $transaction->amount));
            $topups[$label] ??= [0, 0];
            $topups[$label][0]++;
            $topups[$label][1] += $amount;
            $topCount++;
            $topSum += $amount;
        }
        uasort($topups, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        $newUsers = DB::table('users')->where('created_at', '>=', $from)->where('created_at', '<', $to)->count();
        $newAccounts = DB::table('clients')->where('created_at', '>=', $from)->where('created_at', '<', $to)->count();
        $gateways = $this->gatewayStats($from, $to);
        $late = DB::table('gateway_orders')->where('status', 'REVIEW')->selectRaw('COUNT(*) AS count, COALESCE(SUM(amount_toman),0) AS amount')->first();

        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $money = static fn (int $amount): string => number_format($amount).' تومان';
        $text = '📊 <b>'.$escape($title)."</b>\n🕐 ".$escape(substr($from, 0, 16)).' تا '.$escape(substr($to, 0, 16))."\n\n";
        $text .= '🛒 <b>فروش اشتراک:</b> '.$salesCount.' عدد — <b>'.$money($salesSum)."</b>\n";
        foreach ($byMethod as $label => $totals) {
            $text .= '   • '.$escape($label).': '.$totals[0].' عدد — '.$money($totals[1])."\n";
        }
        if ($byMethod === []) {
            $text .= "   • موردی ثبت نشده\n";
        }
        $text .= "\n👝 <b>شارژ کیف پول:</b> ".$topCount.' بار — <b>'.$money($topSum)."</b>\n";
        foreach ($topups as $label => $totals) {
            $text .= '   • '.$escape($label).': '.$totals[0].' بار — '.$money($totals[1])."\n";
        }
        if ($topups === []) {
            $text .= "   • موردی ثبت نشده\n";
        }
        if ($gateways !== []) {
            $text .= "\n🌐 <b>درگاه‌های آنلاین:</b>\n";
            foreach ($gateways as $gateway) {
                $text .= '   • '.$escape($gateway['title']).': '.$gateway['total'].' سفارش، '.$gateway['paid'].' موفق ('.$gateway['rate'].'٪) — '.$money($gateway['paid_sum'])
                    .($gateway['expired'] > 0 ? '، '.$gateway['expired'].' منقضی' : '')
                    .($gateway['late'] > 0 ? '، '.$gateway['late'].' دیرهنگام' : '')."\n";
            }
        }
        $text .= "\n👥 کاربر جدید: <b>".$newUsers.'</b> — اکانت جدید: <b>'.$newAccounts."</b>\n";
        if ((int) ($late->count ?? 0) > 0) {
            $text .= "\n⚠️ <b>".(int) $late->count.' پرداخت دیرهنگام در انتظار تصمیم</b> ('.$money((int) $late->amount).') — از صفحهٔ سفارش‌های درگاه تعیین تکلیف کنید.';
        }

        return $text;
    }

    /** Manual test: today's totals so far, posted to the configured destination. */
    public function sendNow(): array
    {
        $settings = $this->settingsView();
        if ($settings['chat'] === '') {
            return ['ok' => false, 'error' => 'شناسهٔ کانال تنظیم نشده است.'];
        }
        $now = now('Asia/Tehran');
        $from = $now->copy()->startOfDay();
        try {
            $report = $this->build($from->toDateTimeString(), $now->toDateTimeString(), $this->title($now).' (ارسال دستی)');
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'ساخت گزارش آزمایشی ناموفق بود؛ لاگ فنی سرور را بررسی کنید.'];
        }
        $result = $this->post($settings['chat'], $report);
        $this->settings->saveOverrides(['gw_report_status' => ($result['ok'] ? 'آخرین ارسال دستی موفق: ' : 'خطای ارسال دستی: '.$result['error'].' — ').$now->format('Y-m-d H:i')]);

        return $result;
    }

    /** Scheduler hook. The day is claimed before send, matching v8's no-repeat-on-failure policy. */
    public function runIfDue(): array
    {
        $settings = $this->settingsView();
        $now = now('Asia/Tehran');
        if (! $settings['enabled'] || $settings['chat'] === '' || $settings['last'] === $now->toDateString() || $now->format('H:i') < $settings['time']) {
            return ['ok' => true, 'skipped' => true];
        }

        $this->settings->saveOverrides(['gw_report_last' => $now->toDateString()]);
        $from = $now->copy()->startOfDay();
        try {
            $report = $this->build($from->toDateTimeString(), $now->toDateTimeString(), $this->title($now));
            $result = $this->post($settings['chat'], $report);
        } catch (\Throwable) {
            $result = ['ok' => false, 'error' => 'ساخت گزارش روزانه ناموفق بود؛ لاگ فنی سرور را بررسی کنید.'];
        }
        $this->settings->saveOverrides(['gw_report_status' => ($result['ok'] ? 'ارسال موفق: ' : 'خطای ارسال: '.$result['error'].' — ').$now->format('Y-m-d H:i')]);

        return $result + ['skipped' => false];
    }

    private function title(Carbon $date): string
    {
        $jalali = JalaliCalendar::fromGregorian((int) $date->format('Y'), (int) $date->format('n'), (int) $date->format('j'));

        return 'گزارش روزانهٔ فروش — '.sprintf('%04d/%02d/%02d', $jalali['year'], $jalali['month'], $jalali['day']);
    }

    private function post(string $chat, string $text): array
    {
        try {
            $response = $this->telegram->sendMessage($chat, $text, [
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

            return ($response['ok'] ?? false) === true
                ? ['ok' => true, 'error' => '']
                : ['ok' => false, 'error' => (string) ($response['description'] ?? 'پاسخی از تلگرام دریافت نشد.')];
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'ارسال گزارش به تلگرام ناموفق بود.'];
        }
    }
}
