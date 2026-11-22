<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What triggered a wallet transaction. Persisted on
 * `wallet_transactions.type`.
 */
enum WalletTransactionType: string
{
    case Buy = 'BUY';
    case CardToCard = 'CARD_TO_CARD';
    case DoneByAdmin = 'DONE_BY_ADMIN';
    case WelcomeCredit = 'WELCOME_CREDIT';
    case Gateway = 'GATEWAY';
    case Refund = 'REFUND';
    case Gift = 'GIFT';
    case GiftRefund = 'GIFT_REFUND';

    public function label(): string
    {
        return match ($this) {
            self::Buy => 'خرید',
            self::CardToCard => 'کارت به کارت',
            self::DoneByAdmin => 'توسط ادمین',
            self::WelcomeCredit => 'هدیه خوش‌آمدگویی',
            self::Gateway => 'درگاه آنلاین',
            self::Refund => 'بازپرداخت',
            self::Gift => 'خرید کد هدیه',
            self::GiftRefund => 'بازگشت وجه هدیه',
        };
    }
}
