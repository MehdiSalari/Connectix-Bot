<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Exceptions\TelegramApiException;
use App\Services\Bot\EmojiService;
use Illuminate\Support\Facades\DB;

/** Channel management and publishing, ported from the v8 ChannelPostService. */
class ChannelPostService
{
    private const CHANNELS_KEY = 'channel_post_channels';

    private const HISTORY_KEY = 'channel_post_history';

    public function __construct(
        private readonly TelegramService $telegram,
        private readonly GlassButtonsService $buttons,
    ) {}

    public static function normalizeChat(mixed $input): ?string
    {
        $value = trim((string) $input);
        if (preg_match('~^(?:https?://)?(?:t|telegram)\.me/([A-Za-z0-9_]{4,32})/?$~i', $value, $m)) {
            return '@'.$m[1];
        }
        if (preg_match('/^@[A-Za-z0-9_]{4,32}$/', $value) || preg_match('/^-?\d{5,20}$/', $value)) {
            return $value;
        }

        return null;
    }

    public function channels(): array
    {
        return $this->setting(self::CHANNELS_KEY, []);
    }

    public function history(): array
    {
        return $this->setting(self::HISTORY_KEY, []);
    }

    public function addChannel(string $chat, string $title): void
    {
        $channels = array_values(array_filter($this->channels(), fn ($item) => ($item['chat'] ?? null) !== $chat));
        $channels[] = ['chat' => $chat, 'title' => mb_substr($title !== '' ? $title : $chat, 0, 80)];
        $this->save(self::CHANNELS_KEY, array_slice($channels, -20));
    }

    public function removeChannel(string $chat): void
    {
        $this->save(self::CHANNELS_KEY, array_values(array_filter(
            $this->channels(), fn ($item) => ($item['chat'] ?? null) !== $chat
        )));
    }

    public function verify(string $chat): array
    {
        try {
            $info = $this->telegram->call('getChat', ['chat_id' => $chat])['result'] ?? [];
            $bot = $this->telegram->getMe();
            if (! is_array($bot) || empty($bot['id'])) {
                return ['ok' => false, 'title' => $info['title'] ?? '', 'msg' => 'اطلاعات ربات خوانده نشد.'];
            }
            $member = $this->telegram->call('getChatMember', [
                'chat_id' => $chat,
                'user_id' => $bot['id'],
            ])['result'] ?? [];
            $status = $member['status'] ?? '';
            if ($status === 'creator') {
                return ['ok' => true, 'title' => (string) ($info['title'] ?? $chat), 'msg' => 'ربات مالک/ادمین است.'];
            }
            if ($status !== 'administrator') {
                return ['ok' => false, 'title' => (string) ($info['title'] ?? $chat), 'msg' => 'ربات در این کانال ادمین نیست.'];
            }
            if (($info['type'] ?? '') === 'channel' && array_key_exists('can_post_messages', $member) && ! $member['can_post_messages']) {
                return ['ok' => false, 'title' => (string) ($info['title'] ?? $chat), 'msg' => 'ربات دسترسی ارسال پیام ندارد.'];
            }

            return ['ok' => true, 'title' => (string) ($info['title'] ?? $chat), 'msg' => 'ربات ادمین است و می‌تواند پست بگذارد.'];
        } catch (TelegramApiException $e) {
            return ['ok' => false, 'title' => '', 'msg' => 'کانال پیدا نشد یا ربات دسترسی ندارد: '.($e->description() ?? $e->getMessage())];
        }
    }

