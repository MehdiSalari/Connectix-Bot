<?php

declare(strict_types=1);

namespace App\Services\Loyalty;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\LoyaltyCode;
use App\Models\LoyaltyPoint;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyReward;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\User;
use App\Services\Panel\PanelSettingsService;
use App\Services\Payment\PaymentService;
use App\Services\Plan\PlanService;
use App\Services\Purchase\ClientProvisioner;
use App\Services\Telegram\TelegramService;
use App\Support\JalaliCalendar;
use App\Support\JalaliDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** User-facing loyalty ledger, rewards, daily claims and discount vouchers. */
class LoyaltyWebAppService
{
    private const CODE_PREFIX = 'LP-';

    public function __construct(
        private readonly PaymentService $payments,
        private readonly ClientProvisioner $provisioner,
        private readonly PlanService $plans,
        private readonly TelegramService $telegram,
        private readonly PanelSettingsService $settings,
    ) {}

    public static function now(int $offsetSeconds = 0): string
    {
        return Carbon::now('Asia/Tehran')->addSeconds($offsetSeconds)->format('Y-m-d H:i:s');
    }

    public static function enabled(): bool
    {
        return LoyaltyAdminService::enabled();
    }

    public function summary(string $chatId): array
    {
        $balance = LoyaltyAdminService::balance($chatId);
        $rewards = $this->rewardsFor($chatId, $balance);
        $goal = null;
        foreach ($rewards as $reward) {
            if ($reward['cost'] > $balance && ($goal === null || $reward['cost'] < $goal['cost'])) {
                $goal = $reward;
            }
        }

        $history = LoyaltyPoint::query()->where('chat_id', $chatId)->orderByDesc('id')->limit(30)->get();
        $history = $history->map(fn (LoyaltyPoint $point): array => [
            'amount' => (int) $point->amount,
            'label' => self::typeLabel((string) $point->type),
            'note' => $point->type === 'admin' ? (string) ($point->user_note ?? '') : (string) ($point->note ?? ''),
            'date' => self::jalaliDate((string) $point->created_at),
        ])->all();

        $codes = $this->myCodes($chatId);
        $expiry = $this->nextExpiry($chatId);

        return [
            'ok' => true,
            'enabled' => true,
            'balance' => $balance,
            'rewards' => $rewards,
            'goal' => $goal === null ? null : [
                'title' => $goal['title'],
                'cost' => $goal['cost'],
                'missing' => $goal['cost'] - $balance,
            ],
            'next_expiry' => $expiry === null ? null : [
                'date' => self::jalaliDate($expiry['at']),
                'points' => $expiry['points'],
            ],
            'history' => $history,
            'codes' => $codes,
            'daily' => $this->dailyStatus($chatId),
            'rules' => [
                'rate' => (int) LoyaltyAdminService::setting('rate_toman'),
                'first_bonus' => (int) LoyaltyAdminService::setting('first_bonus'),
                'renew_bonus' => (int) LoyaltyAdminService::setting('renew_bonus'),
                'expiry_months' => (int) LoyaltyAdminService::setting('expiry_months'),
                'code_days' => (int) LoyaltyAdminService::setting('code_valid_days'),
                'admin_contact' => (string) LoyaltyAdminService::setting('admin_contact'),
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function rewardsFor(string $chatId, ?int $balance = null): array
    {
        $balance ??= LoyaltyAdminService::balance($chatId);
        $now = self::now();
        $out = [];

        foreach (LoyaltyAdminService::allRewards() as $reward) {
            $reward = (array) $reward;
            if (empty($reward['is_active']) || (! empty($reward['ends_at']) && $reward['ends_at'] <= $now)) {
                continue;
            }

            $reason = $this->rewardBlock($reward, $chatId, $balance);
            $stockLeft = ($reward['kind'] ?? '') === 'code_list'
                ? LoyaltyAdminService::poolStats((int) $reward['id'])['free']
                : ($reward['stock'] === null ? null : max(0, (int) $reward['stock'] - (int) $reward['redeemed_count']));

            $out[] = [
                'id' => (int) $reward['id'],
                'title' => (string) $reward['title'],
                'description' => (string) ($reward['description'] ?? ''),
                'kind' => (string) $reward['kind'],
                'value' => (int) $reward['value'],
                'plan_title' => (string) ($reward['plan_title'] ?? ''),
                'cost' => (int) $reward['cost'],
                'available' => $reason === null,
                'reason' => $reason,
                'stock_left' => $stockLeft,
            ];
        }

        return $out;
    }

    public function redeem(string $chatId, int $rewardId): array
    {
        if (! self::enabled()) {
            return ['ok' => false, 'error' => 'سیستم امتیاز در حال حاضر غیرفعال است.'];
        }

        $reward = LoyaltyReward::query()->find($rewardId);
        if ($reward === null) {
            return ['ok' => false, 'error' => 'جایزه پیدا نشد.'];
        }
        if ($reward->kind === 'auto_plan') {
            $pending = LoyaltyRedemption::query()->where('chat_id', $chatId)->where('reward_id', $rewardId)
                ->where('kind', 'auto_plan')->whereNull('used_at')->orderByDesc('id')->first();
            if ($pending !== null) {
                return $this->resumeAutoPlan($chatId, $reward->toArray(), $pending);
            }
        }
        if ($reward->kind === 'auto_plan' && $this->plans->findSellableById((string) $reward->plan_id) === null) {
            return ['ok' => false, 'error' => 'پلن این جایزه دیگر قابل ارائه نیست.'];
        }

        try {
            $result = DB::transaction(function () use ($chatId, $rewardId): array {
                // The legacy dbLockRun serialized every points operation for a
                // chat. Lock the durable user row to retain that invariant on
                // MySQL; locking only existing ledger rows cannot serialize a
                // first claim or a monthly-cap check.
                $user = User::query()->where('chat_id', $chatId)->lockForUpdate()->first();
                if ($user === null) {
                    return ['ok' => false, 'error' => 'ابتدا ربات را استارت کنید.'];
                }

                $currentReward = LoyaltyReward::query()->whereKey($rewardId)->first();
                if ($currentReward?->kind === 'auto_plan') {
                    $pending = LoyaltyRedemption::query()->where('chat_id', $chatId)->where('reward_id', $rewardId)
                        ->where('kind', 'auto_plan')->whereNull('used_at')->orderByDesc('id')->first();
                    if ($pending !== null) {
                        return ['ok' => false, 'pending' => true, 'error' => 'درخواست قبلی این جایزه هنوز تعیین تکلیف نشده است؛ درخواست جدید ثبت نکنید.'];
                    }
                }

                $reward = LoyaltyReward::query()->whereKey($rewardId)->lockForUpdate()->first();
                if ($reward === null) {
                    return ['ok' => false, 'error' => 'جایزه پیدا نشد.'];
                }

                $reason = $this->rewardBlock($reward->toArray(), $chatId, LoyaltyAdminService::balance($chatId));
                if ($reason !== null) {
                    return ['ok' => false, 'error' => $reason];
                }

                if ($reward->stock !== null) {
                    $reserved = LoyaltyReward::query()->whereKey($rewardId)
                        ->whereColumn('redeemed_count', '<', 'stock')
                        ->increment('redeemed_count');
                    if ($reserved !== 1) {
                        return ['ok' => false, 'error' => 'ظرفیت این جایزه تمام شد.'];
                    }
                    $reward->refresh();
                } else {
                    $reward->increment('redeemed_count');
                    $reward->refresh();
                }

                $claimed = null;
                if ($reward->kind === 'code_list') {
                    $claimed = LoyaltyCode::query()->where('reward_id', $rewardId)->whereNull('assigned_to')
                        ->orderBy('id')->lockForUpdate()->first();
                    if ($claimed === null) {
                        $reward->decrement('redeemed_count');

                        return ['ok' => false, 'error' => 'فعلاً کدی برای این جایزه باقی نمانده است.'];
                    }
                    $claimed->forceFill(['assigned_to' => $chatId, 'assigned_at' => self::now()])->save();
                }

                $manualCode = $reward->kind === 'manual' ? $this->randomManualCode() : null;
                $code = $manualCode ?? self::CODE_PREFIX.strtoupper(substr(bin2hex(random_bytes(6)), 0, 8));
                if (! $this->spendPoints($chatId, (int) $reward->cost, 'redeem', 'rd:'.$code, (string) $reward->title)) {
                    throw new \RuntimeException('Insufficient loyalty balance.');
                }

                $days = max(1, (int) ($reward->valid_days ?? LoyaltyAdminService::setting('code_valid_days')));
                $isManual = $reward->kind === 'manual';
                $isList = $reward->kind === 'code_list';
                $redemption = LoyaltyRedemption::query()->create([
                    'chat_id' => $chatId,
                    'reward_id' => $rewardId,
                    'reward_title' => $reward->title,
                    'points' => (int) $reward->cost,
                    'code' => $code,
                    'delivered_code' => $isList ? (string) $claimed->code : null,
                    'kind' => $reward->kind,
                    'value' => (int) $reward->value,
                    'plan_id' => $reward->plan_id,
                    'expires_at' => ($isManual || $isList) ? '2099-12-31 00:00:00' : self::now($days * 86400),
                    'used_at' => $isList ? self::now() : null,
                    'created_at' => self::now(),
                ]);

                return [
                    'ok' => true,
                    'redemption_id' => (int) $redemption->id,
                    'reward' => $reward->toArray(),
                    'code' => $code,
                    'delivered_code' => $claimed?->code,
                    'manual' => $isManual,
                    'list_code' => $isList,
                ];
            });
        } catch (\Throwable $exception) {
            Log::warning('Loyalty reward redemption failed.', ['chat_id' => $chatId, 'reward_id' => $rewardId, 'exception' => class_basename($exception)]);

            return ['ok' => false, 'error' => 'ثبت جایزه انجام نشد؛ موجودی امتیاز تغییر نکرد.'];
        }

        if (empty($result['ok'])) {
            return $result;
        }

        $reward = $result['reward'];
        $code = (string) $result['code'];
        $balance = LoyaltyAdminService::balance($chatId);

        if ($result['manual']) {
            $contact = trim((string) LoyaltyAdminService::setting('admin_contact'));
            $this->sendManualCode($chatId, (string) $reward['title'], $code, $contact);
            $this->notifyAdminManual($chatId, (string) $reward['title'], $code, (int) $reward['cost']);

            return ['ok' => true, 'manual' => true, 'code' => $code, 'admin_contact' => $contact, 'expires_at' => null, 'title' => $reward['title'], 'balance' => $balance];
        }

        if ($result['list_code']) {
            $this->sendListCode($chatId, (string) $reward['title'], (string) $result['delivered_code']);

            return ['ok' => true, 'list_code' => true, 'code' => $result['delivered_code'], 'expires_at' => null, 'title' => $reward['title'], 'balance' => $balance];
        }

        if (($reward['kind'] ?? '') === 'auto_plan') {
            return $this->deliverAutoPlan($chatId, $reward, $code, (int) $result['redemption_id']);
        }

        return ['ok' => true, 'code' => $code, 'expires_at' => self::now(max(1, (int) ($reward['valid_days'] ?? LoyaltyAdminService::setting('code_valid_days'))) * 86400), 'title' => $reward['title'], 'balance' => $balance];
    }

    public function dailyStatus(string $chatId): array
    {
        $points = (int) LoyaltyAdminService::setting('daily_points');
        $cap = (int) LoyaltyAdminService::setting('daily_month_cap');
        $enabled = LoyaltyAdminService::setting('daily_enabled') === '1' && $points > 0;
        $today = Carbon::now('Asia/Tehran')->format('Y-m-d');
        $ref = 'd:'.$chatId.':'.$today;
        $claimed = LoyaltyPoint::query()->where('type', 'daily')->where('ref', $ref)->exists();
        $monthPoints = (int) LoyaltyPoint::query()->where('chat_id', $chatId)->where('type', 'daily')
            ->where('created_at', '>=', self::jalaliMonthStart())->sum('amount');
        $remaining = $cap > 0 ? max(0, $cap - $monthPoints) : $points;

        return [
            'enabled' => $enabled,
            'points' => $enabled ? min($points, $remaining) : 0,
            'claimed' => $claimed,
            'month_points' => $monthPoints,
            'month_cap' => $cap,
        ];
    }

    public function claimDaily(string $chatId): array
    {
        try {
            $earned = DB::transaction(function () use ($chatId): int|array {
                // Serialize daily claims per user, matching v8's dbLockRun.
                $user = User::query()->where('chat_id', $chatId)->lockForUpdate()->first();
                if ($user === null) {
                    return ['ok' => false, 'error' => 'ابتدا ربات را استارت کنید.'];
                }

                $status = $this->dailyStatus($chatId);
                if (! $status['enabled']) {
                    return ['ok' => false, 'error' => 'ورود روزانه در حال حاضر فعال نیست.'];
                }
                if ($status['claimed']) {
                    return ['ok' => false, 'error' => 'امتیاز امروز را قبلاً دریافت کرده‌اید.'];
                }
                if ($status['points'] <= 0) {
                    return ['ok' => false, 'error' => 'سقف امتیاز این ماه تکمیل شده است.'];
                }

                $today = Carbon::now('Asia/Tehran')->format('Y-m-d');
                $points = (int) $status['points'];

                return $this->earnPoints($chatId, $points, 'daily', 'd:'.$chatId.':'.$today, 'ورود روزانه')
                    ? $points
                    : ['ok' => false, 'error' => 'امتیاز امروز قبلاً ثبت شده است.'];
            });
        } catch (\Throwable $exception) {
            Log::warning('Loyalty daily claim failed.', ['chat_id' => $chatId, 'exception' => class_basename($exception)]);

            return ['ok' => false, 'error' => 'ثبت ورود روزانه انجام نشد؛ لطفاً دوباره تلاش کنید.'];
        }

        if (is_array($earned)) {
            return $earned;
        }

        return ['ok' => true, 'points' => $earned, 'balance' => LoyaltyAdminService::balance($chatId)];
    }

    /** @return array<string, mixed>|null */
    public function lookup(string $code): ?array
    {
        $code = strtoupper(trim($code));
        if (! str_starts_with($code, self::CODE_PREFIX)) {
            return null;
        }

        $redemption = LoyaltyRedemption::query()->where('code', $code)->first();
        if ($redemption === null || ! in_array($redemption->kind, ['percent', 'fixed', 'free_plan'], true)) {
            return null;
        }

        return $redemption->toArray();
    }

    /** @return array{0: bool, 1: ?string, 2: ?array} */
    public function validateForUse(array $redemption, string $chatId, int|string|null $planId): array
    {
        if ((string) ($redemption['chat_id'] ?? '') !== $chatId) {
            return [false, 'این کد متعلق به حساب شما نیست.', null];
        }
        if (! empty($redemption['used_at'])) {
            return [false, 'این کد قبلاً استفاده شده است.', null];
        }
        if (! empty($redemption['expires_at']) && $redemption['expires_at'] <= self::now()) {
            return [false, 'اعتبار این کد به پایان رسیده است.', null];
        }
        if (! empty($redemption['plan_id']) && (string) $redemption['plan_id'] !== (string) $planId) {
            return [false, 'این کد برای پلن انتخاب‌شده قابل استفاده نیست.', null];
        }

        $kind = (string) $redemption['kind'];
        $virtual = [
            'coupon_code' => (string) $redemption['code'],
            'is_active' => 1,
            'is_applied_to_all_plans' => empty($redemption['plan_id']) ? 1 : 0,
            'plans_ids' => empty($redemption['plan_id']) ? [] : [(string) $redemption['plan_id']],
            'start_date_text' => null,
            'end_date_text' => (string) $redemption['expires_at'],
            'per_cent' => $kind === 'fixed' ? null : ($kind === 'free_plan' ? 100 : (int) $redemption['value']),
            'amount' => $kind === 'fixed' ? (int) $redemption['value'] : null,
        ];

        return [true, null, $virtual];
    }

    public function markUsed(string $code, string $chatId): bool
    {
        return LoyaltyRedemption::query()->where('code', strtoupper(trim($code)))
            ->where('chat_id', $chatId)->whereNull('used_at')
            ->update(['used_at' => self::now()]) === 1;
    }

    /** Award purchase/first/renewal points only after the payment is accepted. */
    public function onPaymentAccepted(int|string $paymentId, ?bool $isNewAccount = null): void
    {
        $payment = Payment::query()->find((int) $paymentId);
        if ($payment === null || $payment->is_paid !== PaymentStatus::Paid) {
            return;
        }

        $chatId = (string) $payment->chat_id;
        $coupon = strtoupper(trim((string) $payment->coupon));
        if (str_starts_with($coupon, self::CODE_PREFIX)) {
            $this->markUsed($coupon, $chatId);
        }

        if (! self::enabled() || $payment->method === PaymentMethod::Loyalty) {
            return;
        }
        if (LoyaltyAdminService::setting('exclude_resellers') === '1'
            && Reseller::query()->where('chat_id', $chatId)->where('status', 'ACTIVE')->exists()) {
            return;
        }

        $price = (int) round((float) str_replace(',', '', (string) $payment->price));
        $rate = max(1, (int) LoyaltyAdminService::setting('rate_toman'));
        $earned = $price > 0 ? intdiv($price, $rate) : 0;
        $newAccount = $isNewAccount ?? ((string) $payment->client_id === 'new');
        $firstPurchase = ! Payment::query()->where('chat_id', $chatId)->where('id', '<', $payment->id)
            ->where('is_paid', PaymentStatus::Paid->value)->exists();
        $total = 0;

        DB::transaction(function () use ($chatId, $payment, $earned, $firstPurchase, $newAccount, &$total): void {
            if ($earned > 0 && $this->earnPoints($chatId, $earned, 'purchase', 'pay:'.$payment->id, 'سفارش '.($payment->order_number ?: $payment->id))) {
                $total += $earned;
            }
            if ($firstPurchase) {
                $bonus = (int) LoyaltyAdminService::setting('first_bonus');
                if ($bonus > 0 && $this->earnPoints($chatId, $bonus, 'bonus_first', 'first:'.$chatId, 'هدیه اولین خرید')) {
                    $total += $bonus;
                }
            }
            if (! $newAccount) {
                $bonus = (int) LoyaltyAdminService::setting('renew_bonus');
                if ($bonus > 0 && $this->earnPoints($chatId, $bonus, 'bonus_renew', 'renew:'.$payment->id, 'هدیه تمدید')) {
                    $total += $bonus;
                }
            }
        });

        if ($total > 0 && LoyaltyAdminService::setting('notify_bot') === '1') {
            try {
                $this->telegram->sendMessage($chatId, '🎉 '.number_format($total).' امتیاز به حساب شما اضافه شد.');
            } catch (\Throwable $exception) {
                Log::info('Loyalty earned-points notification was not delivered.', ['chat_id' => $chatId, 'exception' => class_basename($exception)]);
            }
        }
    }

    private function deliverAutoPlan(string $chatId, array $reward, string $code, int $redemptionId): array
    {
        $payment = $this->payments->create(
            chatId: $chatId,
            clientId: 'new',
            planId: (string) $reward['plan_id'],
            price: 0,
            method: PaymentMethod::Loyalty,
            status: null,
            coupon: $code,
        );

        if ($payment === null) {
            $this->rollbackAutoPlan($chatId, $reward, $code, $redemptionId, null);

            return ['ok' => false, 'error' => 'ثبت سفارش خودکار انجام نشد؛ امتیاز شما برگشت داده شد.'];
        }

        return $this->processAutoPlan($chatId, $reward, $code, $redemptionId, $payment);
    }

    private function resumeAutoPlan(string $chatId, array $reward, LoyaltyRedemption $redemption): array
    {
        $payment = Payment::query()->where('chat_id', $chatId)->where('coupon', $redemption->code)->orderByDesc('id')->first();
        if ($payment === null) {
            return ['ok' => false, 'pending' => true, 'error' => 'درخواست قبلی ثبت شده اما وضعیت سفارش پیدا نشد؛ پشتیبانی باید آن را بررسی کند.'];
        }

        if ($payment->is_paid === PaymentStatus::Paid) {
            if ($payment->provisioning_status === Payment::PROVISIONING_COMPLETED) {
                $this->markUsed((string) $redemption->code, $chatId);

                return ['ok' => true, 'auto' => true, 'title' => $reward['title'], 'plan_title' => $reward['plan_title'] ?? '', 'balance' => LoyaltyAdminService::balance($chatId)];
            }

            return ['ok' => false, 'pending' => true, 'error' => 'سفارش قبلی در مرحله تحویل دستی یا بررسی است؛ درخواست جدید ثبت نکنید.'];
        }

        if ($payment->is_paid === PaymentStatus::Rejected
            || in_array((string) $payment->provisioning_status, [Payment::PROVISIONING_PROCESSING, Payment::PROVISIONING_MANUAL_REVIEW, Payment::PROVISIONING_COMPLETED, Payment::PROVISIONING_MANUAL_DELIVERY], true)) {
            return ['ok' => false, 'pending' => true, 'error' => 'وضعیت سفارش قبلی مشخص نشده است؛ برای جلوگیری از تحویل تکراری با پشتیبانی تماس بگیرید.'];
        }

        return $this->processAutoPlan($chatId, $reward, (string) $redemption->code, (int) $redemption->id, $payment);
    }

    private function processAutoPlan(string $chatId, array $reward, string $code, int $redemptionId, Payment $payment): array
    {
        try {
            $result = $this->provisioner->provision($payment);
        } catch (\Throwable $exception) {
            Log::warning('Loyalty auto-plan provisioning threw unexpectedly.', ['payment_id' => $payment->id, 'exception' => class_basename($exception)]);
            DB::transaction(function () use ($payment): void {
                $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
                if ($locked !== null && $locked->is_paid === PaymentStatus::Pending
                    && ! in_array((string) $locked->provisioning_status, [Payment::PROVISIONING_COMPLETED, Payment::PROVISIONING_MANUAL_REVIEW], true)) {
                    $locked->forceFill([
                        'provisioning_status' => Payment::PROVISIONING_MANUAL_REVIEW,
                        'provisioning_error' => 'Unexpected exception while processing a loyalty auto-plan; operator review required.',
                    ])->save();
                }
            });

            return ['ok' => false, 'pending' => true, 'error' => 'وضعیت تحویل نیازمند بررسی پشتیبانی است؛ امتیاز تا تعیین تکلیف محفوظ می‌ماند.'];
        }

        if ($result->isProvisioned() || ($result->isAlreadyDecided() && $result->payment->fresh()?->is_paid === PaymentStatus::Paid && $result->payment->fresh()?->provisioning_status === Payment::PROVISIONING_COMPLETED)) {
            $this->markUsed($code, $chatId);

            return ['ok' => true, 'auto' => true, 'title' => $reward['title'], 'plan_title' => $reward['plan_title'] ?? '', 'balance' => LoyaltyAdminService::balance($chatId)];
        }

        if ($result->isFailed()) {
            $rejected = $this->payments->markRejected((int) $payment->id);
            if ($rejected) {
                $this->rollbackAutoPlan($chatId, $reward, $code, $redemptionId, (int) $payment->id);

                return ['ok' => false, 'error' => 'تحویل پلن انجام نشد؛ چون شکست قطعی بود امتیاز شما برگشت داده شد.'];
            }
        }

        // Ambiguous/processing/manual-delivery states are frozen: no second
        // provisioning request and no automatic point refund.
        return ['ok' => false, 'pending' => true, 'error' => 'تحویل جایزه در حال بررسی است؛ از ثبت دوباره درخواست خودداری کنید.'];
    }

    private function rollbackAutoPlan(string $chatId, array $reward, string $code, int $redemptionId, ?int $paymentId): void
    {
        DB::transaction(function () use ($chatId, $reward, $code, $redemptionId, $paymentId): void {
            LoyaltyRedemption::query()->whereKey($redemptionId)->whereNull('used_at')->delete();
            LoyaltyReward::query()->whereKey($reward['id'])->where('redeemed_count', '>', 0)->decrement('redeemed_count');
            $this->earnPoints($chatId, (int) $reward['cost'], 'admin', 'refund:'.$code, 'بازگشت امتیاز (تحویل قطعی ناموفق)');
            if ($paymentId !== null) {
                Payment::query()->whereKey($paymentId)->where('is_paid', PaymentStatus::Rejected->value)->update(['coupon' => null]);
            }
        });
    }

    private function rewardBlock(array $reward, string $chatId, int $balance): ?string
    {
        $now = self::now();
        if (empty($reward['is_active'])) {
            return 'غیرفعال';
        }
        if (! empty($reward['starts_at']) && $reward['starts_at'] > $now) {
            return 'هنوز شروع نشده';
        }
        if (! empty($reward['ends_at']) && $reward['ends_at'] <= $now) {
            return 'پایان یافته';
        }
        if (($reward['stock'] ?? null) !== null && (int) $reward['redeemed_count'] >= (int) $reward['stock']) {
            return 'ظرفیت تمام شد';
        }
        if (($reward['kind'] ?? '') === 'code_list' && LoyaltyAdminService::poolStats((int) $reward['id'])['free'] <= 0) {
            return 'فعلاً کدی باقی نمانده';
        }
        if (($reward['per_user_month'] ?? null) !== null) {
            $count = LoyaltyRedemption::query()->where('chat_id', $chatId)->where('reward_id', $reward['id'])
                ->where('created_at', '>=', self::jalaliMonthStart())->count();
            if ($count >= (int) $reward['per_user_month']) {
                return 'سقف این ماه شما پر شده';
            }
        }
        if ($balance < (int) $reward['cost']) {
            return 'امتیاز کافی نیست ('.((int) $reward['cost'] - $balance).' امتیاز دیگر)';
        }

        return null;
    }

    private function spendPoints(string $chatId, int $points, string $type, string $ref, string $note): bool
    {
        if ($points <= 0) {
            return false;
        }
        $rows = LoyaltyPoint::query()->where('chat_id', $chatId)->where('amount', '>', 0)->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', self::now()))
            ->orderByRaw('(expires_at IS NULL) ASC')->orderBy('expires_at')->orderBy('id')->lockForUpdate()->get();
        if ($rows->sum('remaining') < $points) {
            return false;
        }

        $left = $points;
        foreach ($rows as $row) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, (int) $row->remaining);
            $row->remaining -= $take;
            $row->save();
            $left -= $take;
        }

        LoyaltyPoint::query()->create([
            'chat_id' => $chatId,
            'amount' => -$points,
            'remaining' => 0,
            'type' => $type,
            'ref' => $ref,
            'note' => mb_substr($note, 0, 255),
            'user_note' => null,
            'expires_at' => null,
            'created_at' => self::now(),
        ]);

        return true;
    }

    private function earnPoints(string $chatId, int $points, string $type, ?string $ref, string $note): bool
    {
        if ($points <= 0) {
            return false;
        }
        $months = max(0, (int) LoyaltyAdminService::setting('expiry_months'));

        try {
            LoyaltyPoint::query()->create([
                'chat_id' => $chatId,
                'amount' => $points,
                'remaining' => $points,
                'type' => $type,
                'ref' => $ref,
                'note' => mb_substr($note, 0, 255),
                'user_note' => null,
                'expires_at' => $months > 0 ? self::now($months * 30 * 86400) : null,
                'created_at' => self::now(),
            ]);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function myCodes(string $chatId): array
    {
        return LoyaltyRedemption::query()->where('chat_id', $chatId)->orderByDesc('id')->limit(20)->get()
            ->map(function (LoyaltyRedemption $redemption): array {
                $kind = (string) $redemption->kind;
                if ($kind === 'code_list') {
                    return ['title' => $redemption->reward_title, 'code' => (string) $redemption->delivered_code, 'status' => 'delivered', 'expires' => ''];
                }
                if ($kind === 'manual') {
                    return ['title' => $redemption->reward_title, 'code' => $redemption->code, 'status' => $redemption->used_at ? 'delivered' : 'manual', 'expires' => ''];
                }
                if ($kind === 'auto_plan') {
                    $payment = Payment::query()->where('coupon', $redemption->code)->where('chat_id', $redemption->chat_id)->latest('id')->first();
                    $delivered = $payment?->provisioning_status === Payment::PROVISIONING_COMPLETED;

                    return ['title' => $redemption->reward_title, 'code' => '', 'status' => $delivered ? 'delivered' : 'pending', 'expires' => ''];
                }
                $expired = $redemption->expires_at <= self::now();

                return [
                    'title' => $redemption->reward_title,
                    'code' => $redemption->code,
                    'status' => $redemption->used_at ? 'used' : ($expired ? 'expired' : 'active'),
                    'expires' => self::jalaliDate((string) $redemption->expires_at),
                ];
            })->all();
    }

    private function nextExpiry(string $chatId): ?array
    {
        $rows = LoyaltyPoint::query()->where('chat_id', $chatId)->where('amount', '>', 0)->where('remaining', '>', 0)
            ->whereNotNull('expires_at')->where('expires_at', '>', self::now())->orderBy('expires_at')->get(['expires_at', 'remaining']);
        $first = $rows->first();
        if ($first === null) {
            return null;
        }

        return [
            'at' => (string) $first->expires_at,
            'points' => (int) $rows->where('expires_at', $first->expires_at)->sum('remaining'),
        ];
    }

    public static function typeLabel(string $type): string
    {
        return [
            'purchase' => 'خرید',
            'bonus_first' => 'هدیهٔ اولین خرید',
            'bonus_renew' => 'هدیهٔ تمدید',
            'daily' => 'ورود روزانه',
            'redeem' => 'دریافت جایزه',
            'admin' => 'تنظیم توسط مدیر',
        ][$type] ?? $type;
    }

    private static function jalaliMonthStart(): string
    {
        $today = JalaliDate::today('Asia/Tehran');
        $gregorian = JalaliCalendar::toGregorian($today['year'], $today['month'], 1);

        return sprintf('%04d-%02d-%02d 00:00:00', $gregorian['year'], $gregorian['month'], $gregorian['day']);
    }

    private static function jalaliDate(string $date): string
    {
        $gregorian = JalaliCalendar::parseTimestamp($date);
        if ($gregorian === null) {
            return $date;
        }
        $time = Carbon::parse($gregorian, 'Asia/Tehran');
        $jalali = JalaliDate::gregorianToJalali((int) $time->format('Y'), (int) $time->format('n'), (int) $time->format('j'));

        return JalaliDate::toPersianDigits(sprintf('%04d/%02d/%02d', $jalali['year'], $jalali['month'], $jalali['day']));
    }

    private function randomManualCode(): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '23456789';
        $all = $letters.$digits;
        $chars = [$letters[random_int(0, strlen($letters) - 1)], $digits[random_int(0, strlen($digits) - 1)]];
        while (count($chars) < 8) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    private function sendManualCode(string $chatId, string $title, string $code, string $contact): void
    {
        $contactLine = $contact !== '' ? '👤 آیدی ادمین: <b>'.e($contact)."</b>\n" : '';
        $message = "🎁 <b>درخواست جایزه با موفقیت ثبت شد</b>\n━━━━━━━━━━━━━━\n🏆 جایزه: <b>".e($title)."</b>\n🎟 کد جایزه: <code>".e($code)."</code>\n━━━━━━━━━━━━━━\n\n📌 <b>مراحل دریافت جایزه</b>\n۱. به ادمین پشتیبانی مراجعه کنید.\n۲. کد جایزهٔ بالا را <b>به‌صورت متن</b> برای ادمین ارسال کنید.\n۳. پس از بررسی، جایزه برای شما ارسال می‌شود.\n\n".$contactLine.'⚠️ این کد اختصاصی حساب شماست؛ لطفاً آن را فقط برای ادمین ارسال کنید.';
        try {
            $this->telegram->sendMessage($chatId, $message, ['parse_mode' => 'HTML']);
        } catch (\Throwable $exception) {
            Log::info('Loyalty manual reward notification was not delivered.', ['chat_id' => $chatId, 'exception' => class_basename($exception)]);
        }
    }

    private function notifyAdminManual(string $chatId, string $title, string $code, int $cost): void
    {
        $user = DB::table('users')->where('chat_id', $chatId)->first();
        $username = trim((string) ($user->telegram_id ?? ''));
        $username = $username !== '' ? '@'.ltrim($username, '@') : 'ندارد';
        $message = "🎁 <b>درخواست جایزهٔ دستی</b>\n\n👤 ".e((string) ($user->name ?? '')).' ('.e($username).")\n🆔 <code>".e($chatId)."</code>\n🏆 ".e($title)."\n⭐ ".$cost." امتیاز کم شد\n🎟 کد: <code>".e($code).'</code>';
        foreach ($this->settings->adminIds() as $adminId) {
            try {
                $this->telegram->sendMessage($adminId, $message, ['parse_mode' => 'HTML']);
            } catch (\Throwable) {
                // Best-effort administrative notice; the redemption is persisted.
            }
        }
    }

    private function sendListCode(string $chatId, string $title, string $code): void
    {
        try {
            $this->telegram->sendMessage($chatId, '🎁 <b>'.e($title)."</b>\n\n🎟 کد تخفیف شما:\n<code>".e($code)."</code>\n\nهنگام خرید در ربات، در مرحلهٔ «کد تخفیف» این کد را وارد کنید.", ['parse_mode' => 'HTML']);
        } catch (\Throwable $exception) {
            Log::info('Loyalty list code notification was not delivered.', ['chat_id' => $chatId, 'exception' => class_basename($exception)]);
        }
    }
}
