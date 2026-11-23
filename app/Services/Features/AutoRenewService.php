<?php

declare(strict_types=1);

namespace App\Services\Features;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WalletOperation;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\AutoRenewRule;
use App\Models\Client;
use App\Models\PanelSetting;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Connectix\ConnectixService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Payment\PaymentService;
use App\Services\Plan\PlanService;
use App\Services\Purchase\ClientProvisioner;
use App\Services\Resellers\ResellerService;
use App\Services\Shop\FlashSaleAdminService;
use App\Services\Telegram\TelegramService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Wallet-paid automatic renewals, with the same guarded provisioning path as manual purchases. */
class AutoRenewService
{
    public function __construct(
        private readonly ConnectixService $connectix,
        private readonly PlanService $plans,
        private readonly PaymentService $payments,
        private readonly ClientProvisioner $provisioner,
        private readonly PanelSettingsService $settings,
        private readonly TelegramService $telegram,
        private readonly ResellerService $resellers,
    ) {}

    public function available(): bool
    {
        return (string) PanelSetting::query()->where('setting_key', 'autorenew_on')->value('setting_value') !== '0';
    }

    public function leadHours(): int
    {
        return max(1, min(168, (int) (PanelSetting::query()->where('setting_key', 'autorenew_lead_hours')->value('setting_value') ?? 24)));
    }

    public function saveSettings(bool $enabled, int $leadHours): void
    {
        DB::transaction(function () use ($enabled, $leadHours): void {
            PanelSetting::query()->updateOrCreate(
                ['setting_key' => 'autorenew_on'],
                ['setting_value' => $enabled ? '1' : '0'],
            );
            PanelSetting::query()->updateOrCreate(
                ['setting_key' => 'autorenew_lead_hours'],
                ['setting_value' => (string) max(1, min(168, $leadHours))],
            );
        });
    }

    public function isOn(string $clientId): bool
    {
        $rule = AutoRenewRule::query()->where('client_id', $clientId)->first();

        return $this->available() && $rule !== null && $rule->enabled && $rule->state === 'active';
    }

    /** @return array{enabled: bool, message: string} */
    public function toggle(string $chatId, string $clientId): array
    {
        if (! $this->available()) {
            return ['enabled' => false, 'message' => 'تمدید خودکار فعلاً توسط مدیر غیرفعال شده است.'];
        }

        $client = Client::query()->whereKey($clientId)->where('chat_id', $chatId)->first();
        if ($client === null) {
            throw new \DomainException('این اکانت به حساب تلگرام شما متصل نیست.');
        }

        $rule = AutoRenewRule::query()->where('client_id', $clientId)->first();
        if ($rule !== null && $rule->state === 'manual_review') {
            return ['enabled' => false, 'message' => 'این تمدید خودکار به بررسی پشتیبانی نیاز دارد و تا تعیین تکلیف سفارش قبلی قابل فعال‌سازی نیست.'];
        }
        if ($rule !== null && $rule->enabled) {
            $rule->forceFill(['enabled' => false, 'last_result' => 'کاربر تمدید خودکار را خاموش کرد'])->save();

            return ['enabled' => false, 'message' => $rule->current_payment_id !== null
                ? 'تمدیدهای بعدی خاموش شد؛ سفارش قبلی که مبلغ آن برداشت شده است برای جلوگیری از رهاشدن، تا تعیین نتیجه ادامه می‌یابد.'
                : 'تمدید خودکار خاموش شد؛ مبلغی برای تمدیدهای بعدی برداشت نخواهد شد.'];
        }
        if ($rule !== null && $rule->current_payment_id !== null) {
            return ['enabled' => false, 'message' => 'سفارش تمدید قبلی هنوز تعیین تکلیف نشده است؛ تا پایان آن نمی‌توان تمدید خودکار را دوباره فعال کرد.'];
        }

        $lastPayment = Payment::query()
            ->where('client_id', $clientId)
            ->where('is_paid', PaymentStatus::Paid->value)
            ->whereNotNull('plan_id')
            ->where('plan_id', '!=', '')
            ->orderByDesc('id')
            ->first();
        $planId = (string) ($lastPayment?->plan_id ?? '');
        $plan = $planId !== '' ? $this->plans->findByIdForExistingOrder($planId) : null;
        if ($plan === null) {
            return ['enabled' => false, 'message' => 'برای فعال‌سازی تمدید خودکار باید آخرین پلن خریداری‌شده هنوز در فهرست فروش باشد.'];
        }

        $price = $this->finalPrice($plan, $chatId);
        if ($price <= 0) {
            return ['enabled' => false, 'message' => 'قیمت فعلی پلن برای تمدید خودکار معتبر نیست.'];
        }

        AutoRenewRule::query()->updateOrCreate(
            ['client_id' => $clientId],
            [
                'chat_id' => $chatId,
                'plan_id' => $planId,
                'enabled' => true,
                'state' => 'active',
                'next_check' => 0,
                'fails' => 0,
                'last_result' => '',
                'current_payment_id' => null,
                'processing_started_at' => null,
            ],
        );

        return [
            'enabled' => true,
            'message' => 'تمدید خودکار روشن شد. حدود '.$this->leadHours().' ساعت پیش از پایان اشتراک یا هنگام اتمام حجم، همین پلن با قیمت روز از کیف پول تمدید می‌شود. قیمت نهایی هنگام تمدید دوباره محاسبه خواهد شد: '.number_format($price).' تومان.',
        ];
    }

