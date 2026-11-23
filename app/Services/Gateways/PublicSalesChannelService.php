<?php

declare(strict_types=1);

namespace App\Services\Gateways;

use App\Models\GatewayOrder;
use App\Models\Payment;
use App\Models\User;
use App\Services\Panel\PanelSettingsService;
use App\Services\Plan\PlanService;
use App\Services\Telegram\TelegramService;
use App\Support\JalaliDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Public, privacy-preserving announcements for successfully settled gateway orders. */
class PublicSalesChannelService
{
    private const SLOTS = [
        'title' => ['✅', 'عنوان پیام'], 'cust' => ['👤', 'بخش مشتری'],
        'user' => ['🔹', 'نام کاربری'], 'uid' => ['🔹', 'شناسه'],
        'order' => ['📦', 'بخش سفارش'], 'type' => ['🔹', 'نوع'],
        'plan' => ['🔹', 'پلن'], 'pay' => ['🔹', 'روش پرداخت'],
        'amount' => ['🔹', 'مبلغ'], 'time' => ['🕐', 'زمان'],
        'privacy' => ['🔒', 'پیام حفظ حریم خصوصی'], 'instant' => ['⚡', 'پیام تحویل آنی'],
    ];

    public function __construct(
        private readonly TelegramService $telegram,
        private readonly PanelSettingsService $settings,
        private readonly PlanService $plans,
    ) {}

    /** @return array<string, array{0:string,1:string}> */
    public static function slots(): array
    {
        return self::SLOTS;
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        $values = $this->settings->overrides();
        $emojis = json_decode((string) ($values['gw_pub_emojis'] ?? ''), true);

        return [
            'on' => ($values['gw_pub_on'] ?? '0') === '1',
            'chat' => (string) ($values['gw_pub_chat'] ?? ''),
            'wallet' => ($values['gw_pub_wallet'] ?? '0') === '1',
            'amount' => ($values['gw_pub_amount'] ?? '0') === '1',
            'footer' => ($values['gw_pub_footer'] ?? '1') === '1',
            'emojis' => is_array($emojis) ? $emojis : [],
            'status' => (string) ($values['gw_pub_status'] ?? 'هنوز ارسالی ثبت نشده است.'),
        ];
    }

    /** @param array<string, mixed> $order */
    public function build(array $order): ?string
    {
        $config = $this->settings();
        $wallet = ($order['kind'] ?? '') === 'wallet';
        if ($wallet && ! $config['wallet']) {
            return null;
        }

        $chatId = (string) ($order['chat_id'] ?? '');
        $user = User::query()->where('chat_id', $chatId)->first();
        $payment = ! $wallet && ! empty($order['payment_id'])
            ? Payment::query()->find((int) $order['payment_id'])
            : null;

        $kind = (string) ($order['kind'] ?? '');
        $type = $wallet ? 'شارژ کیف پول' : ($kind === 'renew' ? 'تمدید اکانت' : 'خرید اکانت');
        $planText = '';
        if ($payment !== null) {
            // GatewayOrder.kind is the immutable checkout intent. Payment.client_id
            // is replaced with the remote id after a successful new purchase,
            // so using it here would mislabel every newly provisioned account
            // as a renewal (the announcement is intentionally sent post-settlement).
            if ($kind !== 'buy' && $kind !== 'renew'
                && ! empty($payment->client_id) && (string) $payment->client_id !== Payment::NEW_CLIENT) {
                $type = 'تمدید اکانت';
            }
            if (! empty($payment->custom_gb)) {
                $gb = rtrim(rtrim(number_format((float) $payment->custom_gb, 2, '.', ''), '0'), '.');
                $planText = $gb.' گیگ | '.(int) $payment->custom_days.' روزه';
            } elseif (! empty($payment->plan_id)) {
                try {
                    $plan = $this->plans->findById((string) $payment->plan_id);
                    $title = trim((string) ($this->plans->parsePlanTitle((string) ($plan['title'] ?? ''), true)['text'] ?? ''));
                    if ($title !== '' && ! str_contains($title, 'نامشخص')) {
                        $planText = $title;
                    }
                } catch (Throwable) {
                    // A missing seller catalogue must not block the public notice.
                }
            }
        }

        $paidAt = $order['paid_at'] ?? now();
        $time = $paidAt instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($paidAt)
            : new \DateTimeImmutable((string) $paidAt, new \DateTimeZone('Asia/Tehran'));
        $time = $time->setTimezone(new \DateTimeZone('Asia/Tehran'));
        $jalali = JalaliDate::gregorianToJalali((int) $time->format('Y'), (int) $time->format('n'), (int) $time->format('j'));
        $when = sprintf('%04d/%02d/%02d — %s', $jalali['year'], $jalali['month'], $jalali['day'], $time->format('H:i'));
        $e = fn (string $slot): string => $this->emoji($slot, $config['emojis']);
        $html = $e('title')." <b>تحویل موفق سفارش</b>\n\n";
        $html .= '┌ '.$e('cust')." <b>مشتری</b>\n";
        $html .= '│ '.$e('user').' نام کاربری: <code>'.self::escape(self::maskUsername((string) ($user?->telegram_id ?? '')))."</code>\n";
        $html .= '│ '.$e('uid').' شناسه: <code>'.self::escape(self::maskId($chatId))."</code>\n│\n";
        $html .= '├ '.$e('order')." <b>سفارش</b>\n";
        $html .= '│ '.$e('type').' نوع: '.self::escape($type)."\n";
        if ($planText !== '') {
            $html .= '│ '.$e('plan').' پلن: '.self::escape($planText)."\n";
        }
        $html .= '│ '.$e('pay')." روش پرداخت: درگاه آنلاین\n";
        if ($config['amount']) {
            $html .= '│ '.$e('amount').' مبلغ: '.number_format((int) ($order['amount_toman'] ?? 0))." تومان\n";
        }
        $html .= "│\n└ ".$e('time').' زمان: '.self::escape($when)."\n\n";
        $html .= $e('privacy')." اطلاعات مشتری محافظت‌شده است\n".$e('instant').' تحویل آنی و خودکار';

        if ($config['footer']) {
            try {
                $username = (string) ($this->telegram->getMe()['username'] ?? '');
                if (preg_match('/^[A-Za-z0-9_]{3,64}$/', $username)) {
                    $html .= "\n\n@".$username;
                }
            } catch (Throwable) {
                // Footer is optional and must not block an announcement.
            }
        }

        return $html;
    }

