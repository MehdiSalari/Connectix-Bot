<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminLocalServiceOperation;
use App\Models\CryptoPayment;
use App\Models\ExtraTrafficOrder;
use App\Models\GatewayOrder;
use App\Models\Payment;
use App\Models\SmsPayment;
use App\Models\WalletTransaction;
use App\Services\Panel\PanelSettingsService;
use App\Support\JalaliDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The wallet ledger.
 *
 * Port of the legacy transactions/wallet_transactions.php list, showing every
 * ledger entry with its owner, type and status.
 */
class AdminWalletTransactionController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));

        $transactions = WalletTransaction::query()
            ->with('user')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('gateway_orders')
                    ->whereColumn('gateway_orders.wallet_tx_id', 'wallet_transactions.id')
                    ->where('gateway_orders.status', 'EXPIRED');
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('crypto_payments')
                    ->whereColumn('crypto_payments.wallet_tx_id', 'wallet_transactions.id')
                    ->where('crypto_payments.status', 'EXPIRED');
            })
            ->when($search !== '', function ($query) use ($search): void {
                $query->where('chat_id', 'like', "%{$search}%");
            })
            ->orderByDesc('created_at')
            ->paginate(30)
            ->withQueryString();

        return view('admin.wallet-transactions.index', [
            'appName' => app(PanelSettingsService::class)->appName(),
            'transactions' => $transactions,
            'search' => $search,
        ]);
    }

    public function details(WalletTransaction $walletTransaction): JsonResponse
    {
        $walletTransaction->loadMissing('user');
        $user = $walletTransaction->user;
        $jalaliDate = JalaliDate::formatDateTime($walletTransaction->created_at);
        $source = null;

        if ($walletTransaction->type->value === 'DONE_BY_ADMIN') {
            $source = [
                'kind' => 'admin',
                'title' => 'تغییر موجودی توسط ادمین',
                'description' => 'این تغییر موجودی توسط ادمین ثبت شده است.',
                'date' => $jalaliDate,
            ];
        } else {
            $sms = SmsPayment::query()
                ->where('payment_type', 'wallet')
                ->where('payment_id', (string) $walletTransaction->getKey())
                ->latest('created_at')
                ->first();

            $gateway = GatewayOrder::query()->where('wallet_tx_id', $walletTransaction->getKey())->latest('created_at')->first();
            $crypto = CryptoPayment::query()->where('wallet_tx_id', $walletTransaction->getKey())->latest('created_at')->first();
            $extraTraffic = ExtraTrafficOrder::query()->where('debit_transaction_id', $walletTransaction->getKey())->first();
            $localOperation = AdminLocalServiceOperation::query()->where('debit_transaction_id', $walletTransaction->getKey())->first();

            if ($extraTraffic !== null) {
                $source = [
                    'kind' => 'purchase', 'title' => 'خرید ترافیک اضافه',
                    'description' => trim((string) $extraTraffic->gb).' گیگابایت ترافیک',
                    'amount' => number_format((int) $extraTraffic->price).' تومان',
                    'date' => JalaliDate::formatDateTime($extraTraffic->created_at),
                ];
            } elseif ($localOperation !== null) {
                $source = [
                    'kind' => 'purchase', 'title' => 'خرید سرویس',
                    'description' => trim((string) $localOperation->operation)
                        .($localOperation->username ? ' · '.$localOperation->username : ''),
                    'status' => (string) $localOperation->state,
                    'amount' => number_format((int) $localOperation->amount).' تومان',
                    'date' => JalaliDate::formatDateTime($localOperation->created_at),
                ];
            } elseif ($sms !== null) {
                $source = [
                    'kind' => 'payment', 'title' => 'شارژ کیف پول با پیامک بانکی',
                    'description' => $sms->message,
                    'bank' => $sms->bank,
                    'amount' => number_format((int) $sms->amount).' تومان',
                    'date' => JalaliDate::formatDateTime($sms->created_at),
                ];
            } elseif ($gateway !== null) {
                $source = [
                    'kind' => 'payment', 'title' => 'شارژ کیف پول از درگاه آنلاین',
                    'description' => 'درگاه: '.(string) $gateway->gateway.' · وضعیت: '.(string) $gateway->status,
                    'reference' => $gateway->ref_id ?: $gateway->authority,
                    'amount' => number_format((int) $gateway->amount_toman).' تومان',
                    'date' => JalaliDate::formatDateTime($gateway->paid_at ?? $gateway->created_at),
                ];
            } elseif ($crypto !== null) {
                $source = [
                    'kind' => 'payment', 'title' => 'شارژ کیف پول با رمزارز',
                    'description' => 'شبکه: '.(string) $crypto->network.' · وضعیت: '.(string) $crypto->status,
                    'reference' => $crypto->tx_hash ?: $crypto->submitted_hash,
                    'amount' => number_format((int) $crypto->amount_toman).' تومان',
                    'date' => JalaliDate::formatDateTime($crypto->submitted_at ?? $crypto->created_at),
                ];
            } elseif ($walletTransaction->type->value === 'BUY') {
                $payments = Payment::query()
                    ->where('chat_id', (string) $walletTransaction->chat_id)
                    ->where('method', 'wallet')
                    ->get()
                    ->filter(function (Payment $payment) use ($walletTransaction): bool {
                        if ($payment->priceAmount() !== (int) $walletTransaction->amount || $payment->created_at === null || $walletTransaction->created_at === null) {
                            return false;
                        }

                        return abs($payment->created_at->getTimestamp() - $walletTransaction->created_at->getTimestamp()) <= 600;
                    });
                $purchase = $payments->count() === 1 ? $payments->first() : null;

                $source = [
                    'kind' => 'purchase', 'title' => 'خرید با موجودی کیف پول',
                    'description' => $purchase === null
                        ? ($walletTransaction->description ?: 'تراکنش خرید در دفتر کیف پول ثبت شده است.')
                        : 'سفارش شماره '.($purchase->order_number ?: $purchase->getKey()).' · پلن: '.($purchase->plan_id ?: 'ثبت نشده'),
                    'coupon' => $purchase?->coupon,
                    'payment_status' => $purchase?->is_paid?->label(),
                    'amount' => number_format((int) $walletTransaction->amount).' تومان',
                    'date' => JalaliDate::formatDateTime($purchase?->created_at ?? $walletTransaction->created_at),
                ];
            } else {
                $source = [
                    'kind' => 'other', 'title' => $walletTransaction->type->label(),
                    'description' => $walletTransaction->description ?: 'جزئیات تکمیلی برای این تراکنش ثبت نشده است.',
                    'date' => $jalaliDate,
                ];
            }
        }

        return response()->json([
            'transaction' => [
                'id' => $walletTransaction->getKey(),
                'amount' => number_format((int) $walletTransaction->amount),
                'operation' => $walletTransaction->operation->label(),
                'direction' => $walletTransaction->operation->value === 'INCREASE' ? 'up' : 'down',
                'type' => $walletTransaction->type->label(),
                'status' => $walletTransaction->status->labelForAdmin(),
                'date' => $jalaliDate,
            ],
            'source' => $source,
            'user' => $user === null ? null : [
                'name' => $user->name,
                'chat_id' => $user->chat_id,
            ],
        ]);
    }
}
