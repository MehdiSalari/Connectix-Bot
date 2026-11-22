<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Models\Client;
use App\Models\User;
use App\Services\Features\ExtraTrafficService;
use App\Services\Telegram\TelegramService;
use App\Services\Wallet\WalletService;
use App\Telegram\Contracts\UpdateHandler;
use App\Telegram\TelegramUpdate;

/** Bot UI and ownership checks for extra traffic purchases. */
class ExtraTrafficHandler implements UpdateHandler
{
    public function __construct(
        private readonly TelegramService $telegram,
        private readonly ExtraTrafficService $extraTraffic,
        private readonly WalletService $wallets,
    ) {}

    public function supports(TelegramUpdate $update, User $user): bool
    {
        $data = $update->callbackData();

        return $data !== null && (str_starts_with($data, 'xtra_')
            || str_starts_with($data, 'xtrab_')
            || str_starts_with($data, 'xtrok_'));
    }

    public function handle(TelegramUpdate $update, User $user): void
    {
        $data = (string) $update->callbackData();
        $prefix = match (true) {
            str_starts_with($data, 'xtra_') => 'xtra_',
            str_starts_with($data, 'xtrab_') => 'xtrab_',
            default => 'xtrok_',
        };
        $payload = substr($data, strlen($prefix));
        [$clientId, $index] = $this->split($payload, $prefix === 'xtra_');

        $client = Client::query()->whereKey($clientId)->first();
        if ($client === null || (string) $client->chat_id !== (string) $user->chat_id) {
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), 'این اکانت به حساب تلگرام شما متصل نیست.');

            return;
        }

        if ($prefix === 'xtra_') {
            $this->menu($update, $user, $clientId);

            return;
        }

        $packs = $this->extraTraffic->packs();
        if (! $this->extraTraffic->offered($clientId) || ! isset($packs[$index])) {
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), 'این بسته دیگر در دسترس نیست.');

            return;
        }

        if ($prefix === 'xtrab_') {
            $pack = $packs[$index];
            $gb = rtrim(rtrim(number_format($pack['gb'], 2, '.', ''), '0'), '.');
            $this->render($update, $user, "📦 <b>تأیید خرید حجم اضافه</b>\n\nحجم: <b>{$gb} گیگابایت</b>\nمبلغ: <b>".number_format($pack['price'])." تومان</b>\n\nموجودی کیف پول: <b>".number_format($this->wallets->balance($user->chat_id)).' تومان</b>', [
                [['text' => '✅ تأیید و پرداخت', 'callback_data' => "xtrok_{$clientId}:{$index}"]],
                [['text' => '↪️ بازگشت', 'callback_data' => 'xtra_'.$clientId]],
            ]);

            return;
        }

        // Telegram update IDs are unique per callback delivery. Message IDs
        // are not: reusing them would block a customer's later purchase from
        // the same edited account-menu message.
        $callbackIdentity = (string) ($update->updateId() ?? $update->callbackId() ?? '');
        if ($callbackIdentity === '') {
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), 'شناسه درخواست معتبر نیست؛ دوباره از منوی اکانت اقدام کنید.');

            return;
        }
        $requestKey = hash('sha256', implode('|', [(string) $user->chat_id, $clientId, $callbackIdentity, (string) $index]));
        try {
            $result = $this->extraTraffic->purchase((string) $user->chat_id, $clientId, $index, $requestKey);
            $order = $result['order'];
            $text = match ($result['status']) {
                'applied' => '✅ <b>'.$result['message']."</b>\n\nحجم: {$order->gb} گیگابایت\nمبلغ: ".number_format((int) $order->price).' تومان',
                'refunded' => '❌ '.$result['message'],
                'manual_review' => '⚠️ '.$result['message'].' شناسه سفارش: #'.$order->id,
                default => '⏳ '.$result['message'].' شناسه سفارش: #'.$order->id,
            };
            $this->render($update, $user, $text, [[['text' => '↪️ بازگشت به اکانت', 'callback_data' => 'showClient_'.$clientId]]]);
        } catch (\Throwable $exception) {
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), $exception->getMessage());
        }
    }

    private function menu(TelegramUpdate $update, User $user, string $clientId): void
    {
        if (! $this->extraTraffic->offered($clientId)) {
            $this->telegram->answerCallbackQueryQuietly($update->callbackId(), 'خرید حجم اضافه برای این اکانت در دسترس نیست.');

            return;
        }

        $rows = [];
        foreach ($this->extraTraffic->packs() as $index => $pack) {
            $gb = rtrim(rtrim(number_format($pack['gb'], 2, '.', ''), '0'), '.');
            $rows[] = [['text' => "📦 {$gb} گیگ — ".number_format($pack['price']).' تومان', 'callback_data' => "xtrab_{$clientId}:{$index}"]];
        }
        $rows[] = [['text' => '↪️ بازگشت', 'callback_data' => 'showClient_'.$clientId]];
        $text = "📦 <b>خرید حجم اضافه</b>\n\nحجم انتخابی به حجم فعلی اکانت اضافه می‌شود و از کیف پول پرداخت خواهد شد.\n\nموجودی کیف پول: <b>".number_format($this->wallets->balance($user->chat_id)).' تومان</b>';
        $this->render($update, $user, $text, $rows);
    }

    /** @return array{0: string, 1: int} */
    private function split(string $payload, bool $menu): array
    {
        if ($menu) {
            return [$payload, -1];
        }
        $position = strrpos($payload, ':');

        return $position === false ? [$payload, -1] : [substr($payload, 0, $position), (int) substr($payload, $position + 1)];
    }

    /** @param array<int, array<int, array{text: string, callback_data: string}>> $rows */
    private function render(TelegramUpdate $update, User $user, string $text, array $rows): void
    {
        $markup = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $messageId = $update->callbackMessageId();
        if ($messageId !== null) {
            $this->telegram->editMessageText((string) $user->chat_id, $messageId, $text, [
                'parse_mode' => 'HTML', 'reply_markup' => $markup,
            ]);

            return;
        }
        $this->telegram->sendMessage((string) $user->chat_id, $text, ['parse_mode' => 'HTML', 'reply_markup' => $markup]);
    }
}