    /** AutoTick-compatible gate: at most once every ten minutes. */
    public function runIfDue(): void
    {
        if (! $this->available() && ! AutoRenewRule::query()->whereNotNull('current_payment_id')->exists()) {
            return;
        }

        $last = (int) (PanelSetting::query()->where('setting_key', 'autorenew_ts')->value('setting_value') ?? 0);
        if (time() - $last < 600) {
            return;
        }

        PanelSetting::query()->updateOrCreate(
            ['setting_key' => 'autorenew_ts'],
            ['setting_value' => (string) time()],
        );
        $this->runAll(40);
    }

    public function runAll(int $budgetSeconds = 40): int
    {
        $globallyEnabled = $this->available();
        $ids = AutoRenewRule::query()->where('state', '!=', 'manual_review')
            ->where(function ($query) use ($globallyEnabled): void {
                $query->whereNotNull('current_payment_id');
                if ($globallyEnabled) {
                    $query->orWhere(fn ($active) => $active->where('enabled', true)->where('state', 'active'));
                }
            })
            ->where('next_check', '<=', time())
            ->orderBy('next_check')
            ->limit(60)
            ->pluck('id');

        $started = microtime(true);
        $processed = 0;
        foreach ($ids as $id) {
            if (microtime(true) - $started >= max(1, $budgetSeconds)) {
                break;
            }
            $rule = AutoRenewRule::query()->find($id);
            if ($rule === null) {
                continue;
            }
            $lock = Cache::lock('autorenew:'.$rule->client_id, 180);
            if (! $lock->get()) {
                continue;
            }
            try {
                $this->process((int) $id);
                $processed++;
            } catch (\Throwable $exception) {
                Log::error('Automatic renewal processing failed.', [
                    'rule_id' => $id,
                    'error' => $exception->getMessage(),
                ]);
                $this->recordReadFailure((int) $id, $exception->getMessage());
            } finally {
                $lock->release();
            }
        }

        return $processed;
    }

