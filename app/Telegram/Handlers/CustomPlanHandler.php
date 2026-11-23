<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use App\Services\Crypto\CryptoPayService;
use App\Services\Gateways\OnlineGatewayService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Payment\PaymentService;
use App\Services\Purchase\ClientProvisioner;
use App\Services\Shop\CustomPlanBotService;
use App\Services\Shop\CustomPlanConfigService;
use App\Services\Telegram\AdminGuard;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Services\Wallet\WalletService;
use App\Telegram\Contracts\UpdateHandler;
use App\Telegram\TelegramUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Customer and administrator flow for custom GB/day orders. */
class CustomPlanHandler implements UpdateHandler
{
    public function __construct(
        private readonly TelegramService $telegram,
        private readonly UserStateService $state,
        private readonly CustomPlanConfigService $config,
        private readonly PaymentService $payments,
        private readonly WalletService $wallets,
        private readonly ClientProvisioner $provisioner,
        private readonly PanelSettingsService $settings,
    ) {}

    public function supports(TelegramUpdate $update, User $user): bool
    {
        $data = $update->callbackData();
        if ($data !== null && str_starts_with($data, 'customplan_')) {
            return true;
        }

        $action = ($this->state->get($user) ?? [])['action'] ?? null;

        return $update->text() !== null
            && in_array($action, ['custom_plan_gb', 'send_custom_account'], true);
    }

    public function handle(TelegramUpdate $update, User $user): void
    {
        $data = $update->callbackData();
        if ($data === null) {
            $this->handleText($update, $user);

            return;
        }

        $query = substr($data, strlen('customplan_'));
        [$action, $argument] = array_pad(explode(':', $query, 2), 2, '');

        match ($action) {
            'start', 'buy' => $this->showTiers($update, $user),
            'tier' => $this->selectTier($update, $user, $argument),
            'days' => $this->selectDays($update, $user, $argument),
            'confirm' => $this->showPaymentMethods($update, $user),
            'card' => $this->beginCardPayment($update, $user),
            'wallet' => $this->payWithWallet($update, $user),
            'take' => $this->takeManualOrder($update, $user, (int) $argument),
            'cancel' => $this->cancel($update, $user),
            default => null,
        };
    }

    private function showTiers(TelegramUpdate $update, User $user): void
    {
        $settings = CustomPlanBotService::settings();
        if (empty($settings['is_enabled'])) {
            $this->render($update, $user, 'این قابلیت در حال حاضر غیرفعال است.', []);

            return;
        }

        $rows = [];
        if (! empty($settings['special_active'])) {
            $rows[] = [['text' => '⭐ سرویس ویژه', 'callback_data' => 'customplan_tier:default']];
        }
        if (! empty($settings['eco_active'])) {
            $rows[] = [['text' => '🌱 سرویس اقتصادی', 'callback_data' => 'customplan_tier:Economic']];
        }
        $rows[] = [['text' => '❌ | انصراف', 'callback_data' => 'customplan_cancel']];

        $this->state->set($user, ['action' => 'custom_plan_tier']);
        $this->render($update, $user, 'لطفاً نوع سرویس را انتخاب کنید 👇🏻', $rows);
    }

    private function selectTier(TelegramUpdate $update, User $user, string $tier): void
    {
        $settings = CustomPlanBotService::settings();
        $tier = $tier === 'Economic' ? 'Economic' : 'default';
        if (($tier === 'Economic' && empty($settings['eco_active']))
            || ($tier === 'default' && empty($settings['special_active']))) {
            $this->render($update, $user, 'این نوع سرویس دیگر در دسترس نیست، لطفاً از ابتدا شروع کنید.', []);

            return;
        }

        $this->state->set($user, ['action' => 'custom_plan_gb', 'tier' => $tier]);
        $text = $this->config->all()['text_ask_gb'] ?: '📐 لطفاً حجم دلخواه خود را به گیگابایت وارد کنید.';
        $text .= "\n\nنوع سرویس: ".($tier === 'Economic' ? 'اقتصادی' : 'ویژه');
        $text .= "\nمحدوده مجاز: {$settings['min_gb']} تا {$settings['max_gb']} گیگابایت\nمثال: 20 یا 2.5";
        $this->render($update, $user, $text, [[['text' => '❌ | انصراف', 'callback_data' => 'customplan_cancel']]]);
    }

