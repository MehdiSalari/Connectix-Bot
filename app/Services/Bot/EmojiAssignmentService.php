<?php

declare(strict_types=1);

namespace App\Services\Bot;

use App\Models\BotButton;
use App\Models\BotEmoji;
use App\Models\EmojiPackImported;
use App\Models\PanelSetting;
use App\Models\User;
use App\Models\WinbackSetting;
use App\Services\Crypto\CryptoPayService;
use App\Services\Features\PostConfigService;
use App\Services\Features\StartEmojiAdminService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Telegram\TelegramService;
use App\Services\Winback\WinbackAdminService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Telegram-driven premium emoji assignment, inbox polling and pack import. */
class EmojiAssignmentService
{
    private const PENDING_KEY = 'connectix:emoji-assignment:pending';

    private const INBOX_PREFIX = 'connectix:emoji-assignment:inbox:';

    private const PENDING_TTL = 900;

    private const PENDING_CACHE_TTL = 960;

    public function __construct(
        private readonly TelegramService $telegram,
        private readonly PanelSettingsService $settings,
        private readonly EmojiService $emojis,
    ) {}

    /** @return array{ok:bool,message:string,token?:string,pending?:array|null} */
    public function begin(string $target): array
    {
        $parsed = $this->parseTarget($target);
        if ($parsed === null) {
            return ['ok' => false, 'message' => 'مقصد تخصیص ایموجی معتبر نیست.'];
        }

        $chatId = $this->adminChatId();
        if ($chatId === null) {
            return ['ok' => false, 'message' => 'شناسه تلگرام ادمین اصلی تنظیم نشده است.'];
        }

        if ($parsed['type'] === 'key' && ! BotEmoji::query()->where('emoji_key', $parsed['key'])->exists()) {
            return ['ok' => false, 'message' => 'کلید ایموجی پیدا نشد.'];
        }
        if ($parsed['type'] === 'button' && ! BotButton::query()->where('button_key', $parsed['key'])->exists()) {
            return ['ok' => false, 'message' => 'دکمه پیدا نشد.'];
        }

        if ($this->pending() !== null) {
            return ['ok' => false, 'message' => 'یک درخواست تخصیص دیگر در انتظار است؛ ابتدا آن را کامل یا لغو کنید.', 'pending' => $this->pending()];
        }

        $adminUser = User::query()->where('chat_id', $chatId)->first();
        if ($adminUser === null) {
            return ['ok' => false, 'message' => 'ابتدا در تلگرام ربات را /start کنید و دوباره تلاش کنید.'];
        }
        $botState = json_decode((string) $adminUser->action, true);
        if (is_array($botState) && (! empty($botState['action']) || ! empty($botState['pay']))) {
            return ['ok' => false, 'message' => 'ادمین در ربات در حال انجام مرحله دیگری است؛ ابتدا آن را تمام یا لغو کنید.'];
        }

        $token = Str::random(32);
        $pending = ['token' => $token, 'target' => $target, 'chat_id' => $chatId, 'at' => now()->timestamp];
        if (! Cache::add(self::PENDING_KEY, $pending, self::PENDING_CACHE_TTL)) {
            return ['ok' => false, 'message' => 'یک درخواست تخصیص دیگر در انتظار است؛ ابتدا آن را کامل یا لغو کنید.', 'pending' => $this->pending()];
        }

        $claimedState = [
            'action' => 'emoji_assign',
            'target' => $target,
            'at' => $pending['at'],
            'token' => $token,
        ];
        $claimed = User::query()->whereKey($adminUser->getKey())
            ->where(function ($query): void {
                $query->whereNull('action')->orWhere('action', '');
            })
            ->update(['action' => json_encode($claimedState, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        if ($claimed < 1) {
            Cache::forget(self::PENDING_KEY);

            return ['ok' => false, 'message' => 'ادمین هنوز در ربات درگیر مرحله دیگری است.'];
        }

        try {
            $label = $parsed['type'] === 'text' ? $this->textTargetLabel($parsed['save']) : ($parsed['type'] === 'start' ? 'ایموجی ابتدای /start' : ($parsed['type'] === 'inbox'
                ? 'شناسه ایموجی برای پنل' : ($parsed['type'] === 'key'
                ? (string) BotEmoji::query()->where('emoji_key', $parsed['key'])->value('name')
                : (string) BotButton::query()->where('button_key', $parsed['key'])->value('current_label'))));
            $prompt = $parsed['type'] === 'text'
                ? '📝 <b>'.e($label)."</b>\n\nحالا کل متن را همین‌جا بفرستید (ایموجی‌های پرمیوم را داخل متن قرار دهید).\n⏳ تا ۱۵ دقیقه منتظر می‌مانم."
                : '🎯 <b>'.e($label ?: $parsed['key'])."</b>\n\nحالا یک ایموجی پرمیوم از پنل ایموجی تلگرام همین‌جا بفرستید.\n⏳ تا ۱۵ دقیقه منتظر می‌مانم.";
            $response = $this->telegram->sendMessage($chatId, $prompt, [
                'parse_mode' => 'HTML',
                'reply_markup' => ['inline_keyboard' => [[['text' => '❌ انصراف', 'callback_data' => 'main_menu']]]],
            ]);
            if (($response['ok'] ?? false) !== true) {
                throw new \RuntimeException('Telegram did not accept the emoji assignment prompt.');
            }
            $pending['message_id'] = (int) ($response['result']['message_id'] ?? 0);
            if ($pending['message_id'] < 1) {
                throw new \RuntimeException('Telegram did not return an assignment prompt message ID.');
            }
            $claimedState['mid'] = $pending['message_id'];
            User::query()->whereKey($adminUser->getKey())->update([
                'action' => json_encode($claimedState, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            Cache::put(self::PENDING_KEY, $pending, self::PENDING_CACHE_TTL);
        } catch (\Throwable $e) {
            Cache::forget(self::PENDING_KEY);
            $this->clearUserAction($chatId, $token);
            throw $e;
        }

        return [
            'ok' => true,
            'message' => $parsed['type'] === 'text'
                ? 'درخواست ارسال شد؛ کل متن را در گفت‌وگوی خصوصی ربات بفرستید.'
                : 'درخواست در تلگرام ارسال شد؛ ایموجی را در گفت‌وگوی ربات بفرستید.',
            'token' => $token,
            'pending' => $this->pending(),
        ];
    }

    /** Start a one-time inbox handoff for a panel field that needs an emoji ID. */
    public function beginInbox(): array
    {
        return $this->begin('inbox');
    }

    /** Begin v8 whole-text replacement for an existing panel text field. */
    public function beginText(string $save): array
    {
        if (! $this->validTextSaveTarget($save)) {
            return ['ok' => false, 'message' => 'مقصد ذخیره متن معتبر نیست.'];
        }

        return $this->begin('text:'.bin2hex(random_bytes(8)).':'.$save);
    }

    public function pending(): ?array
    {
        $pending = Cache::get(self::PENDING_KEY);
        if (! is_array($pending)) {
            $pending = $this->recoverPendingFromUser();
            if ($pending === null) {
                return null;
            }
        }
        if ((int) ($pending['at'] ?? 0) + self::PENDING_TTL < now()->timestamp) {
            Cache::forget(self::PENDING_KEY);
            $this->clearUserAction((string) ($pending['chat_id'] ?? ''), (string) ($pending['token'] ?? ''));
            if (! empty($pending['message_id'])) {
                try {
                    $this->telegram->editMessageText((string) $pending['chat_id'], (int) $pending['message_id'], '⏳ زمان انتظار تخصیص ایموجی تمام شد.', ['reply_markup' => ['inline_keyboard' => []]]);
                } catch (\Throwable) {
                    // Expiration is authoritative even if the prompt cannot be edited.
                }
            }

            return null;
        }

        $target = $this->parseTarget((string) ($pending['target'] ?? ''));

        return [
            'target' => $pending['target'],
            'label' => ($target['type'] ?? '') === 'text' ? $this->textTargetLabel($target['save']) : ($target['key'] ?? 'start'),
            'expires_in' => max(0, self::PENDING_TTL - (now()->timestamp - (int) $pending['at'])),
        ];
    }

    public function isPrimaryAdminChat(string $chatId): bool
    {
        return $chatId !== '' && $chatId === $this->adminChatId();
    }

    public function cancel(): array
    {
        $this->pending();
        $pending = Cache::pull(self::PENDING_KEY);
        if (! is_array($pending)) {
            return ['ok' => true, 'message' => 'درخواستی در انتظار نیست.', 'pending' => null];
        }
        $this->clearUserAction((string) $pending['chat_id'], (string) $pending['token']);
        if (! empty($pending['message_id'])) {
            try {
                $this->telegram->editMessageText((string) $pending['chat_id'], (int) $pending['message_id'], '❌ درخواست تخصیص لغو شد.', ['reply_markup' => ['inline_keyboard' => []]]);
            } catch (\Throwable) {
                // The panel state is already cancelled; closing the prompt is cosmetic.
            }
        }

        return ['ok' => true, 'message' => 'درخواست لغو شد.', 'pending' => null];
    }

    /** Handle only messages from the configured primary bot admin. */
    public function handleIncoming(string $chatId, array $message): bool
    {
        if ($chatId !== $this->adminChatId()) {
            return false;
        }

        $this->pending();
        $pending = Cache::get(self::PENDING_KEY);
        if (is_array($pending) && ($pending['chat_id'] ?? '') === $chatId) {
            if ((int) ($pending['at'] ?? 0) + self::PENDING_TTL < now()->timestamp) {
                Cache::forget(self::PENDING_KEY);
                $this->clearUserAction($chatId, (string) ($pending['token'] ?? ''));
                if (! empty($pending['message_id'])) {
                    try {
                        $this->telegram->editMessageText($chatId, (int) $pending['message_id'], '⏳ زمان انتظار تخصیص ایموجی تمام شد.', ['reply_markup' => ['inline_keyboard' => []]]);
                    } catch (\Throwable) {
                        // The stale state is already gone.
                    }
                }

                return false;
            }
            $target = $this->parseTarget((string) ($pending['target'] ?? ''));
            if (($target['type'] ?? null) === 'text') {
                $text = (string) ($message['text'] ?? $message['caption'] ?? '');
                if (trim($text) === '' || str_starts_with(ltrim($text), '/')) {
                    return false;
                }
                $converted = self::convertMessageText($message, in_array($target['save'], ['pcfg:text', 'winback:message_text', 'htmlnone'], true) || str_starts_with($target['save'], 'crypto:'));
                $limit = self::textLimit($target['save']);
                $tooLong = mb_strlen($converted) > $limit;
                $saved = ! $tooLong && ! in_array($target['save'], ['none', 'htmlnone'], true)
                    && $this->saveText($target['save'], $converted);
                $result = [
                    'text' => $tooLong ? '' : $converted,
                    'saved' => $saved,
                    'too_long' => $tooLong,
                    'length' => mb_strlen($converted),
                    'limit' => $limit,
                ];
                Cache::forget(self::PENDING_KEY);
                $this->storePollResult($chatId, (string) ($pending['token'] ?? ''), $result);
                Cache::put(self::INBOX_PREFIX.$pending['token'], $result, now()->addHour());
                if (! empty($pending['message_id'])) {
                    try {
                        $this->telegram->editMessageText($chatId, (int) $pending['message_id'], '📥 متن دریافت شد.', ['reply_markup' => ['inline_keyboard' => []]]);
                    } catch (\Throwable) {
                        // Receiving and storing the text is authoritative.
                    }
                }
                $notice = $tooLong
                    ? "❌ متن بیش از حد طولانی است (حداکثر {$limit} کاراکتر). چیزی ذخیره نشد؛ کوتاه‌تر بفرستید."
                    : ($saved ? '✅ متن دریافت و ذخیره شد.' : '✅ متن دریافت شد؛ به فیلد پنل برگشته و آنجا ذخیره را بزنید.');
                $this->telegram->sendMessage($chatId, $notice);

                return true;
            }
            $emoji = self::firstCustomEmoji($message);
            if ($emoji === null) {
                return false;
            }
            Cache::forget(self::PENDING_KEY);
            $target = $this->parseTarget((string) ($pending['target'] ?? ''));
            if ($target === null || ! $this->apply($target, $emoji['id'], $emoji['char'])) {
                $this->clearUserAction($chatId, (string) ($pending['token'] ?? ''));
                $this->telegram->sendMessage($chatId, '❌ ذخیره ایموجی ناموفق بود.');

                return true;
            }
            $result = ['id' => $emoji['id'], 'char' => $emoji['char']];
            $this->storePollResult($chatId, (string) ($pending['token'] ?? ''), $result);
            Cache::put(self::INBOX_PREFIX.$pending['token'], $result, now()->addHour());
            $shown = '<tg-emoji emoji-id="'.$emoji['id'].'">'.e($emoji['char']).'</tg-emoji>';
            $messageText = ($target['type'] === 'inbox'
                ? '✅ ایموجی '.$shown.' دریافت شد و به پنل رسید؛ به صفحهٔ پنل برگردید.'
                : '✅ ایموجی '.$shown.' ذخیره شد.')
                .'\n🆔 <code>'.$emoji['id'].'</code>';
            $this->telegram->sendMessage($chatId, $messageText, ['parse_mode' => 'HTML']);

            return true;
        }

        $items = self::allCustomEmojis($message);
        if ($items === []) {
            return false;
        }

        $ids = array_column($items, 'id');
        $lines = ['🆔 شناسه ایموجی‌های پرمیوم:'];
        foreach (array_slice($items, 0, 10) as $item) {
            $lines[] = '<code>'.$item['id'].'</code> · '.e($item['char']);
        }
        try {
            $import = $this->importPacksFromEmojiIds($ids);
            $summary = $import['ok'] ? "\n📦 پک‌های واردشده: ".implode('، ', array_map(fn ($p) => $p['title'].' ('.$p['count'].')', $import['packs']))
                : "\nℹ️ ".$import['error'];
            $this->telegram->sendMessage($chatId, implode("\n", $lines).$summary, ['parse_mode' => 'HTML']);
        } catch (\Throwable) {
            $this->telegram->sendMessage($chatId, implode("\n", $lines)."\n📦 دریافت پک از تلگرام ناموفق بود.", ['parse_mode' => 'HTML']);
        }

        return true;
    }

    public function poll(string $token): array
    {
        if (! preg_match('/^[A-Za-z0-9]{32}$/', $token)) {
            return ['ready' => false, 'gone' => true];
        }
        $this->pending(); // Rehydrate a live pending token from users.action after cache loss.
        $value = Cache::pull(self::INBOX_PREFIX.$token);
        if (is_array($value)) {
            PanelSetting::query()->where('setting_key', 'emoji_assignment_result_'.$token)->delete();

            return ['ready' => true] + $value;
        }
        $stored = PanelSetting::query()->where('setting_key', 'emoji_assignment_result_'.$token)->value('setting_value');
        $record = is_string($stored) ? json_decode($stored, true) : null;
        if (is_array($record) && is_array($record['result'] ?? null)) {
            PanelSetting::query()->where('setting_key', 'emoji_assignment_result_'.$token)->delete();
            if ((int) ($record['at'] ?? 0) + 3600 >= now()->timestamp) {
                return ['ready' => true] + $record['result'];
            }
        }
        $pending = Cache::get(self::PENDING_KEY);

        return is_array($pending) && hash_equals((string) ($pending['token'] ?? ''), $token)
            ? ['ready' => false, 'waiting' => true]
            : ['ready' => false, 'gone' => true];
    }

    public function preview(string $id, string $char = '⭐', string $title = ''): array
    {
        if (! Cache::add('connectix:emoji-assignment:preview-throttle', true, 3)) {
            return ['ok' => false, 'message' => 'کمی صبر کنید و دوباره تلاش کنید.'];
        }
        $id = preg_replace('/\D+/', '', $id) ?? '';
        if ($id === '') {
            return ['ok' => false, 'message' => 'شناسه ایموجی معتبر نیست.'];
        }
        $this->telegram->sendMessage($this->requiredAdminChat(), ($title !== '' ? '<b>'.e($title)."</b>\n\n" : '').'<tg-emoji emoji-id="'.$id.'">'.e($char ?: '⭐').'</tg-emoji>', ['parse_mode' => 'HTML']);

        return ['ok' => true, 'message' => 'پیش‌نمایش در تلگرام ارسال شد.'];
    }

    public function previewPack(string $setName): array
    {
        if (! Cache::add('connectix:emoji-assignment:pack-preview-throttle', true, 15)) {
            return ['ok' => false, 'message' => 'ارسال پک را هر ۱۵ ثانیه فقط یک‌بار می‌توانید انجام دهید.'];
        }
        $items = EmojiPackImported::query()->where('set_name', $setName)->orderByDesc('is_favorite')->orderBy('id')->limit(400)->get();
        if ($items->isEmpty()) {
            return ['ok' => false, 'message' => 'پک پیدا نشد یا خالی است.'];
        }
        foreach ($items->chunk(50) as $chunk) {
            $text = $chunk->map(fn ($item) => '<tg-emoji emoji-id="'.$item->custom_emoji_id.'">'.e($item->emoji_char ?: '⭐').'</tg-emoji>')->implode(' ');
            $this->telegram->sendMessage($this->requiredAdminChat(), $text, ['parse_mode' => 'HTML']);
        }

        return ['ok' => true, 'message' => 'پیش‌نمایش پک در تلگرام ارسال شد.'];
    }

    public function clear(string $key): bool
    {
        $emoji = BotEmoji::query()->where('emoji_key', $key)->first();
        if ($emoji === null) {
            return false;
        }
        $emoji->forceFill(['custom_emoji_id' => ''])->save();

        return true;
    }

    public function clearTarget(string $target): bool
    {
        $parsed = $this->parseTarget($target);
        if ($parsed === null) {
            return false;
        }
        if ($parsed['type'] === 'key') {
            return $this->clear($parsed['key']);
        }
        if ($parsed['type'] === 'button') {
            $button = BotButton::query()->where('button_key', $parsed['key'])->first();
            if ($button === null) {
                return false;
            }
            $button->forceFill(['custom_emoji_id' => ''])->save();

            return true;
        }
        if ($parsed['type'] === 'start') {
            $current = StartEmojiAdminService::get();

            return StartEmojiAdminService::save(array_replace($current, ['custom_emoji_id' => '']));
        }
        if ($parsed['type'] === 'inbox') {
            $this->cancel();

            return true;
        }

        return false;
    }

    /** @param list<string> $ids @return array{ok:bool,packs?:array,error?:string} */
    public function importPacksFromEmojiIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => preg_replace('/\D+/', '', (string) $id) ?? '', $ids))));
        if ($ids === []) {
            return ['ok' => false, 'error' => 'هیچ ایموجی پرمیومی در پیام پیدا نشد.'];
        }
        $stickers = [];
        try {
            foreach (array_chunk($ids, 200) as $batch) {
                $resolved = $this->telegram->result('getCustomEmojiStickers', ['custom_emoji_ids' => $batch]) ?? [];
                $stickers = array_merge($stickers, $resolved);
            }
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'دریافت شناسه‌های ایموجی از تلگرام ناموفق بود.'];
        }
        $sets = array_values(array_unique(array_filter(array_column($stickers, 'set_name'))));
        if ($sets === []) {
            return ['ok' => false, 'error' => 'برای این ایموجی‌ها پک قابل دریافت پیدا نشد.'];
        }
        $packs = [];
        foreach ($sets as $setName) {
            try {
                $set = $this->telegram->result('getStickerSet', ['name' => $setName]) ?? [];
                $count = 0;
                foreach (($set['stickers'] ?? []) as $sticker) {
                    $customId = (string) ($sticker['custom_emoji_id'] ?? '');
                    if ($customId === '') {
                        continue;
                    }
                    $this->emojis->importPack((string) $setName, $customId, (string) ($sticker['emoji'] ?? '❓'));
                    $count++;
                }
                if ($count > 0) {
                    $packs[] = ['name' => $setName, 'title' => (string) ($set['title'] ?? $setName), 'count' => $count];
                }
            } catch (\Throwable) {
                // A broken or inaccessible set must not discard other packs in the same message.
                continue;
            }
        }

        return $packs === [] ? ['ok' => false, 'error' => 'پک‌ها دریافت شدند اما ایموجی قابل ورود نداشتند.'] : ['ok' => true, 'packs' => $packs];
    }