    private function process(int $ruleId): void
    {
        $rule = DB::transaction(function () use ($ruleId): ?AutoRenewRule {
            $locked = AutoRenewRule::query()->lockForUpdate()->find($ruleId);
            if ($locked === null || $locked->state === 'manual_review'
                || ($locked->current_payment_id === null && (! $this->available() || ! $locked->enabled || $locked->state !== 'active'))) {
                return null;
            }
            if ($locked->processing_started_at !== null && $locked->processing_started_at->gt(now()->subMinutes(5))) {
                return null;
            }
            $locked->forceFill(['processing_started_at' => now()])->save();

            return $locked->fresh();
        });
        if ($rule === null) {
            return;
        }

        if ($rule->current_payment_id !== null) {
            $payment = Payment::query()->find((int) $rule->current_payment_id);
            if ($payment === null) {
                $this->freezeRule($rule, 'سفارش پرداخت تمدید خودکار پیدا نشد؛ تطبیق کیف پول لازم است.');

                return;
            }
            // Resume the durable payment first. ClientProvisioner itself knows
            // which stages are safe to resume and freezes an expired in-flight
            // external POST instead of sending it again.
            $this->provisionExistingPayment($rule, $payment, 0);

            return;
        }

        $clientData = $this->connectix->getClientData((string) $rule->client_id);
        if (! is_array($clientData) || ! is_array($clientData['plans'][0] ?? null)) {
            $this->recordReadFailure($ruleId, 'اکانت یا اطلاعات اشتراک از پنل دریافت نشد.');

            return;
        }

        $currentPlan = $clientData['plans'][0];
        $expiry = $this->expiryTimestamp((string) ($currentPlan['expire_date'] ?? ''));
        $status = (string) ($currentPlan['panel_status'] ?? '');
        $now = time();
        $lead = $this->leadHours() * 3600;

        if ($expiry > 0 && $expiry < $now - 3 * 86400) {
            $this->disableRule($rule, 'اکانت از قبل بیش از سه روز منقضی شده بود.');
            $this->notify((string) $rule->chat_id, 'تمدید خودکار خاموش شد، چون اکانت چند روز است منقضی شده است. ابتدا آن را دستی تمدید کنید.');

            return;
        }

        if ((int) $rule->last_ok > $now - 6 * 3600) {
            $this->schedule($rule, $now + 6 * 3600, 'پس از تمدید موفق در دوره انتظار است.');

            return;
        }

        $due = ($expiry > 0 && $expiry - $now <= $lead) || in_array($status, ['limited', 'expired'], true);
        if (! $due) {
            $next = $expiry > 0 ? max($now + 1800, min($expiry - $lead, $now + 6 * 3600)) : $now + 6 * 3600;
            $this->schedule($rule, $next, 'در انتظار موعد تمدید.');

            return;
        }

        $plan = $this->plans->findByIdForExistingOrder((string) $rule->plan_id);
        if ($plan === null) {
            $this->disableRule($rule, 'پلن قبلی دیگر در کاتالوگ فروش موجود نیست.');
            $this->notify((string) $rule->chat_id, 'تمدید خودکار خاموش شد، چون پلن قبلی دیگر در فهرست فروش نیست.');

            return;
        }

        $price = $this->finalPrice($plan, (string) $rule->chat_id);
        if ($price <= 0) {
            $this->disableRule($rule, 'قیمت پلن معتبر نیست.');

            return;
        }

        $payment = $this->createWalletPayment($rule, $plan, $price);
        if ($payment === null) {
            $rule->refresh();
            if ($rule->current_payment_id !== null) {
                $existing = Payment::query()->find((int) $rule->current_payment_id);
                if ($existing !== null) {
                    $this->provisionExistingPayment($rule, $existing, $expiry);

                    return;
                }
            }
            $this->lowBalance($rule, $price);

            return;
        }

        $this->provisionExistingPayment($rule->fresh(), $payment, $expiry);
    }