    private function handleText(TelegramUpdate $update, User $user): void
    {
        $state = $this->state->get($user) ?? [];
        $text = trim((string) $update->text());

        if (($state['action'] ?? null) === 'custom_plan_gb') {
            $normalized = strtr($text, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', ',' => '.']);
            if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $normalized)) {
                $this->telegram->sendMessage($user->chat_id, '❌ لطفاً حجم را به‌صورت عدد معتبر (مثلاً 20 یا 2.5) وارد کنید.');

                return;
            }

            $gb = (float) $normalized;
            $settings = CustomPlanBotService::settings();
            if ($gb < (float) $settings['min_gb'] || $gb > (float) $settings['max_gb']) {
                $this->telegram->sendMessage($user->chat_id, 'حجم باید بین '.(string) $settings['min_gb'].' و '.(string) $settings['max_gb'].' گیگابایت باشد.');

                return;
            }

            $this->state->set($user, ['action' => 'custom_plan_days_pick', 'tier' => $state['tier'] ?? 'default', 'gb' => $gb]);
            $rows = [];
            foreach ($settings['days_options'] as $days) {
                $label = $days % 30 === 0 ? (int) ($days / 30).' ماه ('.$days.' روز)' : ($days % 7 === 0 ? (int) ($days / 7).' هفته ('.$days.' روز)' : $days.' روز');
                $rows[] = [['text' => $label, 'callback_data' => 'customplan_days:'.$days]];
            }
            $this->render($update, $user, $this->config->all()['text_ask_days'] ?: '⏳ حالا مدت زمان دلخواه را انتخاب کنید 👇🏻', $rows);

            return;
        }

