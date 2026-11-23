<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Support\Facades\DB;

/** Replaces persistent reply keyboards left by the v8 bot with one restart button. */
class LegacyKeyboardService
{
    public const LABEL = 'شروع مجدد';

    public function __construct(private readonly TelegramService $telegram) {}

    public static function isRestart(mixed $text): bool
    {
        if (! is_string($text) || $text === '' || mb_strlen($text) > 40) {
            return false;
        }

        return preg_match('~^[\p{So}\p{Sk}\x{FE0F}\x{200D}\s]*شروع\s*مجدد[\s\p{So}\x{FE0F}]*$~u', $text) === 1;
    }

    /** @return array<string, mixed> */
    public static function keyboard(): array
    {
        return [
            'keyboard' => [[['text' => self::LABEL, 'style' => 'success']]],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    /** Fail closed on DB errors so an unavailable state table never spams users. */
    public function isMigrated(string $chatId): bool
    {
        try {
            return DB::table('reply_kb_state')->where('chat_id', $chatId)->exists();
        } catch (\Throwable) {
            return true;
        }
    }

    public function install(string $chatId, string $text = '', bool $force = false): bool
    {
        if (! $force && $this->isMigrated($chatId)) {
            return false;
        }

        try {
            $response = $this->telegram->sendMessage(
                $chatId,
                $text !== '' ? $text : '👇 از این به بعد با دکمهٔ سبزِ «'.self::LABEL.'» پایین صفحه، هر وقت خواستید به منوی اصلی برگردید.',
                ['reply_markup' => self::keyboard()],
            );
        } catch (\Throwable) {
            return false;
        }

        if (($response['ok'] ?? false) !== true) {
            return false;
        }

        try {
            DB::table('reply_kb_state')->updateOrInsert(
                ['chat_id' => $chatId],
                ['done_at' => now()],
            );
        } catch (\Throwable) {
            // Telegram already received the keyboard; do not turn that into a bot failure.
        }

        return true;
    }
}