    private function createWalletPayment(AutoRenewRule $rule, array $plan, int $price): ?Payment
    {
        return DB::transaction(function () use ($rule, $plan, $price): ?Payment {
            $lockedRule = AutoRenewRule::query()->lockForUpdate()->find($rule->id);
            if ($lockedRule === null || ! $lockedRule->enabled || $lockedRule->state !== 'active' || $lockedRule->current_payment_id !== null) {
                return null;
            }
            $wallet = Wallet::query()->where('chat_id', $lockedRule->chat_id)->lockForUpdate()->first();
            if ($wallet === null || $wallet->balanceAmount() < $price) {
                return null;
            }

            $payment = $this->payments->create(
                $lockedRule->chat_id,
                (string) $lockedRule->client_id,
                (string) $plan['id'],
                $price,
                PaymentMethod::Wallet,
                PaymentStatus::Pending,
            );
            if ($payment === null) {
                throw new \RuntimeException('ثبت سفارش تمدید خودکار انجام نشد.');
            }

            $wallet->forceFill(['balance' => (string) ($wallet->balanceAmount() - $price)])->save();
            WalletTransaction::query()->create([
                'wallet_id' => $wallet->id,
                'amount' => (string) $price,
                'operation' => WalletOperation::Decrease->value,
                'chat_id' => $lockedRule->chat_id,
                'status' => WalletTransactionStatus::Success->value,
                'type' => WalletTransactionType::Buy->value,
            ]);
            $lockedRule->forceFill([
                'current_payment_id' => $payment->id,
                'last_result' => 'برداشت کیف پول و ثبت سفارش انجام شد؛ در انتظار تمدید پنل.',
                'processing_started_at' => now(),
            ])->save();

            return $payment;
        });
    }

    private function provisionExistingPayment(AutoRenewRule $rule, Payment $payment, int $oldExpiry): void
    {
        if ($payment->is_paid === PaymentStatus::Paid && $payment->provisioning_status === Payment::PROVISIONING_COMPLETED) {
            $this->completeRule($rule, $oldExpiry);

            return;
        }
        if ($payment->is_paid === PaymentStatus::Rejected) {
            if (in_array((string) ($payment->provisioning_status ?? Payment::PROVISIONING_PENDING), [Payment::PROVISIONING_PENDING, Payment::PROVISIONING_RETRYABLE_FAILED], true)
                && in_array((string) ($payment->provisioning_stage ?? Payment::PROVISIONING_STAGE_NONE), [Payment::PROVISIONING_STAGE_NONE, Payment::PROVISIONING_STAGE_CREATING, Payment::PROVISIONING_STAGE_ADDING_PLAN], true)) {
                $this->refundRejectedBeforeWrite($rule, $payment);
            } else {
                $this->freezeRule($rule, 'سفارش تمدید توسط مدیر رد شده، اما مرحله ثبت نشان می‌دهد وضعیت پنل باید دستی بررسی شود.');
            }

            return;
        }
        if ($payment->is_paid === PaymentStatus::Paid) {
            $this->freezeRule($rule, 'سفارش تمدید پرداخت‌شده است اما وضعیت provisioning کامل نیست؛ بررسی دستی لازم است.');

            return;
        }
        if ($payment->needsProvisioningReview()) {
            $this->freezeRule($rule, (string) $payment->provisioning_error);

            return;
        }

        $result = $this->provisioner->provision($payment);
        $payment->refresh();

        if ($payment->is_paid === PaymentStatus::Rejected) {
            if (in_array((string) ($payment->provisioning_status ?? Payment::PROVISIONING_PENDING), [Payment::PROVISIONING_PENDING, Payment::PROVISIONING_RETRYABLE_FAILED], true)
                && in_array((string) ($payment->provisioning_stage ?? Payment::PROVISIONING_STAGE_NONE), [Payment::PROVISIONING_STAGE_NONE, Payment::PROVISIONING_STAGE_CREATING, Payment::PROVISIONING_STAGE_ADDING_PLAN], true)) {
                $this->refundRejectedBeforeWrite($rule, $payment);
            } else {
                $this->freezeRule($rule, 'سفارش تمدید هنگام اجرا توسط مدیر رد شد؛ وضعیت پنل باید دستی بررسی شود.');
            }

            return;
        }
        if ($result->isProvisioned() || ($payment->is_paid === PaymentStatus::Paid && $payment->provisioning_status === Payment::PROVISIONING_COMPLETED)) {
            $this->completeRule($rule, $oldExpiry);

            return;
        }
        if ($payment->is_paid === PaymentStatus::Paid) {
            $this->freezeRule($rule, 'سفارش تمدید هنگام اجرا پرداخت‌شده شد اما provisioning کامل نیست؛ بررسی دستی لازم است.');

            return;
        }
        if ($result->needsManualReview() || $result->awaitsManualDelivery() || $payment->needsProvisioningReview()) {
            $this->freezeRule($rule, $result->reason ?? (string) $payment->provisioning_error);
            $this->notify((string) $rule->chat_id, 'تمدید خودکار به نتیجه قطعی نرسید و برای بررسی پشتیبانی متوقف شد. مبلغ تا تعیین تکلیف بازپرداخت نمی‌شود.');

            return;
        }
        if ($result->isInProgress()) {
            $this->schedule($rule, time() + 300, 'سفارش تمدید هنوز در حال پردازش است.');

            return;
        }

        if ($result->isFailed()) {
            if (in_array((string) $payment->provisioning_stage, [Payment::PROVISIONING_STAGE_CLIENT_CREATED, Payment::PROVISIONING_STAGE_PLAN_ADDED], true)) {
                $this->recordResumableFailure($rule, $payment, (string) $result->reason);

                return;
            }
            $this->refundDefiniteFailure($rule, $payment, (string) $result->reason);

            return;
        }

        $this->schedule($rule, time() + 3600, 'نتیجه سفارش تمدید مشخص نیست؛ سفارش برای بررسی ایمن دوباره خوانده می‌شود.');
    }

