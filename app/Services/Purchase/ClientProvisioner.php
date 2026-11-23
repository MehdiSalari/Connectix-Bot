<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Exceptions\ConnectixApiException;
use App\Exceptions\TelegramApiException;
use App\Models\Client;
use App\Models\Payment;
use App\Models\User;
use App\Services\Connectix\ConnectixService;
use App\Services\Features\PostConfigService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Payment\PaymentService;
use App\Services\Plan\PlanService;
use App\Services\Shop\LoyaltyBotService;
use App\Services\Telegram\SubscriptionQrDeliveryService;
use App\Services\Telegram\TelegramService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turning a paid order into a working Connectix account.
 *
 * Port of the `accept` branch of `paycheck()`: create the client when the order
 * is for a new account, add the plan when it renews an existing one, store the
 * credentials locally, replace the 'new' placeholder with the real client id,
 * and tell the buyer.
 *
 * Both payment routes need this, so it lives here rather than inside either
 * flow: the wallet route completes immediately, the card route completes when
 * an admin accepts the receipt.
 *
 * The buyer is told about the account only after the panel work and the local
 * writes have both succeeded, so a message never promises an account that does
 * not exist.
 */
class ClientProvisioner
{
    public function __construct(
        private readonly ConnectixService $connectix,
        private readonly PlanService $plans,
        private readonly PaymentService $payments,
        private readonly TelegramService $telegram,
        private readonly PanelSettingsService $settings,
        private readonly CustomPlanProvisioningService $customPlans,
        private readonly SubscriptionQrDeliveryService $qrDelivery,
        private readonly PostConfigService $postConfig,
    ) {}

