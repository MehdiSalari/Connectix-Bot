<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Models\User;
use App\Services\Features\AutoRenewService;
use App\Services\Telegram\TelegramService;
use App\Telegram\Contracts\UpdateHandler;
use App\Telegram\TelegramUpdate;

class AutoRenewHandler implements UpdateHandler
{
    private const PREFIX = 'arnew_';

    public function __construct(
        private readonly AutoRenewService $autoRenew,
        private readonly TelegramService $telegram,
    ) {}

    public function supports(TelegramUpdate $update, User $user): bool
    {
        return str_starts_with((string) $update->callbackData(), self::PREFIX);
    }

    public function handle(TelegramUpdate $update, User $user): void
    {
        $clientId = substr((string) $update->callbackData(), strlen(self::PREFIX));
        if ($clientId === '' || strlen($clientId) > 100) {
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), 'شناسه اکانت معتبر نیست.');

            return;
        }

        try {
            $result = $this->autoRenew->toggle((string) $user->chat_id, $clientId);
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), $result['message'], true);
        } catch (\DomainException $exception) {
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), $exception->getMessage(), true);
        }
    }
}