    /** A human rejected the still-unwritten wallet order; return its debit once. */
    private function refundRejectedBeforeWrite(AutoRenewRule $rule, Payment $payment): void
    {
        $refunded = DB::transaction(function () use ($rule, $payment): bool {
            $lockedPayment = Payment::query()->lockForUpdate()->find($payment->id);
            $lockedRule = AutoRenewRule::query()->lockForUpdate()->find($rule->id);
            if ($lockedPayment === null || $lockedRule === null
                || $lockedPayment->is_paid !== PaymentStatus::Rejected
                || ! in_array((string) ($lockedPayment->provisioning_status ?? Payment::PROVISIONING_PENDING), [Payment::PROVISIONING_PENDING, Payment::PROVISIONING_RETRYABLE_FAILED], true)
                || ! in_array((string) ($lockedPayment->provisioning_stage ?? Payment::PROVISIONING_STAGE_NONE), [Payment::PROVISIONING_STAGE_NONE, Payment::PROVISIONING_STAGE_CREATING, Payment::PROVISIONING_STAGE_ADDING_PLAN], true)
                || (int) $lockedRule->current_payment_id !== (int) $lockedPayment->id) {
                return false;
            }
            $wallet = Wallet::query()->where('chat_id', $lockedPayment->chat_id)->lockForUpdate()->first();
            if ($wallet === null) {
                $lockedRule->forceFill(['enabled' => false, 'state' => 'manual_review', 'processing_started_at' => null, 'last_result' => 'کیف پول برای بازپرداخت سفارش ردشده پیدا نشد.'])->save();

                return false;
            }
            $amount = $lockedPayment->priceAmount();
            $wallet->forceFill(['balance' => (string) ($wallet->balanceAmount() + $amount)])->save();
            WalletTransaction::query()->create([
                'wallet_id' => $wallet->id,
                'amount' => (string) $amount,
                'operation' => WalletOperation::Increase->value,
                'chat_id' => $lockedPayment->chat_id,
                'status' => WalletTransactionStatus::Success->value,
                'type' => WalletTransactionType::Refund->value,
            ]);
            $fails = (int) $lockedRule->fails + 1;
            $lockedRule->forceFill([
                'current_payment_id' => null,
                'processing_started_at' => null,
                'fails' => $fails,
                'enabled' => $lockedRule->enabled && $fails < 5,
                'state' => $fails >= 5 ? 'disabled' : ($lockedRule->enabled ? 'active' : 'disabled'),
                'next_check' => time() + 3600,
                'last_result' => 'سفارش قبل از write توسط مدیر رد شد و مبلغ بازپرداخت شد.',
            ])->save();

            return true;
        });
        if ($refunded) {
            $this->notify((string) $rule->chat_id, 'سفارش تمدید خودکار توسط مدیر رد شد و مبلغ '.number_format($payment->priceAmount()).' تومان به کیف پول شما بازگشت داده شد.');
        }
    }