        if (($state['action'] ?? null) === 'send_custom_account') {
            $this->forwardManualAccount($update, $user, $state, $text);
        }
    }

    private function selectDays(TelegramUpdate $update, User $user, string $rawDays): void
    {
        $state = $this->state->get($user) ?? [];
        $days = (int) $rawDays;
        $gb = (float) ($state['gb'] ?? 0);
        $tier = (string) ($state['tier'] ?? 'default');
        $price = CustomPlanBotService::priceFor($gb, $days, $tier);

        if ($gb <= 0 || ! $price['ok']) {
            $this->state->clear($user);
            $this->render($update, $user, $price['error'] ?? 'خطایی رخ داد، لطفاً از ابتدا شروع کنید.', []);

            return;
        }

        $this->state->set($user, [
            'action' => 'custom_plan_confirm',
            'custom_plan' => true,
            'acc' => UserStateService::ACC_NEW,
            'plan' => 'custom',
            'tier' => $tier,
            'gb' => $gb,
            'days' => $days,
            'final_price' => $price['total'],
            'price' => $price['total'],
        ]);

        $text = ($this->config->all()['text_summary_title'] ?: '📋 خلاصه سفارش شما:')."\n\n";
        $text .= '⭐ نوع سرویس: '.($tier === 'Economic' ? 'اقتصادی' : 'ویژه')."\n";
        $text .= '📦 حجم: '.rtrim(rtrim(number_format($gb, 2, '.', ''), '0'), '.')." گیگابایت\n";
        $text .= '⏳ مدت: '.$days." روز\n";
        $text .= '💵 مبلغ قابل پرداخت: '.number_format($price['total'])." تومان\n\nآیا تایید می‌کنید؟";
        $this->render($update, $user, $text, [
            [['text' => '✅ | تایید و پرداخت', 'callback_data' => 'customplan_confirm']],
            [['text' => '❌ | انصراف', 'callback_data' => 'customplan_cancel']],
        ]);
    }

    private function showPaymentMethods(TelegramUpdate $update, User $user): void
    {
        $state = $this->state->get($user) ?? [];
        if (($state['action'] ?? null) !== 'custom_plan_confirm' || empty($state['custom_plan'])) {
            $this->render($update, $user, 'اطلاعات سفارش منقضی شده است. لطفاً از ابتدا شروع کنید.', []);

            return;
        }

        $check = CustomPlanBotService::priceFor((float) $state['gb'], (int) $state['days'], (string) $state['tier']);
        if (! $check['ok'] || (int) $check['total'] !== (int) $state['final_price']) {
            $this->state->clear($user);
            $this->render($update, $user, 'قیمت یا تنظیمات پلن تغییر کرده است. لطفاً سفارش را از ابتدا ثبت کنید.', []);

            return;
        }

        $rows = [];
        if ($this->settings->cardNumber() !== '') {
            $rows[] = [['text' => '💳 | کارت به کارت', 'callback_data' => 'customplan_card']];
        }
        $rows[] = [['text' => '👝 | کیف پول (موجودی '.number_format($this->wallets->balance($user->chat_id)).' تومان)', 'callback_data' => 'customplan_wallet']];
        foreach (OnlineGatewayService::buttonRows('buy') as $row) {
            $rows[] = $row;
        }
        $crypto = app(CryptoPayService::class)->menuScreen('buy');
        foreach ($crypto['kb'] as $row) {
            if (isset($row[0]['callback_data']) && str_starts_with($row[0]['callback_data'], 'crypto_net:')) {
                $rows[] = $row;
            }
        }
        $rows[] = [['text' => '❌ | انصراف', 'callback_data' => 'customplan_cancel']];

        $this->render($update, $user, '💳 انتخاب روش پرداخت\n\nمبلغ: '.number_format((int) $state['final_price']).' تومان\nلطفاً روش پرداخت را انتخاب کنید 👇', $rows);
    }

    private function beginCardPayment(TelegramUpdate $update, User $user): void
    {
        $state = $this->validatedOrder($user);
        if ($state === null) {
            $this->render($update, $user, 'اطلاعات سفارش منقضی شده است.', []);

            return;
        }

        $this->state->set($user, array_merge($state, [
            'action' => UserStateService::ACTION_PAY,
            'step' => 'pay',
            'pay' => PaymentMethod::Card->value,
            'custom_plan' => true,
            'payment_method' => 'card',
        ]));

        $text = '💳 لطفاً مبلغ '.number_format((int) $state['final_price']).' تومان را به کارت زیر واریز کرده و سپس تصویر رسید را ارسال کنید.';
        $text .= "\n\n<code>".e($this->settings->cardNumber()).'</code>';
        if ($this->settings->cardName() !== '') {
            $text .= "\n".e($this->settings->cardName());
        }
        $this->render($update, $user, $text, [[['text' => '❌ | انصراف', 'callback_data' => 'customplan_cancel']]], 'HTML');
    }

    private function payWithWallet(TelegramUpdate $update, User $user): void
    {
        $state = $this->validatedOrder($user);
        if ($state === null) {
            $this->render($update, $user, 'اطلاعات سفارش منقضی شده است.', []);

            return;
        }

        $amount = (int) $state['final_price'];
        $ledgerFailed = false;
        try {
            $payment = DB::transaction(function () use ($user, $state, $amount): ?Payment {
                if ($this->wallets->decreaseIfAffordable($user->chat_id, $amount) === null) {
                    return null;
                }

                $payment = $this->payments->create(
                    chatId: $user->chat_id,
                    clientId: Payment::NEW_CLIENT,
                    planId: 'custom',
                    price: (string) $amount,
                    method: PaymentMethod::Wallet,
                    status: null,
                );

                if ($payment === null) {
                    throw new \RuntimeException('Custom-plan wallet payment could not be recorded.');
                }

                $payment->forceFill([
                    'custom_gb' => $state['gb'],
                    'custom_days' => $state['days'],
                    'custom_group' => $state['tier'],
                ])->save();

                return $payment;
            });
        } catch (\Throwable $exception) {
            $ledgerFailed = true;
            Log::error('Custom-plan wallet debit was rolled back because its payment row could not be recorded.', [
                'chat_id' => (string) $user->chat_id,
                'error' => $exception->getMessage(),
            ]);
            $payment = null;
        }

        if ($payment === null) {
            $this->telegram->answerCallbackQueryQuietly(
                $update->callbackId(),
                $ledgerFailed ? 'ثبت سفارش ناموفق بود و مبلغی از کیف پول کسر نشد.' : 'موجودی کیف پول برای این سفارش کافی نیست.',
            );

            return;
        }

        $this->state->clear($user);
        $result = $this->provisioner->provision($payment);
        if ($result->isProvisioned()) {
            $message = '✅ پرداخت کیف پول انجام شد و سرویس شما آماده است.';
        } elseif ($result->awaitsManualDelivery()) {
            $message = '✅ پرداخت کیف پول انجام شد. سفارش شما در صف ساخت و تحویل دستی قرار گرفت.';
        } elseif ($result->needsManualReview()) {
            $message = '⚠️ پرداخت ثبت شد اما نتیجه Provisioning مبهم است؛ سفارش برای بررسی مدیر متوقف شد.';
        } elseif ($result->isFailed() || $result->isInProgress()) {
            $message = '⚠️ مبلغ از کیف پول کسر و سفارش ثبت شده است، اما آماده‌سازی خودکار کامل نشد. مدیران برای ادامه امن سفارش مطلع شدند.';
            foreach ($this->settings->adminIds() as $adminId) {
                try {
                    $this->telegram->sendMessage((string) $adminId, "⚠️ سفارش سفارشی کیف پول نیازمند اقدام مدیر است.\n"
                        .'سفارش: <code>'.$payment->order_number."</code>\nمبلغ: ".number_format($amount)." تومان\n"
                        .'وضعیت: '.e($result->status), [
                            'parse_mode' => 'HTML',
                            'reply_markup' => json_encode(['inline_keyboard' => [[[
                                'text' => '🔁 | تلاش مجدد Provisioning',
                                'callback_data' => 'payment_accept:'.(int) $payment->id,
                            ]]]], JSON_UNESCAPED_UNICODE),
                        ]);
                } catch (\Throwable) {
                    // The retryable payment remains visible in the admin orders page.
                }
            }
        } else {
            $message = '⚠️ وضعیت سفارش تغییر کرده است؛ برای جلوگیری از اقدام تکراری، ادامه آن متوقف شد.';
        }
        $this->telegram->sendMessage($user->chat_id, $message);
    }

    private function validatedOrder(User $user): ?array
    {
        $state = $this->state->get($user) ?? [];
        if (($state['action'] ?? null) !== 'custom_plan_confirm' || empty($state['custom_plan'])) {
            return null;
        }

        $price = CustomPlanBotService::priceFor((float) ($state['gb'] ?? 0), (int) ($state['days'] ?? 0), (string) ($state['tier'] ?? 'default'));
        if (! $price['ok'] || (int) $price['total'] !== (int) ($state['final_price'] ?? 0)) {
            return null;
        }

        return $state;
    }

    private function takeManualOrder(TelegramUpdate $update, User $admin, int $paymentId): void
    {
        if (! AdminGuard::fromSettings($this->settings)->isAdmin($update->fromUserId())) {
            return;
        }

        $payment = $this->payments->find($paymentId);
        if ($payment === null || ! $payment->custom_gb
            || $payment->is_paid->value !== PaymentStatus::Paid->value
            || $payment->provisioning_status !== Payment::PROVISIONING_MANUAL_DELIVERY
            || filled($payment->delivered_service_info)) {
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), 'این سفارش قابل تحویل دستی نیست.');

            return;
        }

        $this->state->set($admin, [
            'action' => 'send_custom_account',
            'payment_id' => $paymentId,
            'target_chat_id' => (string) $payment->chat_id,
        ]);
        $this->render($update, $admin, 'اطلاعات اکانت را در یک پیام متنی ارسال کنید؛ این پیام برای مشتری فرستاده می‌شود.', []);
    }

    private function forwardManualAccount(TelegramUpdate $update, User $admin, array $state, string $text): void
    {
        if (! AdminGuard::fromSettings($this->settings)->isAdmin($update->fromUserId() ?? $admin->chat_id) || $text === '') {
            return;
        }

        $paymentId = (int) ($state['payment_id'] ?? 0);
        $target = (string) ($state['target_chat_id'] ?? '');
        $sent = DB::transaction(function () use ($paymentId, $target): bool {
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->first();
            if ($payment === null || ! $payment->custom_gb || $payment->is_paid->value !== PaymentStatus::Paid->value
                || $payment->provisioning_status !== Payment::PROVISIONING_MANUAL_DELIVERY
                || (string) $payment->chat_id !== $target || filled($payment->delivered_service_info)) {
                return false;
            }

            $payment->forceFill([
                'delivered_service_info' => 'manual:'.now()->toIso8601String(),
                'provisioning_status' => Payment::PROVISIONING_COMPLETED,
                'provisioning_stage' => Payment::PROVISIONING_STAGE_COMPLETED,
            ])->save();

            return true;
        });

        if (! $sent) {
            $this->state->clear($admin);
            $this->telegram->sendMessage($admin->chat_id, 'این سفارش قبلاً تحویل شده یا دیگر قابل تحویل نیست.');

            return;
        }

        try {
            $this->telegram->sendMessage($target, "✅ اطلاعات اکانت شما:\n\n".e($text), [
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [
                    [['text' => '📦 | اکانت‌های من', 'callback_data' => 'accounts']],
                    [['text' => '🏡 | خانه', 'callback_data' => 'main_menu']],
                ]], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            Payment::query()->whereKey($paymentId)->update([
                'provisioning_status' => Payment::PROVISIONING_MANUAL_REVIEW,
                'provisioning_error' => 'Manual Telegram delivery outcome is uncertain; inspect the customer chat before any further action.',
            ]);
            Log::error('Manual custom-plan account delivery failed after delivery claim.', ['payment_id' => $paymentId, 'error' => $e->getMessage()]);
            $this->telegram->sendMessage($admin->chat_id, 'نتیجه ارسال به مشتری قطعی نیست؛ سفارش برای بررسی دستی قفل شد. پیش از هر اقدام، چت مشتری را بررسی کنید.');
            $this->state->clear($admin);

            return;
        }

        $this->state->clear($admin);
        $this->telegram->sendMessage($admin->chat_id, '✅ اطلاعات اکانت برای مشتری ارسال شد.');
    }

    private function cancel(TelegramUpdate $update, User $user): void
    {
        $this->state->clear($user);
        $this->render($update, $user, 'درخواست پلن سفارشی لغو شد.', []);
    }

    private function render(TelegramUpdate $update, User $user, string $text, array $rows, string $parseMode = ''): void
    {
        $params = ['reply_markup' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
        if ($parseMode !== '') {
            $params['parse_mode'] = $parseMode;
        }
        $messageId = $update->callbackMessageId();
        if ($messageId !== null) {
            try {
                $this->telegram->editMessageText($user->chat_id, $messageId, $text, $params);

                return;
            } catch (\Throwable) {
                // Telegram may reject an unchanged message; send a fresh prompt.
            }
        }
        $this->telegram->sendMessage($user->chat_id, $text, $params);
    }
}