    /** @return list<array{id:string,char:string}> */
    public static function allCustomEmojis(array $message): array
    {
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $entities = $message['entities'] ?? $message['caption_entities'] ?? [];
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $found = [];
        foreach ((array) $entities as $entity) {
            if (($entity['type'] ?? '') !== 'custom_emoji' || empty($entity['custom_emoji_id'])) {
                continue;
            }
            $id = preg_replace('/\D+/', '', (string) $entity['custom_emoji_id']) ?? '';
            if ($id === '' || isset($found[$id])) {
                continue;
            }
            $offset = max(0, (int) ($entity['offset'] ?? 0));
            $length = max(0, (int) ($entity['length'] ?? 0));
            $slice = substr($utf16, $offset * 2, $length * 2);
            $char = trim((string) mb_convert_encoding($slice, 'UTF-8', 'UTF-16LE'));
            $found[$id] = ['id' => $id, 'char' => mb_substr($char !== '' ? $char : '⭐', 0, 8)];
        }

        return array_values($found);
    }

    private static function firstCustomEmoji(array $message): ?array
    {
        return self::allCustomEmojis($message)[0] ?? null;
    }

    private function apply(array $target, string $id, string $char): bool
    {
        if ($target['type'] === 'key') {
            $emoji = BotEmoji::query()->where('emoji_key', $target['key'])->first();
            if ($emoji === null) {
                return false;
            }
            $emoji->forceFill(['custom_emoji_id' => $id, 'emoji_char' => $char ?: $emoji->emoji_char])->save();

            return true;
        }
        if ($target['type'] === 'button') {
            $button = BotButton::query()->where('button_key', $target['key'])->first();
            if ($button === null) {
                return false;
            }
            $button->forceFill(['custom_emoji_id' => $id])->save();

            return true;
        }
        if ($target['type'] === 'inbox') {
            return true;
        }
        if ($target['type'] === 'start') {
            $current = StartEmojiAdminService::get();

            return StartEmojiAdminService::save(array_replace($current, ['custom_emoji_id' => $id, 'emoji_char' => $char ?: $current['emoji_char']]));
        }

        return false;
    }

