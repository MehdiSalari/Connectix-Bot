<?php

declare(strict_types=1);

namespace App\Http\Controllers\Telegram;

use App\Models\HandledUpdate;
use App\Services\AutoTick\AutoTickService;
use App\Services\Monitoring\FloodGuard;
use App\Services\Panel\PanelSettingsService;
use App\Services\Telegram\TelegramGateway;
use App\Services\Telegram\TelegramService;
use App\Support\LogRedaction;
use App\Telegram\TelegramUpdate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Telegram webhook entry point.
 *
 * Replaces bot.php. The controller only decodes the request and hands it to the
 * gateway; every decision lives in services and actions. Failed handler runs
 * are recorded and returned as retryable HTTP errors.
 */
class TelegramWebhookController extends Controller
{
    public function __construct(
        private readonly TelegramGateway $gateway,
        private readonly FloodGuard $floodGuard,
        private readonly PanelSettingsService $panelSettings,
        private readonly TelegramService $telegram,
        private readonly AutoTickService $autoTick,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        // Never hold Telegram's response open for maintenance work. The
        // service refuses registration unless FPM/LiteSpeed can flush first.
        $this->autoTick->registerForWebhook();
        $payload = $request->json()->all();

        if (! is_array($payload) || $payload === []) {
            return $this->ok();
        }

        $update = TelegramUpdate::fromArray($payload);
        $updateId = $update->updateId();

        if ($updateId <= 0) {
            Log::warning('Telegram webhook received an update without a valid update_id.');

            return $this->ok();
        }

        if ($update->chatType() !== null && $update->chatType() !== 'private') {
            Log::notice('Telegram group update ignored; Connectix account operations are private-chat only.', [
                'update_id' => $updateId,
                'chat_type' => $update->chatType(),
            ]);

            return $this->ok();
        }

        // FloodGuard runs before the update ledger/handler, matching v8's
        // once-per-update check. Bot admins are explicitly exempt.
        $userId = (string) ($update->fromUserId() ?? '');
        if ($userId !== '') {
            $isAdmin = in_array($userId, $this->panelSettings->adminIds(), true);
            $verdict = $this->floodGuard->check($userId, $isAdmin);
            if ($verdict['blocked']) {
                try {
                    $wait = $verdict['wait'];
                    $message = "🚫 شما به دلیل اسپم محدود شده‌اید.\n⏳ {$wait} ثانیه دیگر صبر کنید.";
                    if ($update->isCallbackQuery() && $update->callbackId() !== null) {
                        $this->telegram->call('answerCallbackQuery', [
                            'callback_query_id' => $update->callbackId(),
                            'text' => $message,
                            'show_alert' => true,
                        ]);
                    } elseif ($verdict['notify'] && $update->chatId() !== null) {
                        $this->telegram->sendMessage($update->chatId(), $message);
                    }
                } catch (Throwable $e) {
                    Log::warning('Flood guard notification failed.', ['exception' => $e::class]);
                }

                return $this->ok();
            }
        }

        if (! $this->claim($updateId)) {
            return $this->ok();
        }

        try {
            $this->gateway->handle($update);
            HandledUpdate::markProcessed($updateId);
        } catch (Throwable $e) {
            try {
                HandledUpdate::markFailed($updateId, $e);
            } catch (Throwable $ledgerError) {
                Log::critical('Could not record a failed Telegram update for retry.', [
                    'update_id' => $updateId,
                    'exception' => $ledgerError::class,
                ]);
            }

            Log::error('Telegram update handling failed.', [
                'update_id' => $updateId,
                'chat_id' => $update->chatId(),
                'exception' => $e::class,
                'error' => LogRedaction::mask($e->getMessage()),
            ]);

            return response()->json(['ok' => false], 500);
        }

        return $this->ok();
    }

    /**
     * Record the update id and report whether it is new.
     *
     * A ledger that cannot be written is logged and then ignored, because the
     * alternative - refusing every update - takes the whole bot offline. The
     * only consequence is that a Telegram retry is processed a second time,
     * which is the behaviour legacy had anyway.
     */
    private function claim(int $updateId): bool
    {
        try {
            return HandledUpdate::claim($updateId);
        } catch (Throwable $e) {
            Log::error('Could not record the Telegram update id; deduplication is off.', [
                'update_id' => $updateId,
                'exception' => $e::class,
                'error' => LogRedaction::mask($e->getMessage()),
            ]);

            return true;
        }
    }

    private function ok(): JsonResponse
    {
        return response()->json(['ok' => true]);
    }
}