    public function post(array $options): array
    {
        $chat = self::normalizeChat($options['chat'] ?? '');
        if ($chat === null) {
            return ['ok' => false, 'msg' => 'آدرس کانال معتبر نیست.'];
        }
        $text = trim((string) ($options['text'] ?? ''));
        $text = EmojiService::renderText($text);
        $photoPath = $options['photo_path'] ?? null;
        $photoUrl = trim((string) ($options['photo_url'] ?? ''));
        $hasPhoto = (is_string($photoPath) && $photoPath !== '') || $photoUrl !== '';
        if ($text === '' && ! $hasPhoto) {
            return ['ok' => false, 'msg' => 'متن پست یا تصویر لازم است.'];
        }
        if ($hasPhoto && $this->visibleLength($text) > 1024) {
            return ['ok' => false, 'msg' => 'متن زیر تصویر حداکثر ۱۰۲۴ کاراکتر می‌تواند باشد.'];
        }
        if (! $hasPhoto && $this->visibleLength($text) > 4096) {
            return ['ok' => false, 'msg' => 'متن پست حداکثر ۴۰۹۶ کاراکتر می‌تواند باشد.'];
        }

        $params = [];
        if (! empty($options['silent'])) {
            $params['disable_notification'] = true;
        }
        if (! empty($options['protect'])) {
            $params['protect_content'] = true;
        }
        $rows = $this->buttons->normalizeRows($options['rows'] ?? []);
        if ($rows !== []) {
            $params['reply_markup'] = $this->buttons->markup($rows);
        }
        if ($hasPhoto) {
            if ($text !== '') {
                $params['caption'] = $text;
                $params['parse_mode'] = 'HTML';
            }
            if ($photoPath) {
                $response = $this->sendWithFallback('sendPhoto', $chat, $params, $rows, (string) $photoPath);
            } else {
                $response = $this->sendWithFallback('sendPhoto', $chat, ['photo' => $photoUrl] + $params, $rows);
            }
        } else {
            $params['text'] = $text;
            $params['parse_mode'] = 'HTML';
            if (! empty($options['no_preview'])) {
                $params['link_preview_options'] = ['is_disabled' => true];
            }
            unset($params['text']);
            $response = $this->sendWithFallback('sendMessage', $chat, ['text' => $text] + $params, $rows);
        }

        $message = $response['result'] ?? [];
        $messageId = isset($message['message_id']) ? (int) $message['message_id'] : null;
        $pinNote = '';
        if (! empty($options['pin']) && $messageId !== null) {
            try {
                $this->telegram->call('pinChatMessage', [
                    'chat_id' => $chat,
                    'message_id' => $messageId,
                    'disable_notification' => true,
                ]);
            } catch (TelegramApiException $e) {
                $pinNote = ' (پین نشد: '.($e->description() ?? '').')';
            }
        }
        $link = $this->messageLink($chat, $messageId);
        $this->remember($chat, $messageId, $link, $text);

        return ['ok' => true, 'msg' => 'پست در کانال ارسال شد.'.$pinNote, 'message_id' => $messageId, 'link' => $link];
    }

    public function preview(string $adminChatId, array $options): array
    {
        $options['chat'] = $adminChatId;
        $options['pin'] = false;

        return $this->post($options);
    }

    private function setting(string $key, array $default): array
    {
        $value = DB::table('panel_settings')->where('setting_key', $key)->value('setting_value');
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : $default;
    }

    /** Match v8's retry when Telegram rejects HTML entities or Bot API button styles. */
    private function sendWithFallback(string $method, string $chat, array $params, array $rows, ?string $photoPath = null): array
    {
        $send = function (array $payload) use ($method, $chat, $photoPath): array {
            return $photoPath !== null
                ? $this->telegram->sendPhotoFile($chat, $photoPath, $payload)
                : $this->telegram->call($method, ['chat_id' => $chat] + $payload);
        };
        try {
            return $send($params);
        } catch (TelegramApiException $e) {
            $description = strtolower((string) $e->description());
            if (str_contains($description, "can't parse entities")) {
                unset($params['parse_mode']);

                return $send($params);
            }
            if ($rows !== [] && (str_contains($description, 'style') || str_contains($description, 'emoji') || str_contains($description, 'icon'))) {
                $params['reply_markup'] = $this->buttons->markup($rows, false);

                return $send($params);
            }

            throw $e;
        }
    }

    private function save(string $key, array $value): void
    {
        DB::table('panel_settings')->updateOrInsert(
            ['setting_key' => $key],
            ['setting_value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now()],
        );
    }

    private function remember(string $chat, ?int $messageId, ?string $link, string $text): void
    {
        $history = $this->history();
        array_unshift($history, [
            'at' => now()->toDateTimeString(),
            'chat' => $chat,
            'message_id' => $messageId,
            'link' => $link,
            'preview' => mb_substr(trim(strip_tags($text)), 0, 80),
        ]);
        $this->save(self::HISTORY_KEY, array_slice($history, 0, 15));
    }

    private function visibleLength(string $html): int
    {
        $html = preg_replace('/\{emoji:\d+:([^}]*)\}/u', '$1', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strlen($text);
    }

    private function messageLink(string $chat, ?int $messageId): ?string
    {
        if ($messageId === null) {
            return null;
        }
        if (str_starts_with($chat, '@')) {
            return 'https://t.me/'.substr($chat, 1).'/'.$messageId;
        }
        if (str_starts_with($chat, '-100')) {
            return 'https://t.me/c/'.substr($chat, 4).'/'.$messageId;
        }

        return null;
    }
}
