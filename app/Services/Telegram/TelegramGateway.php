<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Exceptions\TelegramApiException;
use App\Models\User;
use App\Services\Bot\EmojiAssignmentService;
use App\Services\Panel\PanelSettingsService;
use App\Services\User\UserService;
use App\Telegram\HandlerRegistry;
use App\Telegram\TelegramUpdate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Entry point for every incoming Telegram update.
 *
 * Replaces the ~600 line procedural bot.php. The gateway owns exactly four
 * concerns, in the same order legacy applied them:
 *
 *   1. the bot is switched on (unless the sender is an administrator, which is
 *      what legacy did at bot.php:81-83 - the switch mutes users, not the
 *      people who flip it),
 *   2. the user is a member of the required channel,
 *   3. the user row exists and is in sync,
 *   4. the first handler that claims the update runs.
 *
 * Everything else lives in a handler. All failures are contained here: a
 * webhook must always be acknowledged or Telegram retries it in a tight loop.
 */
class TelegramGateway
{
    public function __construct(
        private readonly TelegramService $telegram,
        private readonly UserService $users,
        private readonly ChannelMembershipService $channels,
        private readonly HandlerRegistry $handlers,
        private readonly PanelSettingsService $settings,
        private readonly AdminGuard $admins,
    ) {}

    public function handle(TelegramUpdate $update): void
    {
        $chatId = $update->chatId();

        if ($chatId === null) {
            // Nothing can be answered without a chat to answer in.
            return;
        }

        if (! $this->settings->flag('connectix_bot.active', 'bot_active', true)
            && ! $this->admins->isAdmin($update->fromUserId())) {
            $this->refuse($update, $chatId, 'ربات موقتاً غیرفعال است 💤');

            return;
        }

        if (! $this->passesChannelGate($update, $chatId)) {
            return;
        }

        $user = $this->users->sync(
            $chatId,
            $update->username(),
            $update->firstName(),
        );

        if ($user === null) {
            $this->refuse($update, $chatId, 'خطا در بارگذاری اطلاعات کاربر. لطفاً دوباره تلاش کنید.');

            return;
        }

        // Legacy bot.php consumed the primary administrator's next premium
        // emoji before normal handlers, then returned custom IDs when no
        // assignment was pending. Keep this scoped to configured bot admins.
        if ($this->admins->isAdmin($update->fromUserId())) {
            $emojiAssignments = app(EmojiAssignmentService::class);
            if ($update->isCallbackQuery() && $emojiAssignments->isPrimaryAdminChat($chatId) && $emojiAssignments->pending() !== null) {
                $emojiAssignments->cancel();
            } elseif ($update->message() !== null) {
                try {
                    if ($emojiAssignments->handleIncoming($chatId, $update->message())) {
                        return;
                    }
                } catch (Throwable $e) {
                    Log::warning('Telegram admin emoji assignment could not be handled.', [
                        'chat_id' => $chatId,
                        'exception' => $e::class,
                    ]);
                }
            }
        }

        $this->dispatch($update, $user);
    }

    /**
     * Run the first handler that claims the update.
     */
    private function dispatch(TelegramUpdate $update, User $user): void
    {
        $handler = $this->handlers->firstSupporting($update, $user);

        if ($handler === null) {
            // v8 replaced the old persistent keyboard when a user tapped an
            // obsolete reply button, then explained that the text was unknown.
            if ($update->text() !== null) {
                app(LegacyKeyboardService::class)->install((string) $user->chat_id,
                    '🔄 منوی پایین ربات به‌روز شد؛ از این پس فقط دکمهٔ سبزِ «'.LegacyKeyboardService::LABEL.'» را دارید.');
                $this->refuse($update, (string) $user->chat_id,
                    '⚠️ دستور یا دکمه انتخاب‌شده معتبر نیست. لطفاً برای استفاده از خدمات ربات دستور /start را ارسال کنید. 👇');
            }

            // A callback query with no handler is answered so the button stops spinning.
            $this->telegram->answerCallbackQueryQuietly(
                $update->callbackId(),
                'این گزینه منقضی شده است.',
            );

            return;
        }

        try {
            $handler->handle($update, $user);
        } catch (TelegramApiException $e) {
            // The handler already logged the API level detail; here we only add
            // the context needed to find the offending update.
            Log::error('Telegram handler failed while talking to the API.', [
                'handler' => $handler::class,
                'update_id' => $update->updateId(),
                'chat_id' => $update->chatId(),
                'error' => $e->getMessage(),
            ]);

            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), 'خطایی رخ داد. دوباره تلاش کنید.');
        } catch (Throwable $e) {
            Log::error('Telegram handler failed.', [
                'handler' => $handler::class,
                'update_id' => $update->updateId(),
                'chat_id' => $update->chatId(),
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), 'خطایی رخ داد. دوباره تلاش کنید.');

            $this->refuse($update, (string) $user->chat_id, 'خطایی رخ داد. لطفاً دوباره تلاش کنید.');
        }
    }

    /**
     * Enforce channel membership when the feature is enabled.
     */
    private function passesChannelGate(TelegramUpdate $update, string $chatId): bool
    {
        if (! $this->channels->isEnforced()) {
            return true;
        }

        $userId = $update->fromUserId();

        if ($userId === null) {
            return true;
        }

        if ($this->channels->hasJoined($chatId, $userId)) {
            return true;
        }

        // The user may be retrying after joining; never trust a cached "no".
        $this->channels->forget($userId);

        if ($this->channels->hasJoined($chatId, $userId)) {
            return true;
        }

        $this->refuse($update, $chatId, 'لطفا برای استفاده از ربات، عضو کانال اطلاع رسانی شوید. 🙏🏼', true);

        return false;
    }

    /**
     * Tell the user why nothing happened.
     *
     * @param  bool  $joinAction  Add the "join the channel" button.
     */
    private function refuse(TelegramUpdate $update, string $chatId, string $text, bool $joinAction = false): void
    {
        $params = [];

        if ($joinAction) {
            $channel = $this->settings->channelTelegram();

            $keyboard = [];

            if ($channel !== '') {
                $keyboard[] = [[
                    'text' => '🔗 | عضویت در کانال',
                    'url' => 'https://t.me/'.$channel,
                ]];
            }

            $keyboard[] = [[
                'text' => '✅ | بررسی عضویت',
                'callback_data' => 'main_menu',
            ]];

            $params['reply_markup'] = json_encode([
                'inline_keyboard' => $keyboard,
            ], JSON_UNESCAPED_UNICODE);
        }

        try {
            $this->telegram->sendMessage($chatId, $text, $params);
        } catch (TelegramApiException $e) {
            Log::warning('Could not deliver a refusal message to the user.', [
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
