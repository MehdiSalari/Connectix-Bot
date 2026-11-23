<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Models\Bundle;
use App\Models\Client;
use App\Models\User;
use App\Services\Panels\BundleService;
use App\Services\Panels\Drivers\PanelDriverException;
use App\Services\Telegram\TelegramService;
use App\Services\User\UserStateService;
use App\Telegram\Contracts\UpdateHandler;
use App\Telegram\TelegramUpdate;

/** Handles the next text message after an owner asks to change a Bundle slug. */
class BundleSlugHandler implements UpdateHandler
{
    public function __construct(
        private readonly BundleService $bundles,
        private readonly TelegramService $telegram,
        private readonly UserStateService $state,
    ) {}

    public function supports(TelegramUpdate $update, User $user): bool
    {
        return $update->text() !== null
            && ($this->state->get($user)['action'] ?? null) === 'bundle_slug';
    }

    public function handle(TelegramUpdate $update, User $user): void
    {
        $state = $this->state->get($user) ?? [];
        $clientId = (string) ($state['client_id'] ?? '');
        $bundleId = BundleService::bundleIdOf($clientId);
        $client = $clientId !== ''
            ? Client::query()->whereKey($clientId)->where('chat_id', (string) $user->chat_id)->first()
            : null;
        $bundle = $bundleId !== null
            ? Bundle::query()->whereKey($bundleId)->where('chat_id', (string) $user->chat_id)->first()
            : null;

        if ($client === null || $bundle === null) {
            $this->state->clear($user);
            $this->telegram->sendMessage((string) $user->chat_id, '⛔ این سرویس دیگر به حساب شما متصل نیست؛ عملیات تغییر آدرس لغو شد.');

            return;
        }

        try {
            $result = $this->bundles->setSlug($clientId, (string) $update->text());
        } catch (PanelDriverException $exception) {
            if ($exception->ambiguous || in_array($exception->getCode(), [404, 429], true)) {
                $this->state->clear($user);
            }

            $this->telegram->sendMessage((string) $user->chat_id, $exception->getMessage());

            return;
        }

        $this->state->clear($user);
        $text = "✅ آدرس لینک اشتراک تغییر کرد:\n<code>".e((string) $result['url']).'</code>';
        if (($result['rotated'] ?? 0) > 0) {
            $text .= "\n🔄 لینک مستقیم ".(int) $result['rotated'].' پنل نیز چرخانده شد.';
        }
        if (($result['unsupported'] ?? 0) > 0) {
            $text .= "\nℹ️ چرخش لینک مستقیم در ".(int) $result['unsupported'].' پنل پشتیبانی نمی‌شود.';
        }
        $text .= "\n\n⚠️ لینک‌های قبلی دیگر کار نمی‌کنند؛ لینک جدید را در برنامه جایگزین کنید.";

        $this->telegram->sendMessage((string) $user->chat_id, $text, ['parse_mode' => 'HTML']);
    }
}