    /**
     * Provision whatever the order calls for, then notify the buyer.
     *
     * The result tells the caller which of the three things happened, so the
     * admin flow can answer with the right caption instead of guessing.
     */
    public function provision(Payment $payment): ProvisionResult
    {
        if ($this->payments->isDecided($payment)) {
            // Legacy answered a second approval with the current status and
            // changed nothing, which is what makes a double press harmless.
            return ProvisionResult::alreadyDecided($payment);
        }

        if ($payment->needsProvisioningReview()) {
            return ProvisionResult::needsReview($payment, (string) $payment->provisioning_error);
        }

        $user = $this->payments->buyer($payment);

        if ($user === null) {
            return ProvisionResult::failed($payment, 'The buyer is unknown.');
        }

        $claim = $this->payments->claimProvisioning((int) $payment->id);

        if ($claim['status'] === 'already_decided') {
            return ProvisionResult::alreadyDecided($payment);
        }
        if ($claim['status'] === 'in_progress') {
            return ProvisionResult::inProgress($payment);
        }
        if ($claim['status'] === 'manual_review') {
            $payment->refresh();

            if ($claim['notify_review'] ?? false) {
                $this->notifyReview($payment);
            }

            return ProvisionResult::needsReview($payment, (string) $payment->provisioning_error);
        }
        if ($claim['status'] !== 'claimed') {
            return ProvisionResult::failed($payment, 'The provisioning claim could not be acquired.');
        }

        $payment->refresh();
        $stage = (string) $claim['stage'];
        $isNewAccount = (bool) $claim['is_new_account'];
        $plan = null;

        if (in_array($stage, [Payment::PROVISIONING_STAGE_CREATING, Payment::PROVISIONING_STAGE_ADDING_PLAN], true)) {
            try {
                if ($payment->custom_gb !== null && $payment->custom_days !== null) {
                    $resolved = $this->customPlans->resolve($payment);
                    if ($resolved['status'] === 'manual') {
                        $reason = (string) $resolved['reason'];
                        if (! $this->payments->queueManualDelivery((int) $payment->id, $reason)) {
                            return $this->resultAfterLostTransition($payment->fresh(), $reason);
                        }
                        $payment->refresh();
                        $this->awardLoyalty($payment, $isNewAccount);
                        $this->notifyManualDelivery($payment, $reason);

                        return ProvisionResult::manualDelivery($payment, $reason);
                    }
                    if ($resolved['status'] === 'manual_review') {
                        $reason = (string) $resolved['reason'];
                        $this->payments->failProvisioning((int) $payment->id, $reason, ambiguous: true);
                        $payment->refresh();
                        $this->notifyReview($payment);

                        return ProvisionResult::needsReview($payment, $reason);
                    }
                    if ($resolved['status'] === 'in_progress') {
                        $reason = (string) $resolved['reason'];
                        $this->payments->failProvisioning((int) $payment->id, $reason, ambiguous: false);
                        $payment->refresh();

                        return ProvisionResult::inProgress($payment);
                    }
                    $plan = $resolved['plan'];
                } else {
                    $plan = $this->plans->findByIdForExistingOrder((string) $payment->plan_id);
                }
            } catch (\Throwable $e) {
                $updated = $this->payments->failProvisioning((int) $payment->id, $e->getMessage(), ambiguous: false);
                $payment->refresh();

                if (! $updated) {
                    return $this->resultAfterLostTransition($payment, $e->getMessage());
                }

                return ProvisionResult::failed($payment, $e->getMessage());
            }

            if ($plan === null) {
                $reason = 'The plan is no longer offered.';
                $updated = $this->payments->failProvisioning((int) $payment->id, $reason, ambiguous: false);
                $payment->refresh();

                if (! $updated) {
                    return $this->resultAfterLostTransition($payment, $reason);
                }

                $this->notifyFailure($payment);

                return ProvisionResult::failed($payment, $reason);
            }
        }

        try {
            if ($stage === Payment::PROVISIONING_STAGE_CREATING) {
                try {
                    $response = $this->connectix->createClient(
                        name: $user->name,
                        chatId: $user->chat_id,
                        telegramUsername: $user->telegram_id,
                        planId: (string) $plan['id'],
                        originPanelId: isset($plan['_panel_id']) ? (int) $plan['_panel_id'] : null,
                        planTitle: (string) ($plan['title'] ?? ''),
                        pinOriginSeller: ! empty($plan['_pin_seller']),
                        paymentId: (int) $payment->id,
                    );
                } catch (\Throwable $e) {
                    return $this->handleWriteFailure($payment, $e);
                }

                $clientId = trim((string) ($response['client_id'] ?? ''));

                if ($clientId === '') {
                    return $this->markManualReview($payment, 'Seller API accepted the create request but returned no client id.');
                }

                if (! $this->payments->recordClientCreated((int) $payment->id, $clientId)) {
                    return $this->markManualReview($payment, 'The client was created but its id could not be durably attached to the payment.');
                }

                $payment->forceFill(['client_id' => $clientId])->syncOriginal();
                $stage = Payment::PROVISIONING_STAGE_CLIENT_CREATED;
            } elseif ($stage === Payment::PROVISIONING_STAGE_ADDING_PLAN) {
                try {
                    $this->connectix->addPlanToClient(
                        (string) $payment->client_id,
                        (string) $plan['id'],
                        isset($plan['_panel_id']) ? (int) $plan['_panel_id'] : null,
                        (string) ($plan['title'] ?? ''),
                    );
                } catch (\Throwable $e) {
                    return $this->handleWriteFailure($payment, $e);
                }

                if (! $this->payments->recordPlanAdded((int) $payment->id)) {
                    return $this->markManualReview($payment, 'The plan was added but the successful write could not be durably recorded.');
                }

                $stage = Payment::PROVISIONING_STAGE_PLAN_ADDED;
            }

            // From these stages onward only reads/local writes are allowed.
            // A retry can safely resume without creating another account or
            // adding the same plan a second time.
            $clientId = (string) $payment->client_id;
            $client = $this->connectix->getClientData($clientId);

            if ($client === null) {
                throw new \RuntimeException('Seller API did not return the client after the confirmed write.');
            }

            if ($stage === Payment::PROVISIONING_STAGE_CLIENT_CREATED) {
                $this->storeClient($clientId, $user, $client);
            } elseif (isset($client['count_of_devices'])) {
                Client::query()
                    ->whereKey($clientId)
                    ->update(['count_of_devices' => (int) $client['count_of_devices']]);
            }

            if (! $this->payments->completeProvisioning((int) $payment->id)) {
                throw new \RuntimeException('The account is ready but the payment could not be marked completed.');
            }

            $payment->refresh();
            $this->awardLoyalty($payment, $isNewAccount);
            try {
                $this->notifySuccess($payment, $user, $client, $isNewAccount);
            } catch (\Throwable $notificationError) {
                // Provisioning is already committed. Rendering a fallback plan
                // label or delivering the message must never turn that success
                // into a retryable failure (or tell the buyer it failed).
                Log::warning('The account was provisioned but its success notification could not be prepared.', [
                    'payment_id' => $payment->id,
                    'error' => $notificationError->getMessage(),
                ]);
            }

            return ProvisionResult::provisioned($payment, $user, $client);
        } catch (\Throwable $e) {
            Log::error('Provisioning could not finish after the external write was confirmed.', [
                'payment_id' => $payment->id,
                'client_id' => $payment->client_id,
                'stage' => $stage,
                'error' => $e->getMessage(),
            ]);

            $updated = $this->payments->failProvisioning((int) $payment->id, $e->getMessage(), ambiguous: false);
            $payment->refresh();

            if (! $updated) {
                return $this->resultAfterLostTransition($payment, $e->getMessage());
            }

            $this->notifyFailure($payment);

            return ProvisionResult::failed($payment, $e->getMessage());
        }
    }

