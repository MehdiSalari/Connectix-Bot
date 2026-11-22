<?php

declare(strict_types=1);

namespace App\Services\Features;

use App\Enums\WalletOperation;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\Bundle;
use App\Models\Client;
use App\Models\ExtraTrafficOrder;
use App\Models\Panel;
use App\Models\PanelSetting;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Panel\PanelSettingsService;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Panels\LocalPanelAccountService;
use App\Services\Telegram\TelegramService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Paid extra traffic for local P{panel}_{remote} and BN{bundle} accounts. */
class ExtraTrafficService
{
    private const GB = 1073741824;

    public function __construct(
        private readonly LocalPanelAccountService $accounts,
        private readonly PanelSettingsService $settings,
        private readonly TelegramService $telegram,
    ) {}

    public function enabled(): bool
    {
        return (string) PanelSetting::query()->where('setting_key', 'xtra_on')->value('setting_value') !== '0';
    }

    /** @return list<array{gb: float, price: int}> */
    public function packs(): array
    {
        $raw = PanelSetting::query()->where('setting_key', 'xtra_packs')->value('setting_value');
        $decoded = json_decode((string) $raw, true);
        $packs = [];

        foreach (is_array($decoded) ? $decoded : [] as $pack) {
            if (! is_array($pack)) {
                continue;
            }
            $gb = round((float) ($pack['gb'] ?? 0), 2);
            $price = (int) ($pack['price'] ?? 0);
            if ($gb > 0 && $gb <= 10000 && $price > 0) {
                $packs[] = ['gb' => $gb, 'price' => $price];
            }
        }

        return array_slice($packs, 0, 8);
    }