    private function refundDefiniteFailure(AutoRenewRule $rule, Payment $payment, string $reason): void
    {
        $refunded = DB::transaction(function () use ($rule, $payment, $reason): bool {
            $lockedPayment = Payment::query()->lockForUpdate()->find($payment->id);
            $lockedRule = AutoRenewRule::query()->lockForUpdate()->find($rule->id);
            $status = (string) ($lockedPayment?->provisioning_status ?? Payment::PROVISIONING_PENDING);
            $stage = (string) ($lockedPayment?->provisioning_stage ?? Payment::PROVISIONING_STAGE_NONE);
            $provenNotWritten = ($status === Payment::PROVISIONING_PENDING && $stage === Payment::PROVISIONING_STAGE_NONE)
                || ($status === Payment::PROVISIONING_RETRYABLE_FAILED && in_array($stage, [Payment::PROVISIONING_STAGE_CREATING, Payment::PROVISIONING_STAGE_ADDING_PLAN], true));
            if ($lockedPayment === null || $lockedRule === null
                || $lockedPayment->is_paid !== PaymentStatus::Pending
                || ! $provenNotWritten
                || (int) $lockedRule->current_payment_id !== (int) $lockedPayment->id) {
                return false;
            }
            $wallet = Wallet::query()->where('chat_id', $lockedPayment->chat_id)->lockForUpdate()->first();
            if ($wallet === null) {
                $lockedRule->forceFill(['enabled' => false, 'state' => 'manual_review', 'last_result' => 'کیف پول برای بازپرداخت پیدا نشد. '.$reason, 'processing_started_at' => null])->save();

                return false;
            }
            $amount = $lockedPayment->priceAmount();
            $wallet->forceFill(['balance' => (string) ($wallet->balanceAmount() + $amount)])->save();
            WalletTransaction::query()->create([
                'wallet_id' => $wallet->id,
                'amount' => (string) $amount,
                'operation' => WalletOperation::Increase->value,
                'chat_id' => $lockedPayment->chat_id,
                'status' => WalletTransactionStatus::Success->value,
                'type' => WalletTransactionType::Refund->value,
            ]);
            $lockedPayment->forceFill(['is_paid' => PaymentStatus::Rejected])->save();
            $fails = (int) $lockedRule->fails + 1;
            $lockedRule->forceFill([
                'current_payment_id' => null,
                'processing_started_at' => null,
                'fails' => $fails,
                'enabled' => $lockedRule->enabled && $fails < 5,
                'state' => $fails >= 5 ? 'disabled' : ($lockedRule->enabled ? 'active' : 'disabled'),
                'next_check' => time() + 3600,
                'last_result' => mb_substr('تمدید قطعی ناموفق بود و مبلغ بازپرداخت شد: '.$reason, 0, 190),
            ])->save();

            return true;
        });

        if ($refunded) {
            $this->notify((string) $rule->chat_id, 'تمدید خودکار انجام نشد و مبلغ '.number_format($payment->priceAmount()).' تومان به کیف پول شما برگشت داده شد. در صورت باقی‌بودن تمدید خودکار، بعداً دوباره تلاش می‌شود.');
        }
    }

