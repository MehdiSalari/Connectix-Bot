<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Enums\PaymentMethod;
use App\Models\Payment;
use App\Models\User;
use App\Services\Coupon\CouponService;
use App\Services\Loyalty\LoyaltyWebAppService;
use App\Services\Payment\PaymentService;
use App\Services\Purchase\ClientProvisioner;
use App\Services\Purchase\PaymentMethodsScreenService;
use App\Services\Purchase\PurchaseService;
use App\Services\Resellers\ResellerService;
use App\Services\Telegram\MessageFactory;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Telegram\Contracts\UpdateHandler;
use App\Telegram\TelegramUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The coupon code step of the checkout.
 *
 * Port of the `discount` action branch of bot.php, which called
 * `discount('apply')` once the validation ladder had passed.
 *
 * This handler is the only one that reads a plain text message while a state
 * is open, so it sits late in the registry: the purchase steps answer first.
 */
class CouponHandler implements UpdateHandler
{
    public function __construct(
        private readonly TelegramService $telegram,
        private readonly CouponService $coupons,
        private readonly LoyaltyWebAppService $loyalty,
        private readonly PaymentService $payments,
        private readonly PurchaseService $purchase,
        private readonly PaymentMethodsScreenService $paymentMethods,
        private readonly ResellerService $resellers,
        private readonly ClientProvisioner $provisioner,
        private readonly MessageFactory $messages,
        private readonly UserStateService $state,
    ) {}

    public function supports(TelegramUpdate $update, User $user): bool
    {
        if ($update->text() === null) {
            return false;
        }

        return (($this->state->get($user) ?? [])['action'] ?? null) === UserStateService::ACTION_DISCOUNT;
    }

    public function handle(TelegramUpdate $update, User $user): void
    {
        $state = $this->state->get($user) ?? [];

        $code = trim((string) $update->text());

        if (! $this->resellers->couponsAllowed($user)) {
            $this->reject($user, '🚫 استفاده از کد تخفیف برای حساب نمایندگی شما فعال نیست.', (string) ($state['price'] ?? ''), $state);

            return;
        }

        $loyaltyCode = $this->loyalty->lookup($code);
        if ($loyaltyCode !== null) {
            [$valid, $error, $virtualCoupon] = $this->loyalty->validateForUse($loyaltyCode, (string) $user->chat_id, $state['plan'] ?? null);
            if (! $valid || $virtualCoupon === null) {
                $this->reject($user, $error ?? CouponService::ERROR_INVALID, (string) ($state['price'] ?? ''), $state);

                return;
            }

            $result = $this->coupons->apply($virtualCoupon, (string) ($state['original_price'] ?? $state['price'] ?? ''));
            if (! $result->isUsable()) {
                $this->reject($user, CouponService::ERROR_NO_DISCOUNT_VALUE, (string) ($state['price'] ?? ''), $state);

                return;
            }

            if ($result->finalPrice <= 0) {
                $this->completeFreeLoyaltyPurchase($user, $state, $code);

                return;
            }

            $this->accept($user, $state, $result->finalPrice, $code, $result->originalPrice, $result->discountAmount);

            return;
        }

        $reason = $this->coupons->rejectionReason($code, $state['plan'] ?? null);

        if ($reason !== null) {
            $this->reject($user, $reason, (string) ($state['price'] ?? ''), $state);

            return;
        }

        $coupon = $this->coupons->findByCode($code);

        if ($coupon === null) {
            $this->reject($user, CouponService::ERROR_INVALID, (string) ($state['price'] ?? ''), $state);

            return;
        }

        $result = $this->coupons->apply($coupon, (string) ($state['original_price'] ?? $state['price'] ?? ''));

        if (! $result->isUsable()) {
            $this->reject($user, CouponService::ERROR_NO_DISCOUNT_VALUE, (string) ($state['price'] ?? ''), $state);

            return;
        }

        if ($result->finalPrice <= 0) {
            // Ordinary coupons that cover the whole invoice are not a free
            // purchase mechanism. v8 only provisions a zero-total loyalty
            // voucher through the dedicated, idempotent delivery path above.
            $restored = $state;
            $restored['price'] = number_format($result->originalPrice);
            unset($restored['coupon_code'], $restored['final_price'], $restored['original_price']);
            $restored['action'] = UserStateService::ACTION_DISCOUNT;
            $restored['step'] = 'set';
            $this->purchase->applyCoupon($user, $restored);

            $this->reject($user, CouponService::ERROR_ZERO_TOTAL, (string) $result->originalPrice, $restored);

            return;
        }

        $this->accept($user, $state, $result->finalPrice, $result->couponCode, $result->originalPrice, $result->discountAmount);
    }

