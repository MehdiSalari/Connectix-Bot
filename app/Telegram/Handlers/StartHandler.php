<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Models\GatewayOrder;
use App\Models\User;
use App\Services\Features\GiftService;
use App\Services\Features\StartEmojiAdminService;
use App\Services\Features\WelcomeGiftService;
use App\Services\Gateways\OnlineGatewayService;
use App\Services\Telegram\KeyboardFactory;
use App\Services\Telegram\LegacyKeyboardService;
use App\Services\Telegram\MessageFactory;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Telegram\Contracts\UpdateHandler;
use App\Telegram\TelegramUpdate;

/**
 * `/start`: the welcome message and the home keyboard.
 *
 * Port of the `/start` branch of the legacy `bot.php` switch, which sent the
 * panel's welcome text with `keyboard('main_menu')`. A `/start` sent as a
 * callback (Telegram keeps the button on a private chat) is treated the same,
 * as legacy did by matching the text.
 *
 * The state is cleared first because legacy got here through `userInfo()`,
 * which started with `actionStep('clear', ...)`.
 */
class StartHandler implements UpdateHandler
{
    public function __construct(
        private readonly TelegramService $telegram,
        private readonly MessageFactory $messages,
        private readonly KeyboardFactory $keyboards,
        private readonly UserStateService $state,
        private readonly OnlineGatewayService $gateways,
        private readonly GiftService $gifts,
        private readonly LegacyKeyboardService $legacyKeyboard,
    ) {}

    public function supports(TelegramUpdate $update, User $user): bool
    {
        if ($update->isCallbackQuery()) {
            return $update->callbackData() === '/start';
        }

        $text = trim((string) $update->text());

        return $text === '/start'
            || LegacyKeyboardService::isRestart($text)
            || preg_match('/^\/start(?:@[A-Za-z0-9_]+)?\s+gwpaid-[a-f0-9]{32}$/i', $text) === 1
            || preg_match('/^\/start(?:@[A-Za-z0-9_]+)?\s+gift-[A-Z0-9-]{8,24}$/i', $text) === 1;
    }

    public function handle(TelegramUpdate $update, User $user): void
    {
        $chatId = (string) $user->chat_id;

        $this->state->tryClear($user);

        if (preg_match('/^\/start(?:@[A-Za-z0-9_]+)?\s+gift-([A-Z0-9-]{8,24})$/i', trim((string) $update->text()), $matches) === 1) {
            $screen = $this->gifts->handleDeepLink($user, $matches[1]);
            $this->telegram->sendMessage($chatId, $screen['text'], [
                'parse_mode' => 'HTML',
                'reply_markup' => $screen['reply_markup'],
            ]);
            $this->legacyKeyboard->install($chatId);

            return;
        }

        if (preg_match('/^\/start(?:@[A-Za-z0-9_]+)?\s+gwpaid-([a-f0-9]{32})$/i', trim((string) $update->text()), $matches) === 1) {
            $order = GatewayOrder::query()
                ->where('token', strtolower($matches[1]))
                ->where('gateway', 'tetrapay')
                ->first();

            if ($order === null || (string) $order->chat_id !== $chatId) {
                $this->telegram->sendMessage($chatId, '⛔ لینک بازگشت پرداخت معتبر نیست یا متعلق به شما نیست.');
                $this->legacyKeyboard->install($chatId);

                return;
            }

            $result = $this->gateways->verifyAndFinalize((int) $order->id);
            $rows = $result['status'] === 'PENDING'
                ? [
                    [['text' => '💳 | رفتن به صفحه پرداخت', 'url' => (string) $order->pay_url]],
                    [['text' => '🔄 | بررسی دوباره', 'callback_data' => 'gw_chk:'.$order->id]],
                    [['text' => '❌ | انصراف', 'callback_data' => 'gw_cancel:'.$order->id]],
                ]
                : [[['text' => '🏡 | خانه', 'callback_data' => 'main_menu']]];

            $this->telegram->sendMessage($chatId, $result['message'], [
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE),
            ]);
            $this->legacyKeyboard->install($chatId);

            return;
        }

        // On /start only: send emoji message before welcome if enabled
        $emojiConfig = StartEmojiAdminService::get();
        if ($emojiConfig['enabled']) {
            try {
                $text = StartEmojiAdminService::render($emojiConfig);
                $this->telegram->sendMessage($chatId, $text, [
                    'parse_mode' => 'HTML',
                ]);
            } catch (\Throwable $e) {
                // Ignore emoji send failures; fall back to plain char if needed
                if ($emojiConfig['custom_emoji_id'] !== '') {
                    try {
                        $this->telegram->sendMessage($chatId, $emojiConfig['emoji_char']);
                    } catch (\Throwable $ex) {
                        // ignore
                    }
                }
            }
        }

        // Grant welcome gift if eligible
        try {
            WelcomeGiftService::grantIfEligible($chatId);
        } catch (\Throwable $e) {
            // Do not block start flow
        }

        $this->telegram->sendMessage($chatId, $this->messages->make('welcome_message'), [
            'reply_markup' => json_encode([
                'inline_keyboard' => $this->keyboards->mainMenu($chatId),
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $this->legacyKeyboard->install($chatId);
    }
}