    private function parseTarget(string $target): ?array
    {
        if ($target === 'start') {
            return ['type' => 'start', 'key' => 'start'];
        }
        if ($target === 'inbox') {
            return ['type' => 'inbox', 'key' => 'inbox'];
        }
        if (preg_match('/^text:([a-f0-9]{16}):((?:msg|crypto|cplan):[A-Za-z0-9_-]{1,64}|(?:pcfg|wcredit):[a-z_]{1,32}|winback:[a-z_]{1,32}|none|htmlnone)$/', $target, $match)) {
            return ['type' => 'text', 'key' => $match[1], 'save' => $match[2]];
        }
        if (preg_match('/^(key|button):([A-Za-z0-9_-]{1,64})$/', $target, $match)) {
            return ['type' => $match[1], 'key' => $match[2]];
        }

        return null;
    }

    private function validTextSaveTarget(string $save): bool
    {
        return in_array($save, [
            'msg:welcome_text', 'msg:contact_support', 'msg:questions_and_answers', 'msg:free_test_account_created',
            'cplan:text_ask_gb', 'cplan:text_ask_days', 'cplan:text_summary_title',
            'pcfg:text', 'wcredit:message', 'winback:message_text', 'none', 'htmlnone',
        ], true) || (str_starts_with($save, 'crypto:') && array_key_exists(substr($save, 7), CryptoPayService::messageDefaults()));
    }