    /** A 100% loyalty voucher follows the legacy direct-delivery path, not receipt upload. */
    private function completeFreeLoyaltyPurchase(User $user, array $state, string $code): void
    {
        $clientId = $this->purchase->resolveClientId($state);
        if ($clientId === null) {
            $this->reject($user, 'اکانت مورد نظر پیدا نشد؛ لطفاً دوباره انتخاب کنید.', (string) ($state['price'] ?? ''), $state);

            return;
        }

        $existing = Payment::query()->where('chat_id', (string) $user->chat_id)->where('coupon', $code)->latest('id')->first();
        if ($existing !== null && $existing->is_paid?->isDecided()) {
            if ($existing->is_paid->value === '1') {
                $this->reject($user, 'این کد قبلاً استفاده شده است.', (string) ($state['price'] ?? ''), $state);

                return;
            }
            $existing = null;
        }

        if ($existing !== null && in_array((string) $existing->provisioning_status, [
            Payment::PROVISIONING_PROCESSING,
            Payment::PROVISIONING_MANUAL_REVIEW,
            Payment::PROVISIONING_COMPLETED,
        ], true)) {
            $this->reject($user, 'وضعیت سفارش قبلی با این کد هنوز مشخص نشده است؛ از ثبت دوباره خودداری کنید.', (string) ($state['price'] ?? ''), $state);

            return;
        }

        if ($existing !== null) {
            $samePlan = (string) $existing->plan_id === (string) ($state['plan'] ?? '');
            $sameClient = (string) $existing->client_id === (string) $clientId
                || ((string) $clientId === 'new'
                    && in_array((string) $existing->provisioning_stage, [Payment::PROVISIONING_STAGE_CLIENT_CREATED, Payment::PROVISIONING_STAGE_PLAN_ADDED], true));
            if (! $samePlan || ! $sameClient) {
                $this->reject($user, 'این کد به سفارش قبلی دیگری متصل است؛ برای جلوگیری از ثبت یا تحویل تکراری با پشتیبانی تماس بگیرید.', (string) ($state['price'] ?? ''), $state);

                return;
            }
        }

        $payment = $existing ?? $this->payments->create(
            chatId: $user->chat_id,
            clientId: $clientId,
            planId: (string) ($state['plan'] ?? ''),
            price: 0,
            method: PaymentMethod::Loyalty,
            coupon: $code,
        );

        if ($payment === null) {
            $this->reject($user, 'ثبت سفارش رایگان انجام نشد؛ لطفاً دوباره تلاش کنید.', (string) ($state['price'] ?? ''), $state);

            return;
        }

        $this->state->clear($user);
        try {
            $this->provisioner->provision($payment);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($payment): void {
                $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
                if ($locked !== null && ! $locked->is_paid->isDecided()
                    && ! in_array((string) $locked->provisioning_status, [Payment::PROVISIONING_COMPLETED, Payment::PROVISIONING_MANUAL_REVIEW], true)) {
                    $locked->forceFill([
                        'provisioning_status' => Payment::PROVISIONING_MANUAL_REVIEW,
                        'provisioning_error' => 'Unexpected exception while processing a free loyalty purchase; operator review required.',
                    ])->save();
                }
            });
            Log::warning('Free loyalty purchase threw unexpectedly; automatic retry frozen.', [
                'payment_id' => $payment->id,
                'exception' => class_basename($exception),
            ]);
            $this->telegram->sendMessage($user->chat_id, 'وضعیت تحویل سفارش نیازمند بررسی پشتیبانی است؛ لطفاً درخواست را دوباره ثبت نکنید.');
        }
    }

    /**
     * Report a coupon that cannot be used, keeping the user in the coupon step.
     *
     * Port of the error branch of bot.php, which offered one way out: back to
     * the card screen with the amount that was already in state.
     */
    private function reject(User $user, string $reason, string $price, array $state = []): void
    {
        $back = ! empty($state['coupon_flow']) ? 'pay_methods:0' : 'pay_card:'.$price;

        $this->telegram->sendMessage($user->chat_id, $reason, [
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [['text' => '↪️ | ادامه بدون کد', 'callback_data' => $back]],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Apply the coupon and show the card screen again with the new amount.
     *
     * Port of the `apply` branch of `discount()` plus the message bot.php sent
     * after it: the confirmation first, then the payment instructions.
     */
    private function accept(
        User $user,
        array $state,
        int $finalPrice,
        string $code,
        int $originalPrice,
        int $discountAmount,
    ): void {
        $formatted = number_format($finalPrice);

        $this->purchase->applyCoupon($user, [
            'action' => UserStateService::ACTION_PAY,
            'step' => 'pay',
            'pay' => $state['pay'] ?? null,
            'acc' => $state['acc'] ?? null,
            'group' => $state['group'] ?? null,
            'plan' => $state['plan'] ?? null,
            'price' => $finalPrice,
            'coupon_code' => $code,
            'original_price' => $originalPrice,
            'final_price' => $finalPrice,
            'coupon_flow' => $state['coupon_flow'] ?? false,
            'back_cb' => $state['back_cb'] ?? null,
            'sale_line' => $state['sale_line'] ?? '',
        ]);

        $this->telegram->sendMessage(
            $user->chat_id,
            "🎟 کد تخفیف با موفقیت اعمال شد 🎉\n💰 مبلغ ".number_format($discountAmount).' تومان از فاکتور کسر گردید.',
        );

        if (! empty($state['coupon_flow'])) {
            $screen = $this->paymentMethods->build($user, $this->state->get($user) ?? []);
            $this->telegram->sendMessage($user->chat_id, $screen['text'], [
                'reply_markup' => json_encode(['inline_keyboard' => $screen['rows']], JSON_UNESCAPED_UNICODE),
            ]);

            return;
        }

        $text = $this->messages->make('card', ['amount' => $formatted]);

        $this->telegram->sendMessage($user->chat_id, $text, [
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [['text' => "🎟 | کد تخفیف « {$code} » اعمال شد", 'callback_data' => 'not']],
                    [['text' => '❌ | انصراف', 'callback_data' => 'main_menu']],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
    }
}