    private function recordResumableFailure(AutoRenewRule $rule, Payment $payment, string $reason): void
    {
        DB::transaction(function () use ($rule, $payment, $reason): void {
            $lockedRule = AutoRenewRule::query()->lockForUpdate()->find($rule->id);
            $lockedPayment = Payment::query()->lockForUpdate()->find($payment->id);
            if ($lockedRule === null || $lockedPayment === null || $lockedPayment->is_paid !== PaymentStatus::Pending) {
                return;
            }
            $fails = (int) $lockedRule->fails + 1;
            $disable = $fails >= 5;
            $lockedRule->forceFill([
                'fails' => $fails,
                'enabled' => $lockedRule->enabled && ! $disable,
                'state' => $disable ? 'manual_review' : ($lockedRule->enabled ? 'active' : 'disabled'),
                'next_check' => time() + 3600,
                'processing_started_at' => null,
                'last_result' => mb_substr('نوشتن پنل تأیید شده است؛ فقط ادامه امن مراحل محلی/خواندنی تکرار می‌شود: '.$reason, 0, 190),
            ])->save();
            if ($disable) {
                $lockedPayment->forceFill([
                    'provisioning_status' => Payment::PROVISIONING_MANUAL_REVIEW,
                    'provisioning_error' => 'ادامه تکمیل سفارش تمدید پس از پنج خطا به بررسی دستی منتقل شد: '.$reason,
                ])->save();
            }
        });
        if ((int) $rule->fresh()->fails >= 5) {
            $this->notify((string) $rule->chat_id, 'تمدید خودکار پس از چند خطای متوالی متوقف شد و سفارش فعلی برای بررسی پشتیبانی باقی ماند. مبلغ تا تعیین تکلیف بازپرداخت نمی‌شود.');
        }
    }

    private function completeRule(AutoRenewRule $rule, int $oldExpiry): void
    {
        try {
            $fresh = $this->connectix->getClientData((string) $rule->client_id);
        } catch (\Throwable $exception) {
            // Payment/provisioning is already confirmed. A follow-up GET must
            // not strand a paid order or trigger another debit; only the
            // optional short-plan guard is deferred to the next normal cycle.
            $fresh = null;
            Log::warning('Auto-renew succeeded but the post-renew expiry could not be verified.', [
                'rule_id' => $rule->id,
                'error' => $exception->getMessage(),
            ]);
        }
        $newExpiry = is_array($fresh) ? $this->expiryTimestamp((string) ($fresh['plans'][0]['expire_date'] ?? '')) : 0;
        $shortPlan = $newExpiry > $oldExpiry && $newExpiry > 0 && $newExpiry - time() <= $this->leadHours() * 3600;
        $rule->refresh();
        $remainEnabled = $rule->enabled && ! $shortPlan;
        $rule->forceFill([
            'enabled' => $remainEnabled,
            'state' => $remainEnabled ? 'active' : 'disabled',
            'current_payment_id' => null,
            'processing_started_at' => null,
            'last_ok' => time(),
            'next_check' => time() + 6 * 3600,
            'fails' => 0,
            'last_result' => $shortPlan ? 'مدت پلن کوتاه‌تر از زمان lead است؛ برای جلوگیری از تمدید تکراری خاموش شد.' : 'تمدید با موفقیت انجام شد.',
        ])->save();
        if ($shortPlan) {
            $this->notify((string) $rule->chat_id, 'تمدید خودکار خاموش شد؛ مدت پلن کوتاه‌تر از بازه تمدید پیش از پایان است و تمدید خودکار می‌توانست چند بار برداشت کند.');
        }
    }

    private function lowBalance(AutoRenewRule $rule, int $price): void
    {
        $balance = Wallet::query()->where('chat_id', $rule->chat_id)->value('balance') ?? 0;
        $now = time();
        $sendNotice = (int) $rule->last_notice < $now - 86400;
        $rule->forceFill([
            'fails' => (int) $rule->fails + 1,
            'next_check' => $now + 3 * 3600,
            'last_notice' => $sendNotice ? $now : $rule->last_notice,
            'processing_started_at' => null,
            'last_result' => 'موجودی کیف پول برای تمدید کافی نیست.',
        ])->save();
        if ($sendNotice) {
            $this->notify((string) $rule->chat_id, '⚠️ تمدید خودکار انجام نشد؛ مبلغ پلن '.number_format($price).' تومان و موجودی کیف پول '.number_format((int) $balance).' تومان است. کیف پول را شارژ کنید؛ تمدید دوباره بررسی می‌شود.');
        }
    }

