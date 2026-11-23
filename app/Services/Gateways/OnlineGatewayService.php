<?php

declare(strict_types=1);

namespace App\Services\Gateways;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\GatewayOrder;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Panel\PanelSettingsService;
use App\Services\Payment\PaymentService;
use App\Services\Plan\PlanService;
use App\Services\Purchase\ClientProvisioner;
use App\Services\Purchase\PurchaseService;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Services\Wallet\DepositService;
use App\Services\Wallet\WalletService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OnlineGatewayService
{
    private const TETRAMINATOR_BASE = 'https://api.tetraminator.com/v1';

    private const TETRAPAY_BASE = 'https://api.tetra98.com/api/v1';

    public const EXPIRY_MINUTES = 45;

    /** Gateway-specific invoice lifetime, matching the v8 gateway metadata. */
    public static function expiryMinutes(string $gateway): int
    {
        return $gateway === 'tetraminator' ? 60 : self::EXPIRY_MINUTES;
    }

    private const PROCESSING_LEASE_MINUTES = 5;

    public function __construct(
        private readonly TelegramService $telegram,
        private readonly PaymentService $payments,
        private readonly WalletService $wallets,
        private readonly UserStateService $state,
        private readonly PanelSettingsService $panelSettings,
        private readonly PurchaseService $purchase,
        private readonly PlanService $plans,
        private readonly ClientProvisioner $provisioner,
        private readonly DepositService $deposits,
        private readonly PublicSalesChannelService $publicSales,
    ) {}

    public static function meta(): array
    {
        return [
            'zarinpal' => [
                'title' => 'درگاه زرین‌پال',
                'emoji' => '🟡',
                'unit' => 'rial',
                'sort' => 10,
            ],
            'nextpay' => [
                'title' => 'درگاه نکست‌پی',
                'emoji' => '🔵',
                'unit' => 'toman',
                'sort' => 20,
            ],
            'nowpayments' => [
                'title' => 'درگاه NOWPayments (کریپتو)',
                'emoji' => '🪙',
                'unit' => 'toman',
                'sort' => 30,
            ],
            'tetraminator' => [
                'title' => 'درگاه تترامینیتور',
                'emoji' => '💎',
                'unit' => 'toman',
                'sort' => 40,
            ],
            'tetrapay' => [
                'title' => 'درگاه تتراپی',
                'emoji' => '💠',
                'unit' => 'rial',
                'sort' => 50,
            ],
        ];
    }

    public static function activeDrivers(): array
    {
        try {
            return PaymentGateway::query()
                ->where('is_active', true)
                ->where(function ($query): void {
                    $query->where(function ($zarinpal): void {
                        $zarinpal->where('gateway_name', 'zarinpal')
                            ->whereNotNull('merchant_id')
                            ->where('merchant_id', '!=', '');
                    })->orWhere(function ($other): void {
                        $other->where('gateway_name', '!=', 'zarinpal')
                            ->whereNotNull('api_key')
                            ->where('api_key', '!=', '');
                    });
                })
                ->get()
                ->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function buttonRows(string $mode): array
    {
        $rows = [];
        try {
            $drivers = self::activeDrivers();
            foreach ($drivers as $driver) {
                $meta = self::meta()[$driver['gateway_name']] ?? null;
                if (! $meta) {
                    continue;
                }
                if ($driver['gateway_name'] === 'nowpayments') {
                    $cfg = json_decode((string) ($driver['config_json'] ?? ''), true);
                    $rate = (float) ($cfg['usd_rate_toman'] ?? 0);
                    if ($rate <= 0) {
                        continue;
                    }
                }
                $rows[] = [
                    [
                        'text' => $meta['emoji'].' | '.$meta['title'],
                        'callback_data' => 'gw_go:'.$driver['gateway_name'].':'.($mode === 'wallet' ? 'wallet' : 'buy'),
                    ],
                ];
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $rows;
    }

    /** Runtime options ported from v8 gateways/index.php. */
    public function gatewayOptions(): array
    {
        $overrides = $this->panelSettings->overrides();

        return [
            'open_limit' => max(0, min(50, (int) ($overrides['gw_open_limit'] ?? 3))),
            'order_cooldown' => max(0, min(3600, (int) ($overrides['gw_order_cooldown'] ?? 10))),
            'msg_open' => trim((string) ($overrides['gw_msg_open'] ?? '')) ?: "شما {limit} فاکتور پرداخت باز دارید. ابتدا یکی از فاکتورهای قبلی را پرداخت یا لغو کنید:\n{list}",
            'msg_cooldown' => trim((string) ($overrides['gw_msg_cooldown'] ?? '')) ?: 'برای ثبت فاکتور جدید، لطفاً {seconds} ثانیه صبر کنید.',
            'notify_paid' => filter_var($overrides['gw_notify_paid'] ?? '1', FILTER_VALIDATE_BOOL),
            'late_auto' => filter_var($overrides['gw_late_auto'] ?? '0', FILTER_VALIDATE_BOOL),
            'late_auto_max' => max(0, (int) ($overrides['gw_late_auto_max'] ?? 0)),
        ];
    }

    /** Persist only the gateway behavior options; provider secrets stay in payment_gateways. */
    public function saveGatewayOptions(array $options): void
    {
        $this->panelSettings->saveOverrides([
            'gw_open_limit' => (string) max(0, min(50, (int) ($options['open_limit'] ?? 3))),
            'gw_order_cooldown' => (string) max(0, min(3600, (int) ($options['order_cooldown'] ?? 10))),
            'gw_msg_open' => trim((string) ($options['msg_open'] ?? '')),
            'gw_msg_cooldown' => trim((string) ($options['msg_cooldown'] ?? '')),
            'gw_notify_paid' => ! empty($options['notify_paid']) ? '1' : '0',
            'gw_late_auto' => ! empty($options['late_auto']) ? '1' : '0',
            'gw_late_auto_max' => (string) max(0, (int) ($options['late_auto_max'] ?? 0)),
        ]);
    }

    public function createOrder(string $chatId, string $driver, string $mode, array $state, int $amountToman = 0): array
    {
        $lock = Cache::lock('connectix:gateway-create:'.$chatId, 120);
        if (! $lock->get()) {
            return ['ok' => false, 'text' => 'درخواست پرداخت قبلی شما در حال ثبت است؛ چند لحظه دیگر تلاش کنید.', 'kb' => [], 'order' => null];
        }

        try {
            return $this->createOrderLocked($chatId, $driver, $mode, $state, $amountToman);
        } finally {
            $lock->release();
        }
    }

    /** Caller must hold connectix:gateway-create:{chatId}. */
    private function createOrderLocked(string $chatId, string $driver, string $mode, array $state, int $amountToman = 0): array
    {
        $gateway = PaymentGateway::query()
            ->where('gateway_name', $driver)
            ->where('is_active', true)
            ->first();

        if (! $gateway) {
            return ['ok' => false, 'text' => 'این درگاه فعال نیست.', 'kb' => [], 'order' => null];
        }

        $mode = $mode === 'wallet' ? 'wallet' : 'buy';
        $payment = null;
        $walletTransaction = null;
        $customPlan = $mode === 'buy' && ! empty($state['custom_plan']);

        if ($mode === 'wallet') {
            $amountToman = (int) ($state['amount'] ?? $amountToman);
        } elseif ($customPlan) {
            $planId = 'custom';
            $price = (string) (int) round((float) ($state['final_price'] ?? $state['price'] ?? 0));
            $amountToman = (int) $price;
        } else {
            $planId = trim((string) ($state['plan'] ?? ''));
            $price = $this->purchase->priceFor($state);
            $amountToman = (int) str_replace(',', '', $price);
        }

        if ($amountToman <= 0) {
            return ['ok' => false, 'text' => 'مبلغ سفارش معتبر نیست.', 'kb' => [], 'order' => null];
        }

        $min = max((int) ($gateway->min_amount ?? 0), $driver === 'tetraminator' ? 50000 : 0);
        if ((int) $min > 0 && $amountToman < (int) $min) {
            return ['ok' => false, 'text' => 'حداقل مبلغ برای این درگاه '.number_format((int) $min).' تومان است.', 'kb' => [], 'order' => null];
        }

        if ($driver === 'tetraminator' && $amountToman > 10000000) {
            return ['ok' => false, 'text' => 'حداکثر مبلغ تترامینیتور ۱۰٬۰۰۰٬۰۰۰ تومان است؛ روش پرداخت دیگری انتخاب کنید.', 'kb' => [], 'order' => null];
        }

        if ($mode === 'buy') {
            $plan = $customPlan ? ['id' => 'custom'] : ($planId !== '' ? $this->plans->findSellableById($planId) : null);
            $clientId = $customPlan ? Payment::NEW_CLIENT : $this->purchase->resolveClientId($state);

            if ($plan === null || $clientId === null) {
                return ['ok' => false, 'text' => 'اطلاعات سفارش معتبر نیست؛ لطفاً خرید را از ابتدا انجام دهید.', 'kb' => [], 'order' => null];
            }
        }

        $options = $this->gatewayOptions();
        $openOrders = $this->openOrdersForChat($chatId);
        $openLimit = (int) $options['open_limit'];

        if ($openLimit > 0) {
            if ($openOrders->count() >= $openLimit) {
                return $this->openLimitResponse($openOrders, $openLimit, (string) $options['msg_open']);
            }

            $cooldown = (int) $options['order_cooldown'];
            if ($cooldown > 0) {
                $lastCreatedAt = GatewayOrder::query()->where('chat_id', $chatId)->max('created_at');
                if ($lastCreatedAt !== null) {
                    $elapsed = Carbon::parse((string) $lastCreatedAt, 'Asia/Tehran')->diffInSeconds(Carbon::now('Asia/Tehran'), false);
                    if ($elapsed < $cooldown) {
                        $remaining = max(1, $cooldown - max(0, (int) $elapsed));
                        $message = str_replace('{seconds}', (string) $remaining, (string) $options['msg_cooldown']);

                        return ['ok' => false, 'text' => $message, 'kb' => [], 'order' => null];
                    }
                }
            }
        } else {
            foreach ($openOrders as $previous) {
                $this->markFailed((int) $previous->id, 'CANCELED');
            }
        }

        // Create the real ledger row before the external provider call. A
        // gateway order must never settle a placeholder payment or an
        // untracked wallet top-up.
        if ($mode === 'wallet') {
            $walletTransaction = $this->wallets->createPendingDeposit(
                $chatId,
                $amountToman,
                WalletTransactionType::Gateway,
            );

            if ($walletTransaction === null) {
                return ['ok' => false, 'text' => 'کیف پول برای ثبت سفارش درگاه در دسترس نیست.', 'kb' => [], 'order' => null];
            }
        } else {
            $payment = $this->payments->create(
                chatId: $chatId,
                clientId: $clientId,
                planId: $planId,
                price: $price,
                method: PaymentMethod::Gateway,
                status: null,
                coupon: isset($state['coupon_code']) ? (string) $state['coupon_code'] : null,
            );

            if ($payment === null) {
                return ['ok' => false, 'text' => 'ثبت سفارش ناموفق بود؛ لطفاً دوباره تلاش کنید.', 'kb' => [], 'order' => null];
            }

            if ($customPlan) {
                $payment->forceFill([
                    'custom_gb' => (float) ($state['gb'] ?? 0),
                    'custom_days' => (int) ($state['days'] ?? 0),
                    'custom_group' => (string) ($state['tier'] ?? 'default'),
                ])->save();
            }
        }

        $config = json_decode((string) ($gateway->config_json ?? ''), true) ?: [];
        // Fork parity: the callback controller recovers `t` with a strict
        // hex filter ([a-f0-9]), so the token must be hex or every real
        // return URL would 404.
        $token = bin2hex(random_bytes(16));
        $callback = rtrim((string) config('app.url'), '/').'/pay/gateway/callback?t='.$token.'&gw='.$driver;

        try {
            if ($driver === 'zarinpal') {
                $merchantId = $gateway->merchant_id ?: $gateway->api_key;
                $amountSent = $amountToman * 10;
                $res = Http::post('https://id.zarinpal.com/pg/v4/PaymentRequest', [
                    'merchant_id' => $merchantId,
                    'amount' => $amountSent,
                    'description' => 'سفارش پرداخت',
                    'callback_url' => $callback,
                    'metadata' => ['email' => '', 'mobile' => ''],
                ]);
                $data = $res->json();
                $authority = $data['data']['authority'] ?? null;
                if (($data['data']['code'] ?? null) !== 100 || empty($authority)) {
                    $this->failPendingLedger($payment, $walletTransaction);

                    return ['ok' => false, 'text' => 'این درگاه فعال نیست.', 'kb' => [], 'order' => null];
                }
                $payUrl = $data['data']['pay_url'] ?? ('https://id.zarinpal.com/pg/StartPay/'.$authority);
                $order = GatewayOrder::query()->create([
                    'token' => $token,
                    'chat_id' => $chatId,
                    'kind' => $mode,
                    'payment_id' => $payment?->id,
                    'wallet_tx_id' => $walletTransaction?->id,
                    'gateway' => 'zarinpal',
                    'amount_toman' => $amountToman,
                    'amount_sent' => $amountSent,
                    'status' => 'WAITING',
                    'authority' => $authority,
                    'pay_url' => $payUrl,
                    'created_at' => Carbon::now('Asia/Tehran'),
                    'updated_at' => Carbon::now('Asia/Tehran'),
                ]);

                return ['ok' => true, 'text' => '', 'kb' => [], 'order' => $order];
            } elseif ($driver === 'nextpay') {
                $currency = strtoupper((string) ($gateway->currency ?: 'IRT'));
                $amountSent = $currency === 'IRR' ? $amountToman * 10 : $amountToman;
                $res = Http::post('https://api.nextpay.ir/np/gateway/token', [
                    'api_key' => $gateway->api_key,
                    'order_id' => Str::random(8),
                    'amount' => $amountSent,
                    'currency' => $currency,
                    'callback_url' => $callback,
                    'redirect_url' => $callback,
                ]);
                $data = $res->json();
                $code = $data['code'] ?? null;
                if ($code === -1 && ! empty($data['token'])) {
                    $authority = $data['token'];
                    $payUrl = 'https://nextpay.ir/np/gateway/'.$authority;
                } elseif ($code === -1 && ! empty($data['trans_id'])) {
                    $authority = $data['trans_id'];
                    $payUrl = 'https://nextpay.ir/np/gateway/payment/'.$authority;
                } else {
                    $this->failPendingLedger($payment, $walletTransaction);

                    return ['ok' => false, 'text' => 'این درگاه فعال نیست.', 'kb' => [], 'order' => null];
                }
                $order = GatewayOrder::query()->create([
                    'token' => $token,
                    'chat_id' => $chatId,
                    'kind' => $mode,
                    'payment_id' => $payment?->id,
                    'wallet_tx_id' => $walletTransaction?->id,
                    'gateway' => 'nextpay',
                    'amount_toman' => $amountToman,
                    'amount_sent' => $amountSent,
                    'status' => 'WAITING',
                    'authority' => $authority,
                    'pay_url' => $payUrl,
                    'created_at' => Carbon::now('Asia/Tehran'),
                    'updated_at' => Carbon::now('Asia/Tehran'),
                ]);

                return ['ok' => true, 'text' => '', 'kb' => [], 'order' => $order];
            } elseif ($driver === 'nowpayments') {
                $rate = (float) ($config['usd_rate_toman'] ?? 0);
                if ($rate <= 0) {
                    $this->failPendingLedger($payment, $walletTransaction);

                    return ['ok' => false, 'text' => 'این درگاه فعال نیست.', 'kb' => [], 'order' => null];
                }
                $usd = round($amountToman / $rate, 2);
                $res = Http::withHeaders(['x-api-key' => $gateway->api_key])->post('https://api.nowpayments.io/v1/invoice', [
                    'price_amount' => $usd,
                    'price_currency' => 'USD',
                    'order_id' => 'GW'.$token,
                    'callback_url' => $callback,
                    'success_url' => $callback,
                ]);
                $data = $res->json();
                $invoiceUrl = $data['invoice_url'] ?? null;
                if (empty($invoiceUrl)) {
                    $this->failPendingLedger($payment, $walletTransaction);

                    return ['ok' => false, 'text' => 'این درگاه فعال نیست.', 'kb' => [], 'order' => null];
                }
                $order = GatewayOrder::query()->create([
                    'token' => $token,
                    'chat_id' => $chatId,
                    'kind' => $mode,
                    'payment_id' => $payment?->id,
                    'wallet_tx_id' => $walletTransaction?->id,
                    'gateway' => 'nowpayments',
                    'amount_toman' => $amountToman,
                    'amount_sent' => $usd,
                    'usd_amount' => (string) $usd,
                    'status' => 'WAITING',
                    'authority' => $data['id'] ?? null,
                    'pay_url' => $invoiceUrl,
                    'created_at' => Carbon::now('Asia/Tehran'),
                    'updated_at' => Carbon::now('Asia/Tehran'),
                ]);

                return ['ok' => true, 'text' => '', 'kb' => [], 'order' => $order];
            } elseif ($driver === 'tetraminator') {
                if (! str_starts_with($callback, 'https://')) {
                    $this->failPendingLedger($payment, $walletTransaction);

                    return ['ok' => false, 'text' => 'برای استفاده از تترامینیتور، آدرس عمومی سایت باید HTTPS باشد.', 'kb' => [], 'order' => null];
                }

                $response = Http::withHeaders(['X-API-KEY' => (string) $gateway->api_key])
                    ->acceptJson()
                    ->timeout(15)
                    ->post(self::TETRAMINATOR_BASE.'/invoice/create', [
                        'price' => $amountToman,
                        'callback_url' => $callback,
                    ]);
                $data = $response->json() ?? [];
                $authority = (string) ($data['pay_id'] ?? '');
                $payUrl = (string) ($data['payment_link'] ?? '');
                $extraUrl = (string) ($data['mini_app_link'] ?? '');

                if (! $response->successful()
                    || ($data['status'] ?? false) !== true
                    || ! preg_match('/^[A-Za-z0-9_-]{6,64}$/', $authority)
                    || ! str_starts_with($payUrl, 'https://')) {
                    $this->failPendingLedger($payment, $walletTransaction);

                    return ['ok' => false, 'text' => 'ساخت فاکتور تترامینیتور ناموفق بود؛ روش پرداخت دیگری انتخاب کنید.', 'kb' => [], 'order' => null];
                }

                $order = GatewayOrder::query()->create([
                    'token' => $token,
                    'chat_id' => $chatId,
                    'kind' => $mode,
                    'payment_id' => $payment?->id,
                    'wallet_tx_id' => $walletTransaction?->id,
                    'gateway' => 'tetraminator',
                    'amount_toman' => $amountToman,
                    'amount_sent' => $amountToman,
                    'payable_toman' => $amountToman,
                    'status' => 'WAITING',
                    'authority' => $authority,
                    'pay_url' => $payUrl,
                    'extra_url' => str_starts_with($extraUrl, 'https://') ? $extraUrl : null,
                    // gateway_expires_at and created_at are stored as Tehran
                    // wall-clock DATETIME values; keep their timezone basis
                    // identical for openOrdersForChat().
                    'gateway_expires_at' => Carbon::now('Asia/Tehran')->addMinutes(self::expiryMinutes('tetraminator')),
                    'created_at' => Carbon::now('Asia/Tehran'),
                    'updated_at' => Carbon::now('Asia/Tehran'),
                ]);

                return ['ok' => true, 'text' => '', 'kb' => [], 'order' => $order];
            } elseif ($driver === 'tetrapay') {
                if (! str_starts_with($callback, 'https://')) {
                    $this->failPendingLedger($payment, $walletTransaction);

                    return ['ok' => false, 'text' => 'برای استفاده از تتراپی، آدرس عمومی سایت باید HTTPS باشد.', 'kb' => [], 'order' => null];
                }

                $tetraConfig = $config;
                $modeIsBot = ($tetraConfig['mode'] ?? 'site') === 'bot';
                $returnUrl = $callback;

                if ($modeIsBot) {
                    $botUsername = (string) ($this->telegram->getMe()['username'] ?? '');

                    if (! preg_match('/^[A-Za-z0-9_]{3,64}$/', $botUsername)) {
                        $this->failPendingLedger($payment, $walletTransaction);

                        return ['ok' => false, 'text' => 'نام کاربری ربات برای بازگشت از درگاه در دسترس نیست.', 'kb' => [], 'order' => null];
                    }

                    $returnUrl = 'https://t.me/'.$botUsername.'?start=gwpaid-'.$token;
                }

                $amountSent = $amountToman * 10;
                $payload = [
                    'amount' => (string) $amountSent,
                    'order_id' => 'GW'.$token,
                    'callback_url' => $returnUrl,
                    'description' => mb_substr('Connectix order '.$token, 0, 255),
                ];

                if (trim((string) ($tetraConfig['webhook_secret'] ?? '')) !== '') {
                    $payload['webhook_url'] = $callback;
                }

                if (($tetraConfig['send_phone'] ?? '0') === '1') {
                    $phone = (string) (User::query()->where('chat_id', $chatId)->value('phone') ?? '');
                    $phone = $this->normalizeIranianMobile($phone);

                    if ($phone !== '') {
                        $payload['customer_phone'] = $phone;
                    }
                }

                $response = Http::withToken((string) $gateway->api_key)
                    ->acceptJson()
                    ->timeout(15)
                    ->post(self::TETRAPAY_BASE.'/payments', $payload);
                $data = $response->json() ?? [];
                $authority = (string) ($data['token'] ?? '');
                $payUrl = (string) ($data['payment_url'] ?? '');
                $botPayUrl = (string) ($data['bot_payment_url'] ?? '');

                if (! in_array($response->status(), [200, 201], true)
                    || ! preg_match('/^[A-Za-z0-9_-]{6,64}$/', $authority)
                    || ! str_starts_with($payUrl, 'https://')
                    || (isset($data['amount']) && (string) $data['amount'] !== (string) $amountSent)) {
                    $this->failPendingLedger($payment, $walletTransaction);
                    $errorCode = (string) data_get($data, 'error.code', '');
                    $message = match ($errorCode) {
                        'AMOUNT_OUT_OF_RANGE' => 'مبلغ سفارش خارج از محدوده مجاز تتراپی است؛ روش پرداخت دیگری انتخاب کنید.',
                        'DAILY_LIMIT_REACHED' => 'سقف تراکنش روزانه تتراپی پر شده است؛ روش دیگری انتخاب کنید.',
                        'RATE_LIMITED' => 'تعداد درخواست‌های تتراپی زیاد است؛ چند ثانیه بعد دوباره تلاش کنید.',
                        'GATEWAY_SUSPENDED', 'NO_METHOD_AVAILABLE' => 'تتراپی موقتاً در دسترس نیست؛ روش دیگری انتخاب کنید.',
                        default => 'ساخت فاکتور تتراپی ناموفق بود؛ روش پرداخت دیگری انتخاب کنید.',
                    };

                    return ['ok' => false, 'text' => $message, 'kb' => [], 'order' => null];
                }

                // The database column is a timezone-less DATETIME. Normalize
                // provider ISO timestamps before storing so the raw value uses
                // the same Tehran wall-clock basis as created_at.
                $expiresAt = isset($data['expires_at'])
                    ? Carbon::parse($data['expires_at'])->setTimezone('Asia/Tehran')
                    : null;
                $order = GatewayOrder::query()->create([
                    'token' => $token,
                    'chat_id' => $chatId,
                    'kind' => $mode,
                    'payment_id' => $payment?->id,
                    'wallet_tx_id' => $walletTransaction?->id,
                    'gateway' => 'tetrapay',
                    'amount_toman' => $amountToman,
                    'amount_sent' => $amountSent,
                    'payable_toman' => isset($data['payable_amount']) ? (int) ceil(((int) $data['payable_amount']) / 10) : $amountToman,
                    'status' => 'WAITING',
                    'authority' => $authority,
                    'pay_url' => $modeIsBot && str_starts_with($botPayUrl, 'https://') ? $botPayUrl : $payUrl,
                    'extra_url' => ! $modeIsBot && str_starts_with($botPayUrl, 'https://') ? $botPayUrl : null,
                    'gateway_expires_at' => $expiresAt,
                    'created_at' => Carbon::now('Asia/Tehran'),
                    'updated_at' => Carbon::now('Asia/Tehran'),
                ]);

                return ['ok' => true, 'text' => '', 'kb' => [], 'order' => $order];
            }

            $this->failPendingLedger($payment, $walletTransaction);

            return ['ok' => false, 'text' => 'این درگاه فعال نیست.', 'kb' => [], 'order' => null];
        } catch (\Throwable $e) {
            $this->failPendingLedger($payment, $walletTransaction);

            Log::error('Could not create an online gateway order.', [
                'gateway' => $driver,
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'text' => 'این درگاه فعال نیست.', 'kb' => [], 'order' => null];
        }
    }

    private function failPendingLedger(?Payment $payment, ?WalletTransaction $walletTransaction): void
    {
        if ($payment !== null) {
            $this->payments->markRejected((int) $payment->id);
        }

        if ($walletTransaction !== null) {
            $this->wallets->setTransactionStatus((int) $walletTransaction->id, WalletTransactionStatus::Failed);
        }
    }

    public function verifyAndFinalize(int $orderId, bool $latePaymentReview = false): array
    {
        $order = GatewayOrder::query()->find($orderId);
        if (! $order) {
            return ['status' => 'FAILED', 'message' => 'سفارش پیدا نشد'];
        }

        if ($order->status === 'PAID' || $order->status === 'COMPLETED') {
            return ['status' => 'PAID', 'message' => 'پرداخت قبلاً تایید شده است'];
        }

        if ($order->status === 'PROCESSING') {
            return ['status' => 'PENDING', 'message' => 'پرداخت در حال ثبت نهایی است.'];
        }

        $closed = in_array($order->status, ['CANCELED', 'EXPIRED', 'FAILED'], true);

        if (! in_array($order->status, ['WAITING', 'PENDING'], true) && ! $closed) {
            return ['status' => $order->status, 'message' => $this->statusText($order)];
        }

        $gateway = PaymentGateway::query()->where('gateway_name', $order->gateway)->first();
        if (! $gateway) {
            return ['status' => 'FAILED', 'message' => 'درگاه یافت نشد'];
        }

        $config = json_decode((string) ($gateway->config_json ?? ''), true) ?: [];

        try {
            if ($order->gateway === 'zarinpal') {
                $merchantId = $gateway->merchant_id ?: $gateway->api_key;
                $amountSent = $order->amount_toman * 10;
                $res = Http::post('https://id.zarinpal.com/pg/v4/PaymentVerify', [
                    'merchant_id' => $merchantId,
                    'amount' => $amountSent,
                    'authority' => $order->authority,
                ]);
                $data = $res->json();
                $code = $data['data']['code'] ?? null;
                if ($code === 100 || $code === 101) {
                    return $this->settleVerifiedOrder($order, (string) ($data['data']['ref_id'] ?? $order->authority), $latePaymentReview);
                }

                if ($closed) {
                    return ['status' => $order->status, 'message' => $this->statusText($order)];
                }

                return ['status' => 'PENDING', 'message' => 'پرداخت هنوز از طرف زرین‌پال تایید نشده است؛ کمی بعد دوباره بررسی کنید.', 'verification_error' => true];
            } elseif ($order->gateway === 'nextpay') {
                $currency = strtoupper((string) ($gateway->currency ?: 'IRT'));
                $amountSent = (int) $order->amount_sent;
                $res = Http::post('https://api.nextpay.ir/np/gateway/verify', [
                    'api_key' => $gateway->api_key,
                    'amount' => $amountSent,
                    'currency' => $currency,
                    'trans_id' => $order->authority,
                ]);
                $data = $res->json();
                $code = $data['code'] ?? null;
                if ($code === 0) {
                    return $this->settleVerifiedOrder($order, (string) ($data['Shaparak_Ref_Id'] ?? $order->authority), $latePaymentReview);
                }

                if ($closed) {
                    return ['status' => $order->status, 'message' => $this->statusText($order)];
                }

                return ['status' => 'PENDING', 'message' => 'پرداخت هنوز از طرف نکست‌پی تایید نشده است؛ کمی بعد دوباره بررسی کنید.', 'verification_error' => true];
            } elseif ($order->gateway === 'nowpayments') {
                return $this->verifyNowPaymentsOrder($order, $gateway);
            } elseif ($order->gateway === 'tetraminator') {
                $payId = (string) $order->authority;

                if (! preg_match('/^[A-Za-z0-9_-]{6,64}$/', $payId)) {
                    return $this->markGatewayReview($order, 'tetraminator_invalid_pay_id', null, late: false);
                }

                $response = Http::withHeaders(['X-API-KEY' => (string) $gateway->api_key])
                    ->acceptJson()
                    ->timeout(15)
                    ->get(self::TETRAMINATOR_BASE.'/payment/inquiry/'.rawurlencode($payId));
                $data = $response->json() ?? [];

                if (! $response->successful() || ($data['status'] ?? false) !== true) {
                    return ['status' => 'PENDING', 'message' => 'استعلام تترامینیتور موقتاً ناموفق بود؛ دوباره تلاش کنید.', 'verification_error' => true];
                }

                if (strtolower((string) ($data['payment_status'] ?? '')) !== 'paid') {
                    return ['status' => 'PENDING', 'message' => 'پرداخت هنوز در تترامینیتور تایید نشده است.', 'verification_error' => trim((string) ($data['payment_status'] ?? '')) === ''];
                }

                if ((string) ($data['pay_id'] ?? '') !== $payId || (int) ($data['amount'] ?? -1) !== (int) $order->amount_sent) {
                    $result = $this->markGatewayReview($order, 'tetraminator_payment_mismatch', $payId, late: false);
                    $this->notifyGatewayReview($order, 'شناسه یا مبلغ پرداخت تترامینیتور با سفارش مطابقت ندارد.', $payId);

                    return $result;
                }

                return $this->settleVerifiedOrder($order, $payId, $latePaymentReview);
            } elseif ($order->gateway === 'tetrapay') {
                $token = (string) $order->authority;

                if (! preg_match('/^[A-Za-z0-9_-]{6,64}$/', $token)) {
                    return $this->markGatewayReview($order, 'tetrapay_invalid_token', null, late: false);
                }

                $response = Http::withToken((string) $gateway->api_key)
                    ->acceptJson()
                    ->timeout(15)
                    ->send('POST', self::TETRAPAY_BASE.'/payments/'.rawurlencode($token).'/verify', ['body' => '']);
                $data = $response->json() ?? [];

                if ($response->status() !== 200 || ! is_array($data)) {
                    return ['status' => 'PENDING', 'message' => 'استعلام تتراپی موقتاً ناموفق بود؛ دوباره تلاش کنید.', 'verification_error' => true];
                }

                if (strtolower((string) ($data['status'] ?? '')) !== 'paid') {
                    return ['status' => 'PENDING', 'message' => 'پرداخت هنوز در تتراپی تایید نشده است.', 'verification_error' => false];
                }

                if ((string) ($data['token'] ?? '') !== $token
                    || (string) ($data['order_id'] ?? '') !== 'GW'.$order->token
                    || (string) ($data['amount'] ?? '') !== (string) $order->amount_sent) {
                    $result = $this->markGatewayReview($order, 'tetrapay_payment_mismatch', $token, late: false);
                    $this->notifyGatewayReview($order, 'توکن، شناسه سفارش یا مبلغ پرداخت تتراپی با سفارش مطابقت ندارد.', $token);

                    return $result;
                }

                return $this->settleVerifiedOrder($order, $token, $latePaymentReview);
            }

            return ['status' => 'FAILED', 'message' => 'درگاه پشتیبانی نمی‌شود'];
        } catch (\Throwable $e) {
            Log::warning('Online gateway verification failed temporarily.', [
                'order_id' => $orderId,
                'gateway' => $order->gateway,
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'PENDING', 'message' => 'استعلام درگاه موقتاً ناموفق بود؛ چند لحظه دیگر دوباره تلاش کنید.', 'verification_error' => true];
        }
    }

    private function finalizePaidOrder(GatewayOrder $order): array
    {
        $claim = DB::transaction(function () use ($order): string {
            $locked = GatewayOrder::query()->whereKey($order->id)->lockForUpdate()->first();

            if ($locked === null) {
                return 'MISSING';
            }

            if (in_array($locked->status, ['PAID', 'COMPLETED'], true)) {
                return 'COMPLETED';
            }

            if ($locked->status === 'PROCESSING'
                && $locked->updated_at !== null
                && $locked->updated_at->gt(now()->subMinutes(self::PROCESSING_LEASE_MINUTES))) {
                return 'PROCESSING';
            }

            if (! in_array($locked->status, ['WAITING', 'PENDING', 'PROCESSING'], true)) {
                return $locked->status;
            }

            $locked->forceFill([
                'status' => 'PROCESSING',
                'updated_at' => Carbon::now('Asia/Tehran'),
            ])->save();

            return 'CLAIMED';
        });

        if ($claim === 'COMPLETED') {
            $this->publicSales->enqueue((int) $order->id);
            $this->publicSales->dispatch((int) $order->id);

            return ['status' => 'PAID', 'message' => 'پرداخت قبلاً ثبت و تسویه شده است.'];
        }

        if ($claim !== 'CLAIMED') {
            return [
                'status' => $claim === 'PROCESSING' ? 'PENDING' : ($claim === 'MISSING' ? 'FAILED' : $claim),
                'message' => $claim === 'PROCESSING' ? 'پرداخت در حال ثبت نهایی است.' : 'وضعیت سفارش اجازه تسویه مجدد نمی‌دهد.',
            ];
        }

        try {
            if ($order->kind === 'wallet') {
                if (! $order->wallet_tx_id) {
                    return $this->setSettlementStatus($order, 'REVIEW', 'wallet_transaction_missing');
                }

                $transaction = $this->wallets->findTransaction((int) $order->wallet_tx_id);

                if ($transaction === null) {
                    return $this->setSettlementStatus($order, 'REVIEW', 'wallet_transaction_missing');
                }

                if ($transaction->status !== WalletTransactionStatus::Success) {
                    $this->deposits->approve((int) $transaction->id);
                    $transaction = $this->wallets->findTransaction((int) $transaction->id);
                }

                if ($transaction?->status !== WalletTransactionStatus::Success) {
                    return $this->setSettlementStatus($order, 'PENDING', 'wallet_credit_retry');
                }
            } elseif ($order->kind === 'buy') {
                if (! $order->payment_id) {
                    return $this->setSettlementStatus($order, 'REVIEW', 'payment_record_missing');
                }

                $payment = Payment::query()->find((int) $order->payment_id);

                if ($payment === null) {
                    return $this->setSettlementStatus($order, 'REVIEW', 'payment_record_missing');
                }

                $result = $this->provisioner->provision($payment);
                $payment->refresh();

                if ($result->needsManualReview()) {
                    return $this->setSettlementStatus($order, 'REVIEW', 'provisioning_ambiguous');
                }

                if ($result->isInProgress()) {
                    return $this->setSettlementStatus($order, 'PENDING', 'provision_in_progress');
                }

                if ($result->isFailed()) {
                    return $this->setSettlementStatus($order, 'PENDING', 'provision_retry');
                }

                if ($payment->is_paid !== PaymentStatus::Paid) {
                    return $this->setSettlementStatus($order, 'REVIEW', 'payment_not_marked_paid');
                }
            } else {
                return $this->setSettlementStatus($order, 'REVIEW', 'unknown_order_kind');
            }

            return $this->setSettlementStatus($order, 'COMPLETED', null, paid: true);
        } catch (\Throwable $e) {
            Log::error('A verified gateway payment could not be settled.', [
                'order_id' => $order->id,
                'kind' => $order->kind,
                'error' => $e->getMessage(),
            ]);

            return $this->setSettlementStatus($order, 'PENDING', 'settlement_retry');
        }
    }

    private function settleVerifiedOrder(GatewayOrder $order, string $reference, bool $latePaymentReview = false): array
    {
        if ($latePaymentReview || in_array($order->status, ['CANCELED', 'EXPIRED', 'FAILED'], true)) {
            $result = $this->markGatewayReview($order, 'late_payment', $reference, late: true);
            $fresh = GatewayOrder::query()->find($order->id);
            if (in_array($fresh?->status, ['PAID', 'COMPLETED'], true)) {
                return ['status' => 'PAID', 'message' => 'پرداخت قبلاً تایید شده است.'];
            }
            if ($fresh?->status === 'REVIEW' && ($result['transitioned'] ?? false)) {
                $this->notifyLatePayment($fresh, (string) $order->status);
            }

            return $result;
        }

        return $this->finalizePaidOrder($order);
    }

    /** @return array{status: string, message: string} */
    private function setSettlementStatus(GatewayOrder $order, string $status, ?string $note, bool $paid = false): array
    {
        $updated = DB::transaction(function () use ($order, $status, $note, $paid): bool {
            $locked = GatewayOrder::query()->whereKey($order->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== 'PROCESSING') {
                return false;
            }

            $locked->forceFill([
                'status' => $status,
                'note' => $note,
                'paid_at' => $paid ? Carbon::now('Asia/Tehran') : null,
                'updated_at' => Carbon::now('Asia/Tehran'),
            ])->save();

            if ($status === 'COMPLETED' && $paid) {
                try {
                    DB::table('public_sales_announcements')->insertOrIgnore([
                        'gateway_order_id' => (int) $locked->id,
                        'status' => 'pending',
                        'created_at' => Carbon::now('Asia/Tehran'),
                        'updated_at' => Carbon::now('Asia/Tehran'),
                    ]);
                } catch (\Throwable $e) {
                    // The optional outbox must never roll back an otherwise completed payment.
                    Log::warning('Could not persist public sales outbox row.', [
                        'gateway_order_id' => (int) $locked->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return true;
        });

        if ($updated && $status === 'COMPLETED') {
            // Queue/Telegram are best-effort after the paid state has committed.
            $this->publicSales->dispatch((int) $order->id);
        }

        if ($updated && $status === 'REVIEW' && $note !== 'provisioning_ambiguous') {
            $this->notifyGatewayReview(
                $order,
                $note ?? 'settlement_review',
                (string) ($order->payment_id ?? $order->id),
            );
        }

        return match ($status) {
            'COMPLETED' => ['status' => 'PAID', 'message' => 'پرداخت با موفقیت تایید و تسویه شد.'],
            'REVIEW' => ['status' => 'REVIEW', 'message' => 'پرداخت دریافت شد، اما برای تکمیل سفارش نیاز به بررسی پشتیبانی دارد.'],
            default => ['status' => 'PENDING', 'message' => 'پرداخت تایید شد؛ تکمیل سفارش در حال تلاش مجدد است.'],
        };
    }

    public function markFailed(int $orderId, string $status): void
    {
        DB::transaction(function () use ($orderId, $status): void {
            $order = GatewayOrder::query()->whereKey($orderId)->lockForUpdate()->first();

            if ($order === null || ! in_array($order->status, ['WAITING', 'PENDING'], true)) {
                return;
            }

            $canceled = $status === 'CANCELED';
            $expired = $status === 'EXPIRED';
            $order->forceFill([
                'status' => $canceled ? 'CANCELED' : ($expired ? 'EXPIRED' : 'FAILED'),
                'note' => $status,
                'updated_at' => Carbon::now('Asia/Tehran'),
            ])->save();

            if ($order->payment_id) {
                $this->payments->markRejected((int) $order->payment_id);
            }

            if ($order->wallet_tx_id) {
                WalletTransaction::query()
                    ->whereKey((int) $order->wallet_tx_id)
                    ->where('status', WalletTransactionStatus::Pending->value)
                    ->update([
                        'status' => (($canceled || $expired) ? WalletTransactionStatus::CanceledByUser : WalletTransactionStatus::Failed)->value,
                    ]);
            }
        });
    }

    /** v8 AutoTick: verify pending provider invoices before their expiry. */
    public function autoVerifyPending(int $limit = 6): array
    {
        if (! Cache::add('connectix:gateway-auto-verify:cadence', 1, now()->addSeconds(20))) {
            return ['checked' => 0, 'skipped' => true];
        }

        $now = Carbon::now('Asia/Tehran');
        $orders = GatewayOrder::query()->where('status', 'PENDING')->where('gateway', '!=', 'nowpayments')
            ->orderByDesc('id')->limit(100)->get();
        $checked = 0;
        foreach ($orders as $order) {
            $age = $order->created_at?->diffInSeconds($now, false) ?? 0;
            $window = self::expiryMinutes((string) $order->gateway) * 60;
            if ($age < 45 || $age > $window + 120) {
                continue;
            }
            if (! PaymentGateway::query()->where('gateway_name', $order->gateway)->exists()) {
                continue;
            }
            if (! Cache::add('connectix:gateway-auto-verify:order-throttle:'.$order->id, 1, now()->addSeconds(30))) {
                continue;
            }
            $lock = Cache::lock('connectix:gateway-auto-verify:order:'.$order->id, 35);
            if (! $lock->get()) {
                continue;
            }
            try {
                $fresh = GatewayOrder::query()->find($order->id);
                if ($fresh !== null && $fresh->status === 'PENDING') {
                    $this->verifyAndFinalize((int) $fresh->id);
                    $checked++;
                }
            } catch (\Throwable $exception) {
                Log::warning('Gateway AutoTick verification failed.', ['order_id' => $order->id, 'exception' => $exception::class]);
            } finally {
                $lock->release();
            }
            if ($checked >= max(1, min(20, $limit))) {
                break;
            }
        }

        $this->notifyMissedPaid();

        return ['checked' => $checked, 'skipped' => false];
    }

    /** v8 safety net: report completed gateway payments if the completing request was cut short. */
    private function notifyMissedPaid(): void
    {
        $admins = array_values(array_filter(array_map('strval', (array) config('connectix_bot.admin_ids', []))));
        if ($admins === []) {
            return;
        }

        $epochKey = 'connectix:gateway-paid-notify:epoch';
        Cache::add($epochKey, now()->format('Y-m-d H:i:s'), now()->addYears(5));
        $epoch = (string) Cache::get($epochKey);
        $orders = GatewayOrder::query()->whereIn('status', ['PAID', 'COMPLETED'])
            ->whereNotNull('paid_at')->where('paid_at', '>=', $epoch)
            ->where('paid_at', '<=', Carbon::now('Asia/Tehran')->subSeconds(180))
            ->orderBy('id')->limit(10)->get();

        foreach ($orders as $order) {
            $key = 'connectix:gateway-paid-notify:order:'.$order->id;
            if (! Cache::add($key, 1, now()->addDays(7))) {
                continue;
            }

            $gatewayTitle = self::meta()[$order->gateway]['title'] ?? $order->gateway;
            $text = "✅ <b>پرداخت درگاه تکمیل شد</b>\n\n"
                .'سفارش: <code>#'.(int) $order->id."</code>\n"
                .'درگاه: '.htmlspecialchars((string) $gatewayTitle, ENT_QUOTES, 'UTF-8')."\n"
                .'مبلغ: <b>'.number_format((int) $order->amount_toman)." تومان</b>\n"
                .'کاربر: <code>'.htmlspecialchars((string) $order->chat_id, ENT_QUOTES, 'UTF-8')."</code>\n"
                .'شناسه پیگیری: <code>'.htmlspecialchars((string) ($order->ref_id ?? ''), ENT_QUOTES, 'UTF-8').'</code>';
            $sent = false;
            foreach ($admins as $adminId) {
                try {
                    $this->telegram->sendMessage($adminId, $text, ['parse_mode' => 'HTML']);
                    $sent = true;
                } catch (\Throwable $exception) {
                    Log::warning('Missed paid gateway admin notice failed.', ['order_id' => $order->id, 'exception' => $exception::class]);
                }
            }
            if (! $sent) {
                Cache::forget($key);
            }
        }
    }

    /** v8 AutoTick: recheck expired invoices for late payment before closing them. */
    public function sweepExpired(int $limit = 10): array
    {
        if (! Cache::add('connectix:gateway-expiry-sweep:cadence', 1, now()->addSeconds(60))) {
            return ['checked' => 0, 'expired' => 0, 'review' => 0, 'skipped' => true];
        }

        $now = Carbon::now('Asia/Tehran');
        $orders = GatewayOrder::query()->where('status', 'PENDING')->where('gateway', '!=', 'nowpayments')
            ->orderBy('id')->limit(200)->get();
        $checked = 0;
        $expired = 0;
        $review = 0;
        foreach ($orders as $order) {
            $age = $order->created_at?->diffInSeconds($now, false) ?? 0;
            $window = self::expiryMinutes((string) $order->gateway) * 60;
            if ($age <= $window + 120) {
                continue;
            }
            $lock = Cache::lock('connectix:gateway-expiry-sweep:order:'.$order->id, 90);
            if (! $lock->get()) {
                continue;
            }
            try {
                $fresh = GatewayOrder::query()->find($order->id);
                if ($fresh === null || $fresh->status !== 'PENDING') {
                    continue;
                }
                if (! PaymentGateway::query()->where('gateway_name', $fresh->gateway)->exists()) {
                    continue;
                }
                $result = $this->verifyAndFinalize((int) $fresh->id, latePaymentReview: true);
                $checked++;
                if (in_array($result['status'] ?? '', ['REVIEW', 'PAID'], true)) {
                    $review++;

                    continue;
                }
                // Match v8: a definitive unpaid result expires at the first
                // sweep; only a provider/network error is retried for 10 min.
                if (($result['verification_error'] ?? false) && $age < $window + 600) {
                    continue;
                }
                $this->markFailed((int) $fresh->id, 'EXPIRED');
                if (GatewayOrder::query()->whereKey($fresh->id)->where('status', 'EXPIRED')->exists()) {
                    if ($age <= $window + 86400) {
                        $this->tellUserExpired($fresh);
                    }
                    $expired++;
                }
            } catch (\Throwable $exception) {
                Log::warning('Gateway AutoTick expiry sweep failed.', ['order_id' => $order->id, 'exception' => $exception::class]);
            } finally {
                $lock->release();
            }
            if ($checked >= max(1, min(30, $limit))) {
                break;
            }
        }

        return ['checked' => $checked, 'expired' => $expired, 'review' => $review, 'skipped' => false];
    }

    /** Resolve a late payment once; only bot administrators can reach this action. */
    public function resolveLatePayment(int $orderId, string $action): array
    {
        if (! in_array($action, ['add', 'skip'], true)) {
            return ['status' => 'error', 'message' => 'دستور نامعتبر است.', 'keyboard' => []];
        }

        $lock = Cache::lock('connectix:gateway-late-resolution:'.$orderId, 120);
        if (! $lock->get()) {
            return ['status' => 'busy', 'message' => 'این پرداخت در حال بررسی است؛ دوباره تلاش کنید.', 'keyboard' => $this->lateKeyboard($orderId)];
        }

        try {
            $result = DB::transaction(function () use ($orderId, $action): array {
                $order = GatewayOrder::query()->whereKey($orderId)->lockForUpdate()->first();
                if ($order === null) {
                    return ['status' => 'missing', 'message' => 'سفارش پیدا نشد.', 'balance' => 0];
                }
                if (in_array($order->status, ['CREDITED', 'PAID'], true)) {
                    return ['status' => 'already', 'message' => 'این پرداخت قبلاً به کیف پول اضافه شده است.', 'balance' => $this->wallets->balance((string) $order->chat_id)];
                }
                if ($order->status === 'DISMISSED') {
                    return ['status' => 'already', 'message' => 'این پرداخت قبلاً بدون افزایش موجودی بسته شده است.', 'balance' => 0];
                }
                if ($order->status !== 'REVIEW' || (string) $order->note !== 'late_payment') {
                    return ['status' => 'invalid', 'message' => 'این سفارش در صف تصمیم پرداخت دیرهنگام نیست.', 'balance' => 0];
                }

                if ($action === 'skip') {
                    if ($order->wallet_tx_id !== null) {
                        $existing = WalletTransaction::query()->whereKey($order->wallet_tx_id)->lockForUpdate()->first();
                        if ($existing?->status === WalletTransactionStatus::Success) {
                            $order->forceFill(['status' => 'PAID', 'note' => 'late_payment_already_credited', 'updated_at' => Carbon::now('Asia/Tehran')])->save();

                            return ['status' => 'already', 'message' => 'این پرداخت قبلاً به کیف پول اضافه شده است؛ موجودی تغییر نکرد.', 'balance' => $this->wallets->balance((string) $order->chat_id)];
                        }
                        WalletTransaction::query()->whereKey($order->wallet_tx_id)
                            ->where('status', WalletTransactionStatus::Pending->value)
                            ->update(['status' => WalletTransactionStatus::CanceledByUser->value]);
                    } elseif ($order->payment_id !== null) {
                        $existingStatus = DB::table('payments')->where('id', $order->payment_id)->lockForUpdate()->value('is_paid');
                        if ((string) $existingStatus === PaymentStatus::Paid->value) {
                            $order->forceFill(['status' => 'PAID', 'note' => 'late_payment_already_credited', 'updated_at' => Carbon::now('Asia/Tehran')])->save();

                            return ['status' => 'already', 'message' => 'این پرداخت قبلاً تایید شده است؛ موجودی دوباره افزایش نیافت.', 'balance' => $this->wallets->balance((string) $order->chat_id)];
                        }
                        DB::table('payments')->where('id', $order->payment_id)->whereNull('is_paid')->update(['is_paid' => '0']);
                    }
                    $order->forceFill(['status' => 'DISMISSED', 'note' => 'late_payment_skipped', 'updated_at' => Carbon::now('Asia/Tehran')])->save();

                    return ['status' => 'skipped', 'message' => 'پرداخت بدون افزایش موجودی بسته شد. پیامی برای مشتری ارسال نشد.', 'balance' => 0];
                }

                $alreadyCredited = false;
                if ($order->wallet_tx_id !== null) {
                    $transaction = WalletTransaction::query()->whereKey($order->wallet_tx_id)->lockForUpdate()->first();
                    if ($transaction === null) {
                        throw new \RuntimeException('تراکنش کیف پول سفارش پیدا نشد.');
                    }
                    if ($transaction->status === WalletTransactionStatus::Success) {
                        $alreadyCredited = true;
                    } elseif ($transaction->status === WalletTransactionStatus::Pending) {
                        $wallet = $this->wallets->approveDeposit((int) $transaction->id);
                        if ($wallet === null) {
                            throw new \RuntimeException('افزایش موجودی کیف پول انجام نشد.');
                        }
                    } else {
                        throw new \RuntimeException('وضعیت تراکنش کیف پول اجازه افزایش موجودی نمی‌دهد.');
                    }
                } elseif ($order->payment_id !== null) {
                    $paymentStatus = DB::table('payments')->where('id', $order->payment_id)->lockForUpdate()->value('is_paid');
                    if ((string) $paymentStatus === PaymentStatus::Paid->value) {
                        $alreadyCredited = true;
                    } else {
                        if ($paymentStatus !== null) {
                            throw new \RuntimeException('وضعیت پرداخت اجازه ثبت اعتبار کیف پول را نمی‌دهد.');
                        }
                        DB::table('payments')->where('id', $order->payment_id)->whereNull('is_paid')->update(['is_paid' => '0']);
                        if ($this->wallets->find((string) $order->chat_id) === null && $this->wallets->create((string) $order->chat_id, 0) === null) {
                            throw new \RuntimeException('ساخت کیف پول کاربر ناموفق بود.');
                        }
                        if ($this->wallets->increase((string) $order->chat_id, (int) $order->amount_toman, WalletTransactionType::Gateway, WalletTransactionStatus::Success) === null) {
                            throw new \RuntimeException('افزایش موجودی کیف پول انجام نشد.');
                        }
                    }
                } else {
                    throw new \RuntimeException('رکورد مالی سفارش موجود نیست.');
                }

                $balance = $this->wallets->balance((string) $order->chat_id);
                $order->forceFill([
                    'status' => $alreadyCredited ? 'PAID' : 'CREDITED',
                    'note' => $alreadyCredited ? 'late_payment_already_credited' : 'late_payment_credited',
                    'updated_at' => Carbon::now('Asia/Tehran'),
                ])->save();

                return ['status' => $alreadyCredited ? 'already' : 'credited', 'message' => $alreadyCredited ? 'این پرداخت قبلاً تایید شده بود؛ موجودی دوباره افزایش نیافت.' : 'مبلغ پرداخت دیرهنگام به کیف پول مشتری اضافه شد.', 'balance' => $balance];
            });

            if ($result['status'] === 'credited') {
                $order = GatewayOrder::query()->find($orderId);
                if ($order !== null) {
                    try {
                        $this->telegram->sendMessage((string) $order->chat_id,
                            "✅ <b>پرداخت شما دریافت شد</b>\n\nمبلغ <b>".number_format((int) $order->amount_toman)." تومان</b> بابت سفارش <code>#{$order->id}</code> به کیف پول شما اضافه شد.\n\nموجودی فعلی: <b>".number_format((int) $result['balance']).' تومان</b>',
                            ['parse_mode' => 'HTML']);
                    } catch (\Throwable $exception) {
                        Log::warning('Late gateway payment customer notice failed.', ['order_id' => $orderId, 'exception' => $exception::class]);
                    }
                }
            }

            return $result + ['keyboard' => $result['status'] === 'error' ? $this->lateKeyboard($orderId) : []];
        } catch (\Throwable $exception) {
            Log::warning('Late gateway payment resolution failed.', ['order_id' => $orderId, 'exception' => $exception::class]);

            return ['status' => 'error', 'message' => 'افزایش موجودی انجام نشد؛ دوباره تلاش کنید.', 'keyboard' => $this->lateKeyboard($orderId)];
        } finally {
            $lock->release();
        }
    }

    public function handleNowPaymentsIpn(int $orderId, string $token, array $body): array
    {
        $order = GatewayOrder::query()->whereKey($orderId)->where('gateway', 'nowpayments')->first();
        if (! $order || ! hash_equals((string) $order->token, $token)) {
            return ['http' => 404, 'text' => 'not found'];
        }

        if (in_array($order->status, ['COMPLETED', 'PAID'], true)) {
            return ['http' => 200, 'text' => 'ok'];
        }

        $paymentId = trim((string) ($body['payment_id'] ?? ''));

        if (! preg_match('/^[0-9]{1,24}$/', $paymentId)) {
            return ['http' => 400, 'text' => 'bad payment id'];
        }

        $gateway = PaymentGateway::query()->where('gateway_name', 'nowpayments')->first();

        if (! $gateway) {
            return ['http' => 503, 'text' => 'gateway not configured'];
        }

        try {
            $payment = $this->fetchNowPaymentsPayment($gateway, $paymentId);
        } catch (\Throwable $e) {
            Log::warning('NOWPayments IPN verification is temporarily unavailable.', [
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);

            return ['http' => 502, 'text' => 'gateway unreachable'];
        }

        if ($payment === null) {
            return ['http' => 502, 'text' => 'gateway unreachable'];
        }

        $expectedOrderId = 'GW'.$order->token;

        if (! hash_equals($expectedOrderId, (string) ($payment['order_id'] ?? ''))) {
            Log::warning('NOWPayments payment order id did not match the local order.', [
                'order_id' => $orderId,
                'payment_id' => $paymentId,
            ]);

            return ['http' => 400, 'text' => 'order mismatch'];
        }

        $paymentStatus = strtolower((string) ($payment['payment_status'] ?? ''));
        $amountMatches = strtolower((string) ($payment['price_currency'] ?? '')) === 'usd'
            && abs((float) ($payment['price_amount'] ?? 0) - (float) $order->usd_amount) < 0.01;

        if ($paymentStatus === 'finished' && ! $amountMatches) {
            $this->markGatewayReview($order, 'nowpayments_amount_mismatch', 'NP'.$paymentId, late: false);
            $this->notifyGatewayReview($order, 'مبلغ یا واحد پول پرداخت با فاکتور مطابقت ندارد.', $paymentId);

            return ['http' => 200, 'text' => 'review'];
        }

        if ($paymentStatus === 'partially_paid') {
            $this->markGatewayReview($order, 'nowpayments_partial_payment', 'NP'.$paymentId, late: false);
            $this->notifyGatewayReview($order, 'پرداخت NOWPayments ناقص است و نیاز به بررسی دارد.', $paymentId);

            return ['http' => 200, 'text' => 'review'];
        }

        if ($paymentStatus === 'finished' && $amountMatches) {
            if (in_array($order->status, ['CANCELED', 'EXPIRED', 'FAILED'], true)) {
                $this->markGatewayReview($order, 'nowpayments_late_payment', 'NP'.$paymentId, late: true);
                $this->notifyGatewayReview($order, 'پرداخت پس از بسته‌شدن سفارش دریافت شده است؛ تسویه خودکار انجام نشد.', $paymentId);

                return ['http' => 200, 'text' => 'late payment review'];
            }

            $this->storeGatewayReference($order, 'NP'.$paymentId);
            $this->finalizePaidOrder($order->fresh() ?? $order);

            return ['http' => 200, 'text' => 'ok'];
        }

        if (in_array($paymentStatus, ['failed', 'refunded', 'expired'], true)) {
            $this->markFailed($orderId, 'FAILED');

            return ['http' => 200, 'text' => 'ok'];
        }

        return ['http' => 200, 'text' => 'ok'];
    }

    /** Verify the optional signed TetraPay webhook, then re-query TetraPay before settlement. */
    public function handleTetraPayWebhook(int $orderId, string $token, string $rawBody, string $signatureHeader): array
    {
        $order = GatewayOrder::query()->whereKey($orderId)->where('gateway', 'tetrapay')->first();

        if ($order === null || ! hash_equals((string) $order->token, $token)) {
            return ['http' => 404, 'text' => 'not found'];
        }

        $gateway = PaymentGateway::query()->where('gateway_name', 'tetrapay')->first();
        $config = json_decode((string) ($gateway?->config_json ?? ''), true) ?: [];
        $secret = trim((string) ($config['webhook_secret'] ?? ''));

        if ($secret === '') {
            return ['http' => 400, 'text' => 'webhook not configured'];
        }

        $timestamp = '';
        $signature = '';

        foreach (explode(',', $signatureHeader) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            if ($pair[0] === 't') {
                $timestamp = $pair[1];
            } elseif ($pair[0] === 'v1') {
                $signature = $pair[1];
            }
        }

        if (! ctype_digit($timestamp) || ! preg_match('/^[a-f0-9]{64}$/i', $signature)) {
            return ['http' => 400, 'text' => 'bad signature header'];
        }

        if (abs(time() - (int) $timestamp) > 300) {
            return ['http' => 400, 'text' => 'stale signature'];
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

        if (! hash_equals($expected, strtolower($signature))) {
            return ['http' => 401, 'text' => 'bad signature'];
        }

        $body = json_decode($rawBody, true);

        if (! is_array($body)) {
            return ['http' => 400, 'text' => 'bad body'];
        }

        if ((string) ($body['event'] ?? '') !== 'payment.paid') {
            return ['http' => 200, 'text' => 'ignored'];
        }

        if ((string) ($body['order_id'] ?? '') !== 'GW'.$order->token) {
            return ['http' => 400, 'text' => 'order mismatch'];
        }

        $result = $this->verifyAndFinalize((int) $order->id);

        // A signed event only wakes the server-side verify. Ask TetraPay to retry
        // if its own verify endpoint still reports a pending payment.
        return $result['status'] === 'PENDING'
            ? ['http' => 503, 'text' => 'pending']
            : ['http' => 200, 'text' => 'ok'];
    }

    private function verifyNowPaymentsOrder(GatewayOrder $order, PaymentGateway $gateway): array
    {
        if ($order->ref_id !== null && $order->ref_id !== '') {
            $paymentId = preg_replace('/^NP/', '', (string) $order->ref_id);

            if (! preg_match('/^[0-9]{1,24}$/', $paymentId)) {
                return ['status' => 'REVIEW', 'message' => 'شناسه پرداخت درگاه معتبر نیست و نیاز به بررسی دارد.'];
            }

            $payment = $this->fetchNowPaymentsPayment($gateway, $paymentId);

            if ($payment === null) {
                return ['status' => 'PENDING', 'message' => 'استعلام پرداخت کریپتو موقتاً در دسترس نیست.'];
            }

            if (! hash_equals('GW'.$order->token, (string) ($payment['order_id'] ?? ''))) {
                return $this->markGatewayReview($order, 'nowpayments_order_mismatch', (string) $order->ref_id, late: false);
            }

            $status = strtolower((string) ($payment['payment_status'] ?? ''));
            $amountMatches = strtolower((string) ($payment['price_currency'] ?? '')) === 'usd'
                && abs((float) ($payment['price_amount'] ?? 0) - (float) $order->usd_amount) < 0.01;

            if ($status === 'finished' && $amountMatches) {
                return $this->settleVerifiedOrder($order, (string) $order->ref_id);
            }

            if ($status === 'finished' || $status === 'partially_paid') {
                return $this->markGatewayReview($order, 'nowpayments_amount_mismatch', (string) $order->ref_id, late: false);
            }

            if (in_array($status, ['failed', 'refunded', 'expired'], true)) {
                $this->markFailed((int) $order->id, 'FAILED');

                return ['status' => 'FAILED', 'message' => 'پرداخت کریپتو ناموفق یا منقضی شده است.'];
            }

            return ['status' => 'PENDING', 'message' => 'پرداخت کریپتو پس از تایید شبکه ثبت می‌شود.'];
        }

        if (blank($order->authority)) {
            return ['status' => 'PENDING', 'message' => 'در انتظار ایجاد فاکتور پرداخت کریپتو.'];
        }

        $response = Http::withHeaders(['x-api-key' => $gateway->api_key])
            ->acceptJson()
            ->timeout(15)
            ->get('https://api.nowpayments.io/v1/invoice/'.rawurlencode((string) $order->authority));

        if (! $response->successful() || ! is_array($response->json())) {
            return ['status' => 'PENDING', 'message' => 'استعلام فاکتور کریپتو موقتاً در دسترس نیست.'];
        }

        $invoice = $response->json();

        if (! hash_equals('GW'.$order->token, (string) ($invoice['order_id'] ?? ''))
            || strtolower((string) ($invoice['price_currency'] ?? '')) !== 'usd'
            || abs((float) ($invoice['price_amount'] ?? 0) - (float) $order->usd_amount) >= 0.01) {
            return $this->markGatewayReview($order, 'nowpayments_invoice_mismatch', null, late: false);
        }

        $status = strtolower((string) ($invoice['invoice_status'] ?? $invoice['status'] ?? ''));

        if (in_array($status, ['expired', 'failed', 'refunded'], true)) {
            $this->markFailed((int) $order->id, 'FAILED');

            return ['status' => 'FAILED', 'message' => 'فاکتور پرداخت کریپتو منقضی یا ناموفق شده است.'];
        }

        // An invoice being paid is not enough: settlement requires a payment_id
        // and a fresh /v1/payment/{id} lookup that verifies order and amount.
        return ['status' => 'PENDING', 'message' => 'پرداخت در انتظار تایید نهایی شبکه و دریافت شناسه تراکنش است.'];
    }

    /** @return array<string, mixed>|null */
    private function fetchNowPaymentsPayment(PaymentGateway $gateway, string $paymentId): ?array
    {
        $response = Http::withHeaders(['x-api-key' => $gateway->api_key])
            ->acceptJson()
            ->timeout(15)
            ->get('https://api.nowpayments.io/v1/payment/'.rawurlencode($paymentId));

        $data = $response->json();

        return $response->successful() && is_array($data) ? $data : null;
    }

    private function storeGatewayReference(GatewayOrder $order, string $reference): void
    {
        GatewayOrder::query()
            ->whereKey($order->id)
            ->whereIn('status', ['WAITING', 'PENDING', 'PROCESSING'])
            // Persisting the provider reference must not renew a PROCESSING
            // settlement lease; otherwise a retry could keep a crashed claim
            // alive forever before finalizePaidOrder gets a chance to reclaim it.
            ->update(['ref_id' => $reference]);
    }

    private function markGatewayReview(GatewayOrder $order, string $note, ?string $reference, bool $late): array
    {
        $transitioned = DB::transaction(function () use ($order, $note, $reference, $late): bool {
            $locked = GatewayOrder::query()->whereKey($order->id)->lockForUpdate()->first();

            if ($locked === null || in_array($locked->status, ['COMPLETED', 'PAID', 'REVIEW'], true)) {
                return false;
            }

            if ($late) {
                if ($locked->payment_id) {
                    Payment::query()
                        ->whereKey($locked->payment_id)
                        ->where('is_paid', PaymentStatus::Rejected->value)
                        ->update(['is_paid' => null]);
                }

                if ($locked->wallet_tx_id) {
                    WalletTransaction::query()
                        ->whereKey($locked->wallet_tx_id)
                        ->whereIn('status', [WalletTransactionStatus::Failed->value, WalletTransactionStatus::CanceledByUser->value])
                        ->update(['status' => WalletTransactionStatus::Pending->value]);
                }
            }

            $locked->forceFill([
                'status' => 'REVIEW',
                'ref_id' => $reference ?? $locked->ref_id,
                'note' => $note,
                'paid_at' => $late ? Carbon::now('Asia/Tehran') : $locked->paid_at,
                'updated_at' => Carbon::now('Asia/Tehran'),
            ])->save();

            return true;
        });

        return ['status' => 'REVIEW', 'message' => 'پرداخت برای بررسی دستی ثبت شد؛ تسویه خودکار انجام نشده است.', 'transitioned' => $transitioned];
    }

    /** Send the v8 add/skip decision card once, and suppress stale customer notices. */
    private function notifyLatePayment(GatewayOrder $order, string $previousStatus): void
    {
        $text = "⚠️ <b>پرداخت دیرهنگام — نیاز به تصمیم ادمین</b>\n\n"
            .'سفارش: <code>#'.(int) $order->id."</code>\n"
            .'درگاه: '.htmlspecialchars(self::meta()[$order->gateway]['title'] ?? $order->gateway, ENT_QUOTES, 'UTF-8')."\n"
            .'مبلغ: <b>'.number_format((int) $order->amount_toman)." تومان</b>\n"
            .'کاربر: <code>'.htmlspecialchars((string) $order->chat_id, ENT_QUOTES, 'UTF-8')."</code>\n"
            .'وضعیت پیش از بررسی: '.htmlspecialchars($previousStatus, ENT_QUOTES, 'UTF-8')."\n"
            .'شناسه پیگیری: <code>'.htmlspecialchars((string) ($order->ref_id ?? ''), ENT_QUOTES, 'UTF-8')."</code>\n\n"
            ."💰 افزایش موجودی: مبلغ به کیف پول اضافه و پیام تایید برای مشتری ارسال می‌شود.\n"
            .'🙈 بیخیال: هیچ مبلغی اضافه نمی‌شود و پیامی برای مشتری ارسال نمی‌شود.';

        foreach ((array) config('connectix_bot.admin_ids', []) as $adminId) {
            try {
                $this->telegram->sendMessage((string) $adminId, $text, [
                    'parse_mode' => 'HTML',
                    'reply_markup' => ['inline_keyboard' => $this->lateKeyboard((int) $order->id)],
                ]);
            } catch (\Throwable $exception) {
                Log::warning('Late gateway payment admin notice failed.', ['order_id' => $order->id, 'exception' => $exception::class]);
            }
        }

        $age = $order->created_at?->diffInSeconds(Carbon::now('Asia/Tehran'), false) ?? 0;
        $customerWindow = self::expiryMinutes((string) $order->gateway) * 60 + 86400;
        if ($age <= $customerWindow) {
            try {
                $this->telegram->sendMessage((string) $order->chat_id,
                    '💰 <b>پرداخت شما دریافت شد</b>'."\n\nپرداخت سفارش <code>#".(int) $order->id.'</code> پس از پایان مهلت سفارش دریافت شده است. پشتیبانی آن را بررسی می‌کند؛ اگر نتیجه اعلام نشد، با ذکر کد سفارش به ادمین پیام بدهید.',
                    ['parse_mode' => 'HTML']);
            } catch (\Throwable $exception) {
                Log::warning('Late gateway payment customer notice failed.', ['order_id' => $order->id, 'exception' => $exception::class]);
            }
        }
    }

    /** @return array<int, array<int, array<string, string>>> */
    private function lateKeyboard(int $orderId): array
    {
        return [
            [['text' => '💰 افزایش موجودی', 'callback_data' => 'gw_late:'.$orderId.':add']],
            [['text' => '🙈 بیخیال', 'callback_data' => 'gw_late:'.$orderId.':skip']],
        ];
    }

    private function tellUserExpired(GatewayOrder $order): void
    {
        try {
            $this->telegram->sendMessage((string) $order->chat_id,
                "⏰ <b>مهلت پرداخت تمام شد</b>\n\nسفارش <code>#".(int) $order->id.'</code> به مبلغ <b>'.number_format((int) $order->amount_toman).' تومان</b> پس از '.self::expiryMinutes((string) $order->gateway)." دقیقه بسته شد.\n\nاگر پرداخت نکرده‌اید، نیازی به اقدام نیست. اگر مبلغ را پرداخت کرده‌اید و به کیف پول یا اشتراک شما اضافه نشده، با ذکر کد سفارش به ادمین پیام بدهید.",
                ['parse_mode' => 'HTML']);
        } catch (\Throwable $exception) {
            Log::warning('Expired gateway customer notice failed.', ['order_id' => $order->id, 'exception' => $exception::class]);
        }
    }

    private function notifyGatewayReview(GatewayOrder $order, string $reason, string $paymentId): void
    {
        $gatewayTitle = self::meta()[$order->gateway]['title'] ?? $order->gateway;
        $text = "⚠️ <b>پرداخت {$gatewayTitle} نیاز به بررسی دارد</b>\n"
            .'سفارش: <code>'.(int) $order->id."</code>\n"
            .'کاربر: <code>'.htmlspecialchars((string) $order->chat_id, ENT_QUOTES, 'UTF-8')."</code>\n"
            .'شناسه پرداخت: <code>'.htmlspecialchars($paymentId, ENT_QUOTES, 'UTF-8')."</code>\n"
            .htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');

        foreach ((array) config('connectix_bot.admin_ids', []) as $adminId) {
            try {
                $this->telegram->sendMessage((string) $adminId, $text, ['parse_mode' => 'HTML']);
            } catch (\Throwable $e) {
                Log::warning('Could not notify an administrator about a gateway review.', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function normalizeIranianMobile(string $phone): string
    {
        $phone = preg_replace('/\D/', '', $phone) ?? '';

        if (str_starts_with($phone, '0098')) {
            $phone = '0'.substr($phone, 4);
        } elseif (str_starts_with($phone, '98') && strlen($phone) === 12) {
            $phone = '0'.substr($phone, 2);
        } elseif (strlen($phone) === 10 && str_starts_with($phone, '9')) {
            $phone = '0'.$phone;
        }

        return preg_match('/^09\d{9}$/', $phone) ? $phone : '';
    }

    /** @return Collection<int, GatewayOrder> */
    private function openOrdersForChat(string $chatId): Collection
    {
        $now = Carbon::now('Asia/Tehran');

        return GatewayOrder::query()
            ->where('chat_id', $chatId)
            ->whereIn('status', ['WAITING', 'PENDING'])
            ->orderBy('created_at')
            ->get()
            ->filter(function (GatewayOrder $order) use ($now): bool {
                $expiresRaw = $order->getRawOriginal('gateway_expires_at');
                $createdRaw = $order->getRawOriginal('created_at');
                $expiresAt = is_string($expiresRaw) && $expiresRaw !== ''
                    ? Carbon::parse($expiresRaw, 'Asia/Tehran')
                    : (is_string($createdRaw) && $createdRaw !== ''
                        ? Carbon::parse($createdRaw, 'Asia/Tehran')->addMinutes(self::expiryMinutes((string) $order->gateway) + 2)
                        : null);

                return $expiresAt === null || $expiresAt->greaterThan($now);
            })
            ->values();
    }

    /** @param  Collection<int, GatewayOrder>  $orders */
    private function openLimitResponse($orders, int $limit, string $template): array
    {
        $lines = [];
        $keyboard = [];

        foreach ($orders as $order) {
            $gatewayTitle = self::meta()[$order->gateway]['title'] ?? $order->gateway;
            $lines[] = '• <code>#'.(int) $order->id.'</code> — '.htmlspecialchars((string) $gatewayTitle, ENT_QUOTES, 'UTF-8')
                .' — <b>'.number_format((int) $order->amount_toman).' تومان</b>';

            if (is_string($order->pay_url) && str_starts_with($order->pay_url, 'https://')) {
                $keyboard[] = [[
                    'text' => '💳 پرداخت فاکتور #'.(int) $order->id,
                    'url' => $order->pay_url,
                ]];
            }

            $keyboard[] = [[
                'text' => '❌ لغو فاکتور #'.(int) $order->id,
                'callback_data' => 'gw_cancel:'.(int) $order->id,
            ]];
        }

        $text = str_replace(
            ['{limit}', '{list}'],
            [(string) $limit, implode("\n", $lines)],
            $template,
        );

        return ['ok' => false, 'text' => $text, 'kb' => $keyboard, 'order' => null];
    }

    public function orderScreen(GatewayOrder $order): array
    {
        $payable = (int) ($order->payable_toman ?? $order->amount_toman);
        $text = $this->statusText($order)
            ."\nمبلغ سفارش: <b>".number_format((int) $order->amount_toman).' تومان</b>';

        if ($payable !== (int) $order->amount_toman) {
            $text .= "\nمبلغ قابل پرداخت با کارمزد: <b>".number_format($payable).' تومان</b>';
        }

        $keyboard = [[['text' => '💳 رفتن به پرداخت', 'url' => $order->pay_url]]];

        if (is_string($order->extra_url) && str_starts_with($order->extra_url, 'https://')) {
            $keyboard[] = [['text' => '📱 پرداخت در مینی‌اپ', 'url' => $order->extra_url]];
        }

        $keyboard[] = [['text' => '🔄 بررسی پرداخت', 'callback_data' => 'gw_chk:'.$order->id]];
        $keyboard[] = [['text' => '❌ انصراف', 'callback_data' => 'gw_cancel:'.$order->id]];

        return [
            'text' => $text,
            'kb' => $keyboard,
        ];
    }

    public function statusText(GatewayOrder $order): string
    {
        return match ($order->status) {
            'PAID', 'COMPLETED' => 'پرداخت موفقیت‌آمیز بود و تکمیل شد',
            'CREDITED' => 'پرداخت دیرهنگام به کیف پول اضافه شد',
            'DISMISSED' => 'پرداخت دیرهنگام بدون افزایش موجودی بسته شد',
            'REVIEW' => 'پرداخت ثبت شد و در حال بررسی است',
            'PENDING', 'WAITING' => 'در انتظار پرداخت',
            'PROCESSING' => 'در حال ثبت نهایی پرداخت',
            'CANCELED' => 'پرداخت لغو شد',
            'FAILED', 'EXPIRED' => 'پرداخت ناموفق بود',
            default => 'وضعیت نامشخص',
        };
    }
}