    private function notifyManualDelivery(Payment $payment, string $reason): void
    {
        $this->send((string) $payment->chat_id, "✅ پرداخت سفارش شما تأیید شد.\n"
            ."شماره سفارش: <code>{$payment->order_number}</code>\n\n"
            .'این پلن نیازمند ساخت و تحویل دستی است. پس از آماده‌شدن اطلاعات، برای شما ارسال خواهد شد.');

        $message = "📦 سفارش پلن سفارشی در صف تحویل دستی قرار گرفت.\n"
            ."سفارش: <code>{$payment->order_number}</code>\n"
            .'پرداخت: <code>'.(int) $payment->id."</code>\n"
            .'علت: '.e($reason);
        foreach ($this->settings->adminIds() as $adminId) {
            try {
                $this->telegram->sendMessage((string) $adminId, $message, [
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [[[
                            'text' => '📤 | تحویل اطلاعات اکانت',
                            'callback_data' => 'customplan_take:'.(int) $payment->id,
                        ]]],
                    ], JSON_UNESCAPED_UNICODE),
                ]);
            } catch (TelegramApiException $exception) {
                Log::warning('Could not notify an administrator about manual custom-plan delivery.', [
                    'payment_id' => $payment->id,
                    'admin_id' => $adminId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    private function awardLoyalty(Payment $payment, bool $isNewAccount): void
    {
        try {
            LoyaltyBotService::earnPoints((int) $payment->id, $isNewAccount);
        } catch (\Throwable $exception) {
            // Loyalty is an after-commit side effect and must never turn a
            // successfully provisioned account into a retryable order.
            Log::warning('Payment was accepted but loyalty points could not be awarded.', [
                'payment_id' => $payment->id,
                'exception' => class_basename($exception),
            ]);
        }
    }

    private function handleWriteFailure(Payment $payment, \Throwable $exception): ProvisionResult
    {
        $ambiguous = ! $this->isDefiniteRejection($exception);
        $reason = $exception->getMessage();

        $updated = $this->payments->failProvisioning((int) $payment->id, $reason, $ambiguous);
        $payment->refresh();

        if (! $updated) {
            return $this->resultAfterLostTransition($payment, $reason);
        }

        Log::error($ambiguous
            ? 'External panel write outcome is ambiguous; automatic retry has been disabled.'
            : 'External panel rejected a provisioning write; a safe retry remains possible.', [
                'payment_id' => $payment->id,
                'stage' => $payment->provisioning_stage,
                'http_status' => $exception instanceof ConnectixApiException
                    ? $exception->statusCode()
                    : ($exception instanceof PanelDriverException ? $exception->getCode() : null),
                'error' => $reason,
            ]);

        if ($ambiguous) {
            $this->notifyReview($payment);

            return ProvisionResult::needsReview($payment, $reason);
        }

        $this->notifyFailure($payment);

        return ProvisionResult::failed($payment, $reason);
    }

    private function markManualReview(Payment $payment, string $reason): ProvisionResult
    {
        $updated = $this->payments->failProvisioning((int) $payment->id, $reason, ambiguous: true);
        $payment->refresh();

        if (! $updated) {
            return $this->resultAfterLostTransition($payment, $reason);
        }

        Log::critical('Provisioning stopped for manual review after an ambiguous external write.', [
            'payment_id' => $payment->id,
            'client_id' => $payment->client_id,
            'stage' => $payment->provisioning_stage,
        ]);
        $this->notifyReview($payment);

        return ProvisionResult::needsReview($payment, $reason);
    }

    private function resultAfterLostTransition(Payment $payment, string $reason): ProvisionResult
    {
        if ($payment->is_paid->isDecided()) {
            return ProvisionResult::alreadyDecided($payment);
        }

        if ($payment->needsProvisioningReview()) {
            return ProvisionResult::needsReview($payment, (string) $payment->provisioning_error);
        }

        return ProvisionResult::failed($payment, $reason);
    }

    private function isDefiniteRejection(\Throwable $exception): bool
    {
        if ($exception instanceof PanelDriverException) {
            return ! $exception->ambiguous;
        }

        if (! $exception instanceof ConnectixApiException) {
            return false;
        }

        $status = $exception->statusCode();

        // A configuration/preflight exception has neither an HTTP status nor
        // a transport cause, which means no write was sent. Transport errors
        // retain their ConnectionException as the previous exception and are
        // deliberately treated as ambiguous.
        if ($status === null) {
            return $exception->isProvenNotSent() || $exception->getPrevious() === null;
        }

        return $status !== null
            && $status >= 400
            && $status < 500
            && ! in_array($status, [408, 409, 425], true);
    }

    /**
     * Write the provisioned client into the local `clients` table.
     *
     * @param  array<string, mixed>  $client
     */
    private function storeClient(string $clientId, User $user, array $client): void
    {
        DB::transaction(function () use ($clientId, $user, $client): void {
            Client::query()->updateOrCreate(
                ['id' => $clientId],
                [
                    'count_of_devices' => (int) ($client['count_of_devices'] ?? 0),
                    'username' => (string) ($client['username'] ?? ''),
                    'password' => (string) ($client['password'] ?? ''),
                    'chat_id' => (string) $user->chat_id,
                    'user_id' => $user->id,
                    'created_at' => now(),
                ],
            );
        });
    }

    // -----------------------------------------------------------------
    // Messages
    // -----------------------------------------------------------------

    /**
     * Tell the buyer the account is ready.
     *
     * Port of the two `paycheck()` success messages, including the order
     * number line that only a renewal carries.
     *
     * @param  array<string, mixed>  $client
     */
    private function notifySuccess(Payment $payment, User $user, array $client, bool $isNewAccount): void
    {
        $username = (string) ($client['username'] ?? '');
        $password = (string) ($client['password'] ?? '');
        $planName = $this->currentPlanName($client, $payment);

        if ($isNewAccount) {
            $sublink = (string) ($client['subscription_link'] ?? '');

            $body = "\n\n👤 نام کاربری: <code>{$username}</code>\n🔑 رمز عبور: <code>{$password}</code>\n📦 پلن:\n{$planName}\n";

            if ($sublink !== '') {
                $body .= "\n🔗 لینک سابسکریبشن: <code>{$sublink}</code>";
            }

            $text = 'اکانت شما با موفقیت ایجاد شد.'.$body;
        } else {
            $body = "\n\n👤 نام کاربری: <code>{$username}</code>\n📦 پلن:\n {$planName}";
            $text = "اکانت شما با موفقیت تمدید شد.\n\n🛍 شماره سفارش: <code>{$payment->order_number}</code>\n".$body;
        }

        $this->send((string) $user->chat_id, $text);

        if ($isNewAccount && isset($client['subscription_link'])) {
            $this->qrDelivery->send((string) $user->chat_id, (string) $client['subscription_link']);
        }

        $this->postConfig->send((string) $user->chat_id, $isNewAccount ? 'buy' : 'renew', [
            'username' => $username,
        ]);
    }

    /**
     * Tell the buyer that provisioning failed.
     *
     * Legacy logged the panel error and stopped, which left the user with a
     * debit and no explanation. A message is sent instead, because the money
     * has already been taken and silence reads as a bug.
     */
    private function notifyFailure(Payment $payment): void
    {
        $text = "❌ ساخت اکانت شما با خطا مواجه شد.\n"
            ."شماره سفارش: <code>{$payment->order_number}</code>\n\n"
            .'مبلغ پرداختی شما نزد ما باقی می‌ماند و پس از بررسی، برای ساخت اکانت استفاده خواهد شد. '
            .'لطفاً برای پیگیری با پشتیبانی تماس بگیرید.';

        $this->send((string) $payment->chat_id, $text);
    }

    /** Tell the buyer that an ambiguous Seller API write is paused for review. */
    private function notifyReview(Payment $payment): void
    {
        $text = "⚠️ وضعیت سفارش شما نیازمند بررسی است.\n"
            ."شماره سفارش: <code>{$payment->order_number}</code>\n\n"
            .'پاسخ پنل مقصد پس از ارسال درخواست قطعی نبود؛ برای جلوگیری از ایجاد اکانت یا تمدید تکراری، تلاش خودکار متوقف شده است. '
            .'پشتیبانی وضعیت را بررسی می‌کند. لطفاً سفارش یا پرداخت را مجدداً ثبت نکنید.';

        $this->send((string) $payment->chat_id, $text);

        $adminText = "⚠️ سفارش <code>{$payment->order_number}</code> نیازمند بررسی دستی است.\n"
            .'شناسه پرداخت: <code>'.(int) $payment->id."</code>\n"
            .'شناسه مشتری: <code>'.htmlspecialchars((string) $payment->client_id, ENT_QUOTES, 'UTF-8')."</code>\n"
            .'مرحله: <code>'.htmlspecialchars((string) $payment->provisioning_stage, ENT_QUOTES, 'UTF-8')."</code>\n"
            .'جزئیات: '.htmlspecialchars((string) $payment->provisioning_error, ENT_QUOTES, 'UTF-8')."\n"
            .'برای جلوگیری از ایجاد/تمدید تکراری، درخواست خارجی را دوباره ارسال نکنید.';

        foreach ($this->settings->adminIds() as $adminId) {
            $this->send((string) $adminId, $adminText, withKeyboard: false);
        }
    }

    /**
     * Send an HTML message, swallowing a Telegram outage.
     *
     * The account exists by this point, so a failed notification must not turn
     * a completed purchase into a reported failure.
     */
    private function send(string $chatId, string $text, bool $withKeyboard = true): void
    {
        $keyboard = json_encode([
            'inline_keyboard' => [
                [['text' => '📦 | اکانت های من', 'callback_data' => 'accounts']],
                [['text' => '🏡 | خانه', 'callback_data' => 'main_menu']],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $options = ['parse_mode' => 'HTML'];
        if ($withKeyboard) {
            $options['reply_markup'] = $keyboard;
        }

        try {
            $this->telegram->sendMessage($chatId, $text, $options);
        } catch (TelegramApiException $e) {
            Log::warning('Could not deliver the account message to the buyer.', [
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The plan label shown to the buyer.
     *
     * Legacy read `plans[0]` off the client and parsed its name. The ordered
     * plan is used as a fallback, because a response without plans would
     * otherwise render a blank line.
     *
     * @param  array<string, mixed>  $client
     */
    private function currentPlanName(array $client, Payment $payment): string
    {
        $plans = $client['plans'] ?? [];

        if (is_array($plans) && isset($plans[0]['name'])) {
            return (string) ($this->plans->parsePlanTitle((string) $plans[0]['name'])['text'] ?? '');
        }

        $plan = $this->plans->findByIdForExistingOrder((string) $payment->plan_id);

        if ($plan !== null) {
            return (string) ($this->plans->parsePlanTitle((string) ($plan['title'] ?? ''))['text'] ?? '');
        }

        return (string) $payment->plan_id;
    }
}