    private function recordReadFailure(int $ruleId, string $reason): void
    {
        $rule = AutoRenewRule::query()->find($ruleId);
        if ($rule === null || $rule->state !== 'active') {
            return;
        }
        $fails = (int) $rule->fails + 1;
        $disable = $fails >= 5;
        $rule->forceFill([
            'fails' => $fails,
            'enabled' => ! $disable,
            'state' => $disable ? 'disabled' : 'active',
            'next_check' => time() + 3600,
            'processing_started_at' => null,
            'last_result' => mb_substr($reason, 0, 190),
        ])->save();
        if ($disable) {
            $this->notify((string) $rule->chat_id, 'تمدید خودکار پس از پنج خطای متوالی در خواندن اکانت خاموش شد. برای ادامه، وضعیت اکانت را بررسی و دوباره فعال کنید.');
        }
    }

    private function schedule(AutoRenewRule $rule, int $next, string $result): void
    {
        $rule->forceFill(['next_check' => $next, 'last_result' => mb_substr($result, 0, 190), 'processing_started_at' => null])->save();
    }

    private function disableRule(AutoRenewRule $rule, string $reason): void
    {
        $rule->forceFill(['enabled' => false, 'state' => 'disabled', 'processing_started_at' => null, 'last_result' => mb_substr($reason, 0, 190)])->save();
    }

    private function freezeRule(AutoRenewRule $rule, string $reason): void
    {
        $rule->forceFill(['enabled' => false, 'state' => 'manual_review', 'processing_started_at' => null, 'last_result' => mb_substr($reason, 0, 190)])->save();
        foreach ($this->settings->adminIds() as $adminId) {
            $this->notify((string) $adminId, '⚠️ تمدید خودکار به بررسی دستی منتقل شد. سفارش: #'.(int) $rule->current_payment_id.'؛ اکانت: '.$rule->client_id.'؛ علت: '.mb_substr($reason, 0, 500));
        }
    }

    private function finalPrice(array $plan, string $chatId): int
    {
        $base = max(0, (int) str_replace(',', '', (string) ($plan['sell_price'] ?? $plan['price'] ?? 0)));
        $reseller = Reseller::query()->where('chat_id', $chatId)->first();
        $resellerPrice = $base;
        if ($reseller !== null && $reseller->isActive()) {
            $discount = $this->resellers->discountFor($reseller);
            $resellerPrice = $discount['type'] === 'fixed'
                ? max(0, $base - (int) round($discount['value']))
                : max(0, (int) round($base * (1 - max(0, min(100, $discount['value'])) / 100)));
        }
        $sale = FlashSaleAdminService::activeMap([(string) $plan['id']])[(string) $plan['id']] ?? null;
        [$salePrice] = FlashSaleAdminService::priceWithSale($base, $sale);

        return min($base, $resellerPrice, $salePrice);
    }

    private function expiryTimestamp(string $value): int
    {
        if ($value === '' || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return 0;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? 0 : $timestamp;
    }

    private function notify(string $chatId, string $message): void
    {
        try {
            $this->telegram->sendMessage($chatId, $message, ['parse_mode' => 'HTML']);
        } catch (\Throwable $exception) {
            Log::warning('Automatic renewal notification failed.', ['chat_id' => $chatId, 'error' => $exception->getMessage()]);
        }
    }

    /** @return array{enabled: int, rows: Collection} */
    public function stats(): array
    {
        return [
            'enabled' => AutoRenewRule::query()->where('enabled', true)->where('state', 'active')->count(),
            'rows' => AutoRenewRule::query()->latest('updated_at')->limit(30)->get(),
        ];
    }
}