    private function textTargetLabel(string $save): string
    {
        return match ($save) {
            'msg:welcome_text' => 'پیام خوش‌آمدگویی',
            'msg:contact_support' => 'پیام پشتیبانی',
            'msg:questions_and_answers' => 'پیام سوالات متداول',
            'msg:free_test_account_created' => 'پیام ساخت اکانت تست رایگان',
            'cplan:text_ask_gb' => 'پیام درخواست حجم دلخواه',
            'cplan:text_ask_days' => 'پیام درخواست مدت زمان',
            'cplan:text_summary_title' => 'عنوان خلاصه سفارش',
            'pcfg:text' => 'متن بعد از ارسال کانفیگ',
            'wcredit:message' => 'پیام هدیه خوش‌آمدگویی',
            'winback:message_text' => 'پیام بازگشت مشتری',
            default => str_starts_with($save, 'crypto:') ? 'پرداخت کریپتو — '.substr($save, 7) : 'متن پنل',
        };
    }

    private static function textLimit(string $save): int
    {
        return str_starts_with($save, 'cplan:') || $save === 'wcredit:message' ? 1000
            : (in_array($save, ['pcfg:text', 'winback:message_text'], true) || str_starts_with($save, 'crypto:') ? 3500 : 4000);
    }

    /** Convert Telegram UTF-16 entity ranges into v8 {emoji:id:char} text. */
    private static function convertMessageText(array $message, bool $html): string
    {
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $entities = (array) ($message['entities'] ?? $message['caption_entities'] ?? []);
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $length = intdiv(strlen($utf16), 2);
        $emoji = [];
        $tags = [];
        $positions = [0, $length];
        $tagMap = ['bold' => 'b', 'italic' => 'i', 'underline' => 'u', 'strikethrough' => 's', 'code' => 'code'];
        foreach ($entities as $entity) {
            $offset = (int) ($entity['offset'] ?? 0);
            $size = (int) ($entity['length'] ?? 0);
            if ($size < 1 || $offset < 0 || $offset + $size > $length) {
                continue;
            }
            $type = (string) ($entity['type'] ?? '');
            if ($type === 'custom_emoji' && ! empty($entity['custom_emoji_id'])) {
                $id = preg_replace('/\D+/', '', (string) $entity['custom_emoji_id']) ?? '';
                if ($id !== '') {
                    $slice = substr($utf16, $offset * 2, $size * 2);
                    $char = trim((string) mb_convert_encoding($slice, 'UTF-8', 'UTF-16LE'));
                    $emoji[$offset] = ['length' => $size, 'value' => '{emoji:'.$id.':'.mb_substr($char !== '' ? $char : '⭐', 0, 8).'}'];
                    $positions[] = $offset;
                    $positions[] = $offset + $size;
                }
            } elseif ($html) {
                $tag = $tagMap[$type] ?? null;
                if ($tag !== null) {
                    $tags[] = ['start' => $offset, 'end' => $offset + $size, 'tag' => $tag];
                    $positions[] = $offset;
                    $positions[] = $offset + $size;
                }
            }
        }
        usort($tags, static fn (array $a, array $b): int => $a['start'] <=> $b['start'] ?: $b['end'] <=> $a['end']);
        $positions = array_values(array_unique($positions));
        sort($positions);
        $out = '';
        $open = [];
        $skipUntil = -1;
        $segmentText = static fn (int $start, int $end): string => (string) mb_convert_encoding(substr($utf16, $start * 2, ($end - $start) * 2), 'UTF-8', 'UTF-16LE');
        for ($i = 0; $i < count($positions) - 1; $i++) {
            $start = $positions[$i];
            $end = $positions[$i + 1];
            while ($open && end($open)['end'] <= $start) {
                $tag = array_pop($open);
                $out .= '</'.$tag['tag'].'>';
            }
            foreach ($tags as $tag) {
                if ($tag['start'] === $start) {
                    $open[] = $tag;
                    $out .= '<'.$tag['tag'].'>';
                }
            }
            if ($start < $skipUntil) {
                continue;
            }
            if (isset($emoji[$start])) {
                $out .= $emoji[$start]['value'];
                $skipUntil = $start + $emoji[$start]['length'];

                continue;
            }
            $piece = $segmentText($start, $end);
            $out .= $html ? htmlspecialchars($piece, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') : $piece;
        }
        while ($open) {
            $tag = array_pop($open);
            $out .= '</'.$tag['tag'].'>';
        }

        return trim(str_replace("\r\n", "\n", $out));
    }

    private function saveText(string $save, string $text): bool
    {
        $key = match ($save) {
            'msg:welcome_text' => 'messages.welcome_text',
            'msg:contact_support' => 'messages.contact_support',
            'msg:questions_and_answers' => 'messages.questions_and_answers',
            'msg:free_test_account_created' => 'messages.free_test_account_created',
            'cplan:text_ask_gb' => 'customplan_text_ask_gb',
            'cplan:text_ask_days' => 'customplan_text_ask_days',
            'cplan:text_summary_title' => 'customplan_text_summary_title',
            'wcredit:message' => 'welcome_credit_message',
            default => null,
        };
        if ($key !== null) {
            if ($save === 'wcredit:message') {
                $text = mb_substr($text, 0, 1000);
            }
            PanelSetting::query()->updateOrInsert(['setting_key' => $key], ['setting_value' => $text, 'updated_at' => now()]);

            return true;
        }
        if ($save === 'pcfg:text') {
            $current = app(PostConfigService::class)->settings();
            $current['text'] = $text;
            app(PostConfigService::class)->saveSettings($current);

            return true;
        }
        if ($save === 'winback:message_text') {
            $setting = WinbackSetting::query()->first();
            if ($setting === null) {
                WinbackAdminService::getSettings();
                $setting = WinbackSetting::query()->first();
            }
            if ($setting === null) {
                return false;
            }
            $setting->message_text = mb_substr($text, 0, 3500);

            return $setting->save();
        }
        if (str_starts_with($save, 'crypto:')) {
            return CryptoPayService::saveText(substr($save, 7), $text);
        }

        return false;
    }

    private function adminChatId(): ?string
    {
        return $this->settings->adminIds()[0] ?? null;
    }

    private function recoverPendingFromUser(): ?array
    {
        $chatId = $this->adminChatId();
        if ($chatId === null) {
            return null;
        }
        $user = User::query()->where('chat_id', $chatId)->first();
        $state = $user ? json_decode((string) $user->action, true) : null;
        if (! is_array($state) || ($state['action'] ?? '') !== 'emoji_assign' || empty($state['target'])) {
            return null;
        }
        $token = (string) ($state['token'] ?? Str::random(32));
        $pending = [
            'token' => $token,
            'target' => (string) $state['target'],
            'chat_id' => $chatId,
            'at' => (int) ($state['at'] ?? now()->timestamp),
            'message_id' => (int) ($state['mid'] ?? 0),
        ];
        $remaining = self::PENDING_CACHE_TTL - (now()->timestamp - $pending['at']);
        if ($remaining > 0) {
            Cache::put(self::PENDING_KEY, $pending, $remaining);
        }

        return $pending;
    }

    private function clearUserAction(string $chatId, string $token = ''): void
    {
        if ($chatId === '') {
            return;
        }
        $user = User::query()->where('chat_id', $chatId)->first();
        if ($user === null) {
            return;
        }
        $state = json_decode((string) $user->action, true);
        if (! is_array($state) || ($state['action'] ?? '') !== 'emoji_assign') {
            return;
        }
        if ($token !== '' && ! hash_equals((string) ($state['token'] ?? ''), $token)) {
            return;
        }
        $user->forceFill(['action' => ''])->save();
    }

    private function storePollResult(string $chatId, string $token, array $result): void
    {
        if ($chatId === '' || $token === '') {
            return;
        }
        $user = User::query()->where('chat_id', $chatId)->first();
        if ($user === null) {
            return;
        }
        $state = json_decode((string) $user->action, true);
        if (! is_array($state) || ($state['action'] ?? '') !== 'emoji_assign'
            || ! hash_equals((string) ($state['token'] ?? ''), $token)) {
            return;
        }
        PanelSetting::query()->updateOrInsert(
            ['setting_key' => 'emoji_assignment_result_'.$token],
            ['setting_value' => json_encode(['result' => $result, 'at' => now()->timestamp], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => now()],
        );
        $this->clearUserAction($chatId, $token);
    }

    private function requiredAdminChat(): string
    {
        return $this->adminChatId() ?? throw new \RuntimeException('شناسه تلگرام ادمین اصلی تنظیم نشده است.');
    }
}
