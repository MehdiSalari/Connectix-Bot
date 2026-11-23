<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\LoyaltyRedemption;
use App\Models\User;
use App\Services\Coupon\CouponService;
use App\Services\Crypto\CryptoPayService;
use App\Services\Gateways\OnlineGatewayService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Plan\PlanService;
use App\Services\Resellers\ResellerService;

/**
 * Builds the shared purchase/renew payment-method screen from the current
 * order state. This is the Laravel counterpart of v8 `paymentMethodsScreen()`:
 * card, wallet, active online gateways, crypto and the optional coupon-first
 * row all use the same discounted amount and preserve the back callback.
 */
class PaymentMethodsScreenService
{
    public function __construct(
        private readonly PlanService $plans,
        private readonly PurchaseService $purchase,
        private readonly PanelSettingsService $settings,
        private readonly ResellerService $resellers,
        private readonly CouponService $coupons,
        private readonly CryptoPayService $crypto,
    ) {}

    public function cardToCardEnabled(): bool
    {
        return $this->settings->flag('connectix_bot.card_to_card_enabled', 'card_to_card_enabled', true);
    }

    public function couponsAllowed(User $user): bool
    {
        return $this->resellers->couponsAllowed($user);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{text: string, rows: array<int, array<int, array<string, string>>>, ok: bool}
     */
    public function build(User $user, array $state): array
    {
        $planId = trim((string) ($state['plan'] ?? ''));
        $isRenewal = (string) ($state['acc'] ?? 'new') !== 'new';
        $mode = $isRenewal ? 'renew' : 'buy';
        $plan = $isRenewal
            ? $this->plans->findByIdForExistingOrder($planId)
            : $this->plans->findSellableById($planId);

        if ($plan === null || empty($state['acc'])) {
            return [
                'text' => '⚠️ اطلاعات سفارش منقضی شده است. لطفاً از ابتدا پلن را انتخاب کنید.',
                'rows' => [[['text' => '🏡 | خانه', 'callback_data' => 'main_menu']]],
                'ok' => false,
            ];
        }

        $price = $this->purchase->amountDue($state);
        $priceText = number_format($price);
        $title = (string) ($this->plans->parsePlanTitle((string) ($plan['title'] ?? ''))['text'] ?? '');
        $account = (string) $state['acc'] === 'new'
            ? 'خرید اکانت جدید'
            : 'تمدید اکانت: '.(string) $state['acc'];
        $couponCode = trim((string) ($state['coupon_code'] ?? ''));
        $couponLine = '';

        if ($couponCode !== '') {
            $original = (int) str_replace(',', '', (string) ($state['original_price'] ?? 0));
            $couponLine = "\n🎟 کد تخفیف «".htmlspecialchars($couponCode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'» اعمال شد'
                .($original > 0 ? ' (قیمت اصلی: '.number_format($original).' تومان)' : '');
        }

        $text = "📝 اطلاعات اکانت شما\n\n📧 {$account}\n📦 پلن: {$title}\n💰 مبلغ: ".$priceText.' تومان'
            .$this->purchase->saleLine($state).$couponLine."\n\nلطفا روش پرداخت را انتخاب کنید 👇🏻";

        $rows = [];

        if ($couponCode !== '') {
            $rows[] = [
                ['text' => '🎟 | کد «'.$couponCode.'» اعمال شد', 'callback_data' => 'not'],
                ['text' => '❌ | حذف کد', 'callback_data' => 'pay_couponoff:0'],
            ];
        } elseif ($this->settings->flag('connectix_bot.coupon_first', 'coupon_first', true)
            && $this->resellers->couponsAllowed($user)
            && $this->couponsAvailable($user)) {
            $rows[] = [['text' => '🎟 | کد تخفیف دارم', 'callback_data' => 'discount_set:'.$priceText]];
        }

        if ($this->cardToCardEnabled()) {
            $rows[] = [['text' => '💳 | کارت به کارت', 'callback_data' => 'pay_card:'.$priceText]];
        }

        $rows[] = [['text' => $this->purchase->walletLabel($user), 'callback_data' => 'pay_wallet:'.$priceText]];
        $rows = array_merge($rows, OnlineGatewayService::buttonRows($mode));

        if ($this->crypto->isEnabled() && $this->crypto->activeNets() !== []) {
            $rows[] = [['text' => '🪙 | پرداخت با ارز دیجیتال', 'callback_data' => 'crypto_menu:'.$mode]];
        }

        $back = trim((string) ($state['back_cb'] ?? 'main_menu'));
        if ($back === '') {
            $back = 'main_menu';
        }

        $rows[] = [
            ['text' => '🏡 | خانه', 'callback_data' => 'main_menu'],
            ['text' => '↪️ | بازگشت', 'callback_data' => $back],
        ];

        return ['text' => $text, 'rows' => $rows, 'ok' => true];
    }

    private function couponsAvailable(User $user): bool
    {
        try {
            if ($this->coupons->hasAnyCoupons()) {
                return true;
            }

            return LoyaltyRedemption::query()
                ->where('chat_id', (string) $user->chat_id)
                ->whereNull('used_at')
                ->where('expires_at', '>=', now('Asia/Tehran')->format('Y-m-d H:i:s'))
                ->whereIn('kind', ['percent', 'fixed', 'free_plan'])
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