    /** @param array<int, array{gb: mixed, price: mixed}> $rows */
    public function saveSettings(bool $enabled, array $rows): ?string
    {
        $clean = [];
        foreach ($rows as $row) {
            $gb = round((float) str_replace(',', '.', (string) ($row['gb'] ?? '0')), 2);
            $price = (int) preg_replace('/\D/', '', (string) ($row['price'] ?? '0'));
            if ($gb <= 0 && $price <= 0) {
                continue;
            }
            if ($gb <= 0 || $gb > 10000 || $price <= 0) {
                return 'هر بسته باید حجم مثبت و قیمت معتبر داشته باشد.';
            }
            $clean[] = ['gb' => $gb, 'price' => $price];
        }
        if (count($clean) > 8) {
            return 'حداکثر ۸ بسته مجاز است.';
        }

        DB::transaction(function () use ($enabled, $clean): void {
            PanelSetting::query()->updateOrCreate(
                ['setting_key' => 'xtra_on'],
                ['setting_value' => $enabled ? '1' : '0'],
            );
            PanelSetting::query()->updateOrCreate(
                ['setting_key' => 'xtra_packs'],
                ['setting_value' => json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            );
        });

        return null;
    }

    public function offered(string $clientId): bool
    {
        if (! $this->enabled() || $this->packs() === []) {
            return false;
        }

        if (preg_match('/^P(\d+)_([A-Za-z0-9_-]{1,80})$/', $clientId, $matches) === 1) {
            return Panel::query()->whereKey((int) $matches[1])->where('is_active', true)->exists();
        }

        if (preg_match('/^BN(\d+)$/', $clientId, $matches) === 1) {
            return Bundle::query()
                ->whereKey((int) $matches[1])
                ->whereIn('status', ['active', 'limited'])
                ->whereHas('members', null, '>=', 2)
                ->whereDoesntHave('members', fn ($query) => $query
                    ->where(fn ($member) => $member->whereNull('remote_key')->orWhere('state', '!=', 'ok')))
                ->exists();
        }

        return false;
    }

    /**
     * Create a wallet debit and order atomically, then perform exactly one
     * remote mutation sequence. Ambiguous outcomes are frozen without refund.
     *
     * @return array{status: string, order: ExtraTrafficOrder, message: string}
     */
    public function purchase(string $chatId, string $clientId, int $packIndex, string $requestKey): array
    {
        if (! $this->offered($clientId)) {
            throw new \DomainException('خرید حجم اضافه برای این اکانت در دسترس نیست.');
        }
        $packs = $this->packs();
        if (! isset($packs[$packIndex])) {
            throw new \DomainException('بسته انتخاب‌شده دیگر در دسترس نیست.');
        }
        if (preg_match('/^[a-f0-9]{64}$/', $requestKey) !== 1) {
            throw new \InvalidArgumentException('شناسه درخواست معتبر نیست.');
        }

        $lock = Cache::lock('extra-traffic:'.$chatId, 30);
        if (! $lock->get()) {
            throw new \RuntimeException('درخواست دیگری برای کیف پول شما در حال انجام است.');
        }

        try {
            $pack = $packs[$packIndex];
            $bytes = (int) round($pack['gb'] * self::GB);
            $order = DB::transaction(function () use ($chatId, $clientId, $packIndex, $requestKey, $pack, $bytes): ExtraTrafficOrder {
                $existing = ExtraTrafficOrder::query()->where('request_key', $requestKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    if ((string) $existing->chat_id !== $chatId
                        || (string) $existing->client_id !== $clientId
                        || (int) $existing->pack_index !== $packIndex) {
                        throw new \InvalidArgumentException('شناسه درخواست قبلاً برای سفارش دیگری استفاده شده است.');
                    }

                    return $existing;
                }

                $client = Client::query()->whereKey($clientId)->lockForUpdate()->first();
                if ($client === null || (string) $client->chat_id !== $chatId) {
                    throw new \DomainException('این اکانت به حساب تلگرام شما متصل نیست.');
                }

                $wallet = Wallet::query()->where('chat_id', $chatId)->lockForUpdate()->first();
                if ($wallet === null || $wallet->balanceAmount() < $pack['price']) {
                    throw new \DomainException('موجودی کیف پول برای خرید این بسته کافی نیست.');
                }

                $wallet->forceFill(['balance' => (string) ($wallet->balanceAmount() - $pack['price'])])->save();
                $debit = WalletTransaction::query()->create([
                    'wallet_id' => $wallet->id,
                    'amount' => (string) $pack['price'],
                    'operation' => WalletOperation::Decrease->value,
                    'chat_id' => $chatId,
                    'status' => WalletTransactionStatus::Success->value,
                    'type' => WalletTransactionType::Buy->value,
                    'description' => 'خرید حجم اضافه '.rtrim(rtrim(number_format($pack['gb'], 2, '.', ''), '0'), '.').'GB',
                ]);

                return ExtraTrafficOrder::query()->create([
                    'request_key' => $requestKey,
                    'chat_id' => $chatId,
                    'client_id' => $clientId,
                    'pack_index' => $packIndex,
                    'gb' => $pack['gb'],
                    'bytes' => $bytes,
                    'price' => $pack['price'],
                    'status' => ExtraTrafficOrder::PROCESSING,
                    'debit_transaction_id' => $debit->id,
                ]);
            });

            if ($order->status !== ExtraTrafficOrder::PROCESSING || $order->wasRecentlyCreated === false) {
                return $this->resultForExisting($order);
            }

            try {
                $this->accounts->addTraffic($clientId, $bytes);
            } catch (PanelDriverException $exception) {
                if ($exception->ambiguous) {
                    $order = $this->markManualReview($order, $exception->getMessage());

                    return $this->resultForExisting($order);
                }

                $order = $this->refundDefiniteFailure($order, $exception->getMessage());

                return $this->resultForExisting($order);
            } catch (\Throwable $exception) {
                // A non-driver exception may occur after the remote write. Do
                // not refund or repeat an operation whose outcome is unknown.
                Log::error('Extra traffic purchase needs manual review.', [
                    'order_id' => $order->id,
                    'error' => $exception->getMessage(),
                ]);
                $order = $this->markManualReview($order, 'نتیجه عملیات پنل قطعی نیست: '.$exception->getMessage());

                return $this->resultForExisting($order);
            }

            ExtraTrafficOrder::query()
                ->whereKey($order->id)
                ->where('status', ExtraTrafficOrder::PROCESSING)
                ->update(['status' => ExtraTrafficOrder::APPLIED, 'review_reason' => null, 'updated_at' => now()]);
            $order->refresh();

            return $this->resultForExisting($order);
        } finally {
            $lock->release();
        }
    }

    /** @return array{status: string, order: ExtraTrafficOrder, message: string} */
    private function resultForExisting(ExtraTrafficOrder $order): array
    {
        $message = match ($order->status) {
            ExtraTrafficOrder::APPLIED => 'حجم اضافه با موفقیت به اکانت افزوده شد.',
            ExtraTrafficOrder::REFUNDED => 'افزودن حجم انجام نشد و مبلغ به کیف پول برگشت داده شد.',
            ExtraTrafficOrder::MANUAL_REVIEW => 'نتیجه عملیات پنل قطعی نیست؛ سفارش برای بررسی دستی متوقف شده و مبلغ فعلاً بازپرداخت نمی‌شود.',
            default => 'این درخواست قبلاً ثبت شده و قابل ارسال مجدد نیست.',
        };

        return ['status' => (string) $order->status, 'order' => $order, 'message' => $message];
    }

    private function markManualReview(ExtraTrafficOrder $order, string $reason): ExtraTrafficOrder
    {
        $transitioned = DB::transaction(function () use ($order, $reason): bool {
            $locked = ExtraTrafficOrder::query()->lockForUpdate()->find($order->id);
            if ($locked === null || $locked->status !== ExtraTrafficOrder::PROCESSING) {
                return false;
            }

            $locked->forceFill([
                'status' => ExtraTrafficOrder::MANUAL_REVIEW,
                'review_reason' => mb_substr($reason, 0, 4000),
            ])->save();

            return true;
        });
        $fresh = $order->fresh();
        if ($transitioned && $fresh !== null) {
            $this->notifyReview($fresh);
        }

        return $fresh ?? $order;
    }

    private function refundDefiniteFailure(ExtraTrafficOrder $order, string $reason): ExtraTrafficOrder
    {
        $result = DB::transaction(function () use ($order, $reason): ExtraTrafficOrder {
            $locked = ExtraTrafficOrder::query()->lockForUpdate()->find($order->id);
            if ($locked === null || $locked->status !== ExtraTrafficOrder::PROCESSING) {
                return $locked ?? $order;
            }
            $wallet = Wallet::query()->where('chat_id', $locked->chat_id)->lockForUpdate()->first();
            if ($wallet === null) {
                $locked->forceFill([
                    'status' => ExtraTrafficOrder::MANUAL_REVIEW,
                    'review_reason' => 'بازپرداخت لازم است اما کیف پول پیدا نشد: '.$reason,
                ])->save();

                return $locked;
            }

            $wallet->forceFill(['balance' => (string) ($wallet->balanceAmount() + (int) $locked->price)])->save();
            $refund = WalletTransaction::query()->create([
                'wallet_id' => $wallet->id,
                'amount' => (string) $locked->price,
                'operation' => WalletOperation::Increase->value,
                'chat_id' => $locked->chat_id,
                'status' => WalletTransactionStatus::Success->value,
                'type' => WalletTransactionType::Refund->value,
                'description' => 'بازپرداخت خرید حجم اضافه #'.$locked->id,
            ]);
            $locked->forceFill([
                'status' => ExtraTrafficOrder::REFUNDED,
                'refund_transaction_id' => $refund->id,
                'review_reason' => mb_substr($reason, 0, 4000),
            ])->save();

            return $locked;
        });
        if ($result->status === ExtraTrafficOrder::MANUAL_REVIEW) {
            $this->notifyReview($result);
        }

        return $result;
    }

    /** Operator reconciliation after independently verifying the remote panel state. */
    public function resolveManualReview(int $orderId, string $resolution): ExtraTrafficOrder
    {
        if (! in_array($resolution, ['applied', 'refund'], true)) {
            throw new \InvalidArgumentException('نتیجه بررسی دستی معتبر نیست.');
        }

        return DB::transaction(function () use ($orderId, $resolution): ExtraTrafficOrder {
            $order = ExtraTrafficOrder::query()->lockForUpdate()->findOrFail($orderId);
            if ($order->status !== ExtraTrafficOrder::MANUAL_REVIEW) {
                throw new \DomainException('فقط سفارش‌های نیازمند بررسی دستی قابل تعیین تکلیف هستند.');
            }

            if ($resolution === 'applied') {
                $order->forceFill([
                    'status' => ExtraTrafficOrder::APPLIED,
                    'review_reason' => 'اپراتور اعمال حجم روی پنل را تأیید کرد.',
                ])->save();

                return $order;
            }

            if ($order->refund_transaction_id !== null) {
                throw new \DomainException('بازپرداخت این سفارش قبلاً ثبت شده است.');
            }
            $wallet = Wallet::query()->where('chat_id', $order->chat_id)->lockForUpdate()->first();
            if ($wallet === null) {
                throw new \DomainException('کیف پول کاربر برای بازپرداخت پیدا نشد.');
            }
            $wallet->forceFill(['balance' => (string) ($wallet->balanceAmount() + (int) $order->price)])->save();
            $refund = WalletTransaction::query()->create([
                'wallet_id' => $wallet->id,
                'amount' => (string) $order->price,
                'operation' => WalletOperation::Increase->value,
                'chat_id' => $order->chat_id,
                'status' => WalletTransactionStatus::Success->value,
                'type' => WalletTransactionType::Refund->value,
                'description' => 'بازپرداخت دستی حجم اضافه #'.$order->id,
            ]);
            $order->forceFill([
                'status' => ExtraTrafficOrder::REFUNDED,
                'refund_transaction_id' => $refund->id,
                'review_reason' => 'اپراتور تأیید کرد که حجم روی پنل اعمال نشده است؛ مبلغ بازپرداخت شد.',
            ])->save();

            return $order;
        });
    }

    private function notifyReview(ExtraTrafficOrder $order): void
    {
        $text = "⚠️ سفارش حجم اضافه #{$order->id} نیازمند بررسی دستی است.\nاکانت: <code>".e($order->client_id)."</code>\nمبلغ: ".number_format((int) $order->price)." تومان\nهیچ retry یا بازپرداخت خودکاری انجام نمی‌شود.";
        foreach ($this->settings->adminIds() as $adminId) {
            try {
                $this->telegram->sendMessage((string) $adminId, $text, ['parse_mode' => 'HTML']);
            } catch (\Throwable $exception) {
                Log::warning('Could not notify an admin about an extra traffic review.', ['order_id' => $order->id]);
            }
        }
        try {
            $this->telegram->sendMessage((string) $order->chat_id, '⚠️ خرید حجم اضافه نیازمند بررسی دستی است. تا روشن شدن نتیجه، درخواست را دوباره ارسال نکنید.');
        } catch (\Throwable) {
            // The order remains durable even when Telegram is unavailable.
        }
    }

    /** Freeze abandoned in-flight purchases; never repeat their remote mutation. */
    public function reconcileStaleProcessing(int $ageMinutes = 10, int $limit = 100): int
    {
        $cutoff = now()->subMinutes(max(2, $ageMinutes));
        $ids = ExtraTrafficOrder::query()
            ->where('status', ExtraTrafficOrder::PROCESSING)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit(max(1, min(500, $limit)))
            ->pluck('id');

        $reconciled = 0;
        foreach ($ids as $id) {
            $chatId = (string) ExtraTrafficOrder::query()->whereKey($id)->value('chat_id');
            if ($chatId === '') {
                continue;
            }
            $lock = Cache::lock('extra-traffic:'.$chatId, 5);
            if (! $lock->get()) {
                continue;
            }

            try {
                $order = DB::transaction(function () use ($id, $cutoff): ?ExtraTrafficOrder {
                    $locked = ExtraTrafficOrder::query()->lockForUpdate()->find($id);
                    if ($locked === null || $locked->status !== ExtraTrafficOrder::PROCESSING
                        || $locked->created_at === null || $locked->created_at->gt($cutoff)) {
                        return null;
                    }

                    $locked->forceFill([
                        'status' => ExtraTrafficOrder::MANUAL_REVIEW,
                        'review_reason' => 'فرآیند خرید بدون ثبت نتیجه نهایی متوقف شده است؛ وضعیت پنل باید دستی بررسی شود.',
                    ])->save();

                    return $locked;
                });
                if ($order !== null) {
                    $this->notifyReview($order);
                    $reconciled++;
                }
            } finally {
                $lock->release();
            }
        }

        return $reconciled;
    }

    /** @return array{orders: Collection, count: int, revenue: int, review: int} */
    public function recent(int $limit = 50): array
    {
        return [
            'orders' => ExtraTrafficOrder::query()->latest('id')->limit(max(1, min(200, $limit)))->get(),
            'count' => ExtraTrafficOrder::query()->where('status', ExtraTrafficOrder::APPLIED)->count(),
            'revenue' => (int) ExtraTrafficOrder::query()->where('status', ExtraTrafficOrder::APPLIED)->sum('price'),
            'review' => ExtraTrafficOrder::query()->where('status', ExtraTrafficOrder::MANUAL_REVIEW)->count(),
        ];
    }
}