    public static function maskUsername(string $username): string
    {
        $username = ltrim(trim($username), '@');
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $username)) {
            return 'بدون نام‌کاربری';
        }
        $keep = strlen($username) >= 7 ? 2 : 1;

        return '@'.substr($username, 0, $keep).'•••'.substr($username, -$keep);
    }

    public static function maskId(string $id): string
    {
        $id = preg_replace('/\D/', '', $id) ?? '';
        if ($id === '') {
            return '•••';
        }
        $keep = strlen($id) >= 7 ? 3 : 1;

        return substr($id, 0, $keep).'•••'.substr($id, -$keep);
    }

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Create the durable one-per-order outbox row without affecting settlement if storage is unavailable. */
    public function enqueue(int $orderId): void
    {
        try {
            DB::table('public_sales_announcements')->insertOrIgnore([
                'gateway_order_id' => $orderId,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Could not enqueue public sales announcement.', ['gateway_order_id' => $orderId, 'error' => $e->getMessage()]);
        }
    }

    /** Claim and attempt a single outbox delivery. Terminal/ambiguous states are never retried. */
    public function dispatch(int $orderId): void
    {
        try {
            $this->enqueue($orderId);
            $claim = DB::transaction(function () use ($orderId): ?object {
                $row = DB::table('public_sales_announcements')->where('gateway_order_id', $orderId)->lockForUpdate()->first();
                if ($row === null || $row->status !== 'pending') {
                    return null;
                }
                DB::table('public_sales_announcements')->where('id', $row->id)->update([
                    'status' => 'sending', 'attempted_at' => now(), 'updated_at' => now(),
                ]);

                return $row;
            });
            if ($claim === null) {
                return;
            }

            $order = GatewayOrder::query()->find($orderId);
            $config = $this->settings();
            if ($order === null || $order->status !== 'COMPLETED' || ! $config['on'] || $this->normalizeChat($config['chat']) === '' || ($order->kind === 'wallet' && ! $config['wallet'])) {
                $this->finish((int) $claim->id, 'skipped', 'اعلان عمومی غیرفعال است یا کانال تنظیم نشده است.');

                return;
            }

            $html = $this->build($order->toArray());
            if ($html === null) {
                $this->finish((int) $claim->id, 'skipped', 'اعلان این نوع سفارش غیرفعال است.');

                return;
            }

            $response = $this->telegram->sendMessage($this->normalizeChat($config['chat']), $html, [
                'parse_mode' => 'HTML', 'disable_web_page_preview' => true,
            ]);
            if (($response['ok'] ?? false) !== true) {
                throw new \RuntimeException((string) ($response['description'] ?? 'پاسخ نامعتبر تلگرام'));
            }
            $this->finish((int) $claim->id, 'sent', 'ارسال موفق');
            $this->status('آخرین ارسال موفق: ');
        } catch (Throwable $e) {
            $error = $this->safeError($e);
            Log::warning('Public sales announcement failed.', ['gateway_order_id' => $orderId, 'error' => $error]);
            try {
                $rowId = DB::table('public_sales_announcements')->where('gateway_order_id', $orderId)->value('id');
                if ($rowId !== null) {
                    $this->finish((int) $rowId, 'failed', $error);
                }
            } catch (Throwable $storageError) {
                Log::warning('Could not persist public sales announcement failure.', ['gateway_order_id' => $orderId]);
            }
            $this->status('خطای ارسال: '.$error.' — ');
        }
    }

    /** @return array{ok:bool,error:string} */
    public function sendTest(): array
    {
        $chat = $this->normalizeChat($this->settings()['chat']);
        if ($chat === '') {
            return ['ok' => false, 'error' => 'شناسهٔ کانال تنظیم نشده است.'];
        }
        $config = $this->settings();
        $e = fn (string $slot): string => $this->emoji($slot, $config['emojis']);
        $html = $e('title')." <b>تحویل موفق سفارش</b> (نمونه)\n\n";
        $html .= '┌ '.$e('cust')." <b>مشتری</b>\n│ ".$e('user').' نام کاربری: <code>@al•••ei</code>'."\n│ ".$e('uid').' شناسه: <code>123•••789</code>'."\n│\n";
        $html .= '├ '.$e('order')." <b>سفارش</b>\n│ ".$e('type')." نوع: خرید اکانت\n│ ".$e('plan')." پلن: ۳۰ گیگ | ۳۰ روزه\n│ ".$e('pay')." روش پرداخت: درگاه آنلاین\n";
        if ($config['amount']) {
            $html .= '│ '.$e('amount')." مبلغ: 250,000 تومان\n";
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tehran'));
        $jalali = JalaliDate::gregorianToJalali((int) $now->format('Y'), (int) $now->format('n'), (int) $now->format('j'));
        $when = sprintf('%04d/%02d/%02d — %s', $jalali['year'], $jalali['month'], $jalali['day'], $now->format('H:i'));
        $html .= "│\n└ ".$e('time').' زمان: '.$when."\n\n".$e('privacy')." اطلاعات مشتری محافظت‌شده است\n".$e('instant').' تحویل آنی و خودکار';
        try {
            $response = $this->telegram->sendMessage($chat, $html, ['parse_mode' => 'HTML', 'disable_web_page_preview' => true]);
            $ok = ($response['ok'] ?? false) === true;
            $error = $ok ? '' : (string) ($response['description'] ?? 'پاسخ نامعتبر تلگرام');
        } catch (Throwable $e) {
            $ok = false;
            $error = $this->safeError($e);
        }
        $this->status($ok ? 'آخرین ارسال آزمایشی موفق: ' : 'خطای ارسال آزمایشی: '.$error.' — ');

        return ['ok' => $ok, 'error' => $error];
    }

    private function emoji(string $slot, array $config): string
    {
        $default = self::SLOTS[$slot][0] ?? '🔹';
        $item = is_array($config[$slot] ?? null) ? $config[$slot] : [];
        $character = trim((string) ($item['emoji'] ?? '')) ?: $default;
        $id = preg_replace('/\D/', '', (string) ($item['custom'] ?? '')) ?? '';
        $character = self::escape($character);

        return $id !== '' ? '<tg-emoji emoji-id="'.$id.'">'.$character.'</tg-emoji>' : $character;
    }

    private function normalizeChat(string $chat): string
    {
        $chat = trim($chat);
        if (preg_match('/^-?\d{5,20}$/', $chat)) {
            return $chat;
        }
        $chat = ltrim($chat, '@');

        return preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $chat) ? '@'.$chat : '';
    }

    private function finish(int $id, string $status, string $error): void
    {
        DB::table('public_sales_announcements')->where('id', $id)->update([
            'status' => $status, 'last_error' => mb_substr($error, 0, 1000), 'updated_at' => now(),
        ]);
    }

    private function safeError(Throwable $exception): string
    {
        $error = $exception->getMessage();
        $token = trim((string) config('connectix_bot.telegram.token', ''));
        if ($token !== '') {
            $error = str_replace([$token, rawurlencode($token)], '[redacted]', $error);
        }
        $error = preg_replace('~(https?://api\.telegram\.org/bot)[^/\s]+~i', '$1[redacted]', $error) ?? $error;

        return mb_substr($error, 0, 500);
    }

    private function status(string $prefix): void
    {
        try {
            $this->settings->saveOverrides(['gw_pub_status' => $prefix.now()->format('Y-m-d H:i')]);
        } catch (Throwable $e) {
            Log::warning('Could not update public sales channel status.', ['error' => $e->getMessage()]);
        }
    }
}
