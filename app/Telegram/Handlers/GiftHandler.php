<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Models\User;
use App\Services\Features\GiftService;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Telegram\Contracts\UpdateHandler;
use App\Telegram\TelegramUpdate;

class GiftHandler implements UpdateHandler
{
    public function __construct(
        private readonly GiftService $gifts,
        private readonly UserStateService $state,
        private readonly TelegramService $telegram,
    ) {}

    public function supports(TelegramUpdate $update, User $user): bool
    {
        $callback = (string) $update->callbackData();
        if ($callback === 'gift' || str_starts_with($callback, 'gift_')) {
            return true;
        }

        $action = $this->state->get($user)['action'] ?? null;

        return in_array($action, ['gift_code', 'gift_msg'], true) && $update->text() !== null;
    }

    public function handle(TelegramUpdate $update, User $user): void
    {
        if ($update->callbackData() !== null) {
            $data = (string) $update->callbackData();
            if ($data === 'gift_noop') {
                $this->telegram->answerCallbackQueryQuietly($update->callbackId());

                return;
            }
            $query = $data === 'gift' ? '' : substr($data, 5);
            $requestIdentity = (string) ($update->updateId() ?? $update->callbackId() ?? '');
            $requestKey = hash('sha256', (string) $user->chat_id.'|'.$requestIdentity);
            $screen = $this->gifts->callback($user, $query, $requestKey);
            $this->respond($update, $user, $screen);
            $this->telegram->answerCallbackQueryQuietly($update->callbackId());

            return;
        }

        $action = $this->state->get($user)['action'] ?? null;
        $screen = $action === 'gift_msg'
            ? $this->gifts->handleMessageInput($user, $update->text())
            : $this->gifts->handleCodeInput($user, $update->text());
        $this->telegram->sendMessage((string) $user->chat_id, $screen['text'], [
            'parse_mode' => 'HTML',
            'reply_markup' => $screen['reply_markup'],
        ]);
    }

    /** @param array{text: string, reply_markup: string} $screen */
    private function respond(TelegramUpdate $update, User $user, array $screen): void
    {
        $params = ['parse_mode' => 'HTML', 'reply_markup' => $screen['reply_markup']];
        $messageId = $update->callbackMessageId();
        if ($messageId !== null) {
            try {
                $this->telegram->editMessageText((string) $user->chat_id, $messageId, $screen['text'], $params);

                return;
            } catch (\Throwable) {
                // A stale or unchanged callback message should not block the flow.
            }
        }
        $this->telegram->sendMessage((string) $user->chat_id, $screen['text'], $params);
    }
}
