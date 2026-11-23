<?php

declare(strict_types=1);

namespace App\Services\Guide;

use App\Models\BotEmoji;
use App\Models\GuideItem;
use App\Services\Bot\EmojiService;
use App\Services\Download\DownloadLinkService;
use App\Services\Telegram\GlassButtonsService;
use Illuminate\Support\Facades\DB;

/** Database-backed, panel-editable guide tutorials and FAQ answers (v8 GuideService). */
class GuideContentService
{
    public const CATEGORIES = [
        'android' => ['label' => 'اندروید', 'emoji' => '🤖', 'color' => 'success', 'download' => 'android'],
        'ios' => ['label' => 'آیفون (iOS)', 'emoji' => '🍎', 'color' => 'primary', 'download' => 'ios'],
        'windows' => ['label' => 'ویندوز', 'emoji' => '🖥', 'color' => 'primary', 'download' => 'windows'],
        'mac' => ['label' => 'مک', 'emoji' => '💻', 'color' => 'primary', 'download' => 'mac'],
        'other' => ['label' => 'سایر آموزش‌ها', 'emoji' => '📌', 'color' => 'none', 'download' => ''],
    ];

    public const DL_CHOICES = [
        '' => 'بدون دکمه دانلود', 'android' => 'دانلود اندروید', 'ios' => 'دانلود آیفون',
        'windows' => 'دانلود ویندوز', 'mac' => 'دانلود مک', 'linux' => 'دانلود لینوکس',
    ];

    private const ALLOWED_TAGS = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'code', 'pre', 'a', 'blockquote', 'tg-spoiler', 'tg-emoji'];

    public function __construct(private readonly GlassButtonsService $buttons) {}

    /** @return array<int, GuideItem> */
    public function items(string $kind, ?string $category = null, bool $activeOnly = true): array
    {
        return GuideItem::query()->where('kind', $kind)
            ->when($category !== null, fn ($q) => $q->where('category', $category))
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderBy('sort_order')->orderBy('id')->get()->all();
    }

    public function find(int $id, bool $activeOnly = false): ?GuideItem
    {
        return GuideItem::query()->when($activeOnly, fn ($q) => $q->where('is_active', true))->find($id);
    }

    public function save(array $data): GuideItem
    {
        $kind = ($data['kind'] ?? 'guide') === 'faq' ? 'faq' : 'guide';
        $category = $kind === 'guide' ? (string) ($data['category'] ?? 'other') : null;
        if ($category !== null && ! array_key_exists($category, self::CATEGORIES)) {
            throw new \InvalidArgumentException('دسته‌بندی آموزش معتبر نیست.');
        }
        $title = trim(preg_replace('/\s+/u', ' ', (string) ($data['title'] ?? '')) ?? '');
        $body = trim((string) ($data['body'] ?? ''));
        $htmlError = self::validateHtml($body);

        if ($title === '' || mb_strlen($title) > 60 || $body === '' || mb_strlen($body) > 3800 || $htmlError !== null) {
            throw new \InvalidArgumentException($htmlError ?? 'عنوان (حداکثر ۶۰ کاراکتر) و متن معتبر الزامی است؛ متن حداکثر ۳۸۰۰ کاراکتر باشد.');
        }

        $dl = $kind === 'guide' ? (string) ($data['dl_os'] ?? '') : '';
        $icon = trim((string) ($data['icon_id'] ?? ''));
        if ($icon !== '' && preg_match('/^\d{1,32}$/', $icon) !== 1) {
            throw new \InvalidArgumentException('شناسه ایموجی پرمیوم باید فقط عدد باشد.');
        }

        return DB::transaction(function () use ($data, $kind, $category, $title, $body, $dl, $icon): GuideItem {
            $item = ! empty($data['id']) ? GuideItem::query()->findOrFail((int) $data['id']) : new GuideItem;
            $item->fill([
                'kind' => $kind,
                'category' => $category,
                'title' => $title,
                'body' => $body,
                'buttons_json' => $this->buttons->normalizeRows($data['rows'] ?? []),
                'dl_os' => array_key_exists($dl, self::DL_CHOICES) ? $dl : '',
                'icon_id' => $icon !== '' ? $icon : null,
                'sort_order' => max(0, min(9999, (int) ($data['sort_order'] ?? 0))),
                'is_active' => ! empty($data['is_active']),
            ])->save();

            return $item;
        });
    }

    public function delete(int $id): bool
    {
        return GuideItem::query()->whereKey($id)->delete() > 0;
    }

    public function toggle(int $id): bool
    {
        $item = $this->find($id);
        if ($item === null) {
            return false;
        }
        $item->is_active = ! $item->is_active;

        return $item->save();
    }

    /** Telegram HTML allowlist + balanced tags and tightly scoped attributes. */
    public static function validateHtml(string $html): ?string
    {
        $stack = [];
        $plain = '';
        $offset = 0;
        preg_match_all('~<(/?)([a-zA-Z][a-zA-Z0-9-]*)([^<>]*)>~u', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $tag) {
            $full = $tag[0][0];
            $position = $tag[0][1];
            $plain .= substr($html, $offset, $position - $offset);
            $offset = $position + strlen($full);
            $closing = $tag[1][0] === '/';
            $name = strtolower($tag[2][0]);
            $attributes = trim($tag[3][0]);

            if (! in_array($name, self::ALLOWED_TAGS, true)) {
                return "تگ <{$name}> مجاز نیست.";
            }
            if ($closing) {
                if ($attributes !== '' || array_pop($stack) !== $name) {
                    return 'تگ‌های HTML درست بسته نشده‌اند.';
                }

                continue;
            }
            if ($name === 'a') {
                if (preg_match('~^href\s*=\s*(["\'])(https?://[^"\']+|tg://[^"\']+)\1$~i', $attributes, $href) !== 1
                    || preg_match('/[\x00-\x20\x7f]/', $href[2]) === 1
                    || ! self::isSafeLink($href[2])) {
                    return 'تگ لینک باید فقط href معتبر با آدرس http(s) یا tg داشته باشد.';
                }
            } elseif ($name === 'tg-emoji') {
                if (preg_match('~^emoji-id\s*=\s*(["\'])\d{1,32}\1$~i', $attributes) !== 1) {
                    return 'تگ tg-emoji باید emoji-id عددی داشته باشد.';
                }
            } elseif ($attributes !== '') {
                return "ویژگی برای تگ <{$name}> مجاز نیست.";
            }
            $stack[] = $name;
        }
        $plain .= substr($html, $offset);
        if ($stack !== []) {
            return 'تگ HTML بسته نشده است.';
        }
        if (str_contains($plain, '<') || str_contains($plain, '>')) {
            return 'علامت‌های < و > را به شکل &lt; و &gt; بنویسید.';
        }
        if (preg_match('/&(?!(amp|lt|gt|quot);)/', $plain) === 1) {
            return 'علامت & را به شکل &amp; بنویسید.';
        }

        return null;
    }

    private static function isSafeLink(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (in_array($scheme, ['http', 'https'], true)) {
            return filter_var($url, FILTER_VALIDATE_URL) !== false;
        }

        $parts = parse_url($url);

        return $scheme === 'tg' && is_array($parts) && ! empty($parts['host']);
    }

    /** @return array<int, array<int, array<string, string>>> */
    public function menuRows(): array
    {
        $rows = [];
        $line = [];
        foreach (self::CATEGORIES as $category => $meta) {
            if ($this->items('guide', $category) === []) {
                continue;
            }
            $line[] = $this->emojiButton('guide_'.$category, $meta['emoji'], $meta['label'], 'guide_os_'.$category, $meta['color']);
            if (count($line) === 2) {
                $rows[] = $line;
                $line = [];
            }
        }
        if ($line !== []) {
            $rows[] = $line;
        }
        if ($this->items('faq') !== []) {
            $rows[] = [$this->emojiButton('guide_faq', '❓', 'سؤالات متداول', 'faq', 'success')];
        }

        return $rows;
    }

    /** @return array<int, array<int, array<string, string>>> */
    public function faqRows(): array
    {
        return array_map(fn (GuideItem $item): array => [$this->emojiButton('guide_faq', '❔', $item->title, 'guide_item_'.$item->id, 'primary', (string) $item->icon_id)], $this->items('faq'));
    }

    public function faqIntro(): string
    {
        return $this->formattedEmoji('guide_faq', '❓').' <b>سؤالات متداول</b>'."\n\nسؤال خودتان را انتخاب کنید 👇";
    }

    public function categoryView(string $category): ?array
    {
        $meta = self::CATEGORIES[$category] ?? null;
        $items = $meta ? $this->items('guide', $category) : [];
        if ($items === []) {
            return null;
        }
        if (count($items) === 1) {
            return $this->itemView((int) $items[0]->id);
        }
        $rows = array_map(fn (GuideItem $item): array => [$this->emojiButton('guide_item', '📖', $item->title, 'guide_item_'.$item->id, $meta['color'], (string) $item->icon_id)], $items);
        $rows[] = [['text' => '↪️ | بازگشت', 'callback_data' => 'guide']];

        return ['text' => $this->formattedEmoji('guide_'.$category, $meta['emoji']).' <b>آموزش‌های '.e($meta['label'])."</b>\n\nیکی را انتخاب کنید 👇", 'reply_markup' => ['inline_keyboard' => $rows]];
    }

    public function itemView(int $id): ?array
    {
        $item = $this->find($id, true);
        if ($item === null) {
            return null;
        }
        $rows = [];
        $dlOs = (string) $item->dl_os;
        if ($dlOs !== '') {
            $link = app(DownloadLinkService::class)->links($dlOs)[0]['url'] ?? null;
            if (is_string($link) && $link !== '') {
                $rows[] = [$this->styledUrlButton('⬇️ | دانلود نرم‌افزار', $link, 'success', 'guide_download')];
            }
        }
        $glass = $this->buttons->markup($this->buttons->normalizeRows($item->buttons_json ?? []));
        foreach ($glass['inline_keyboard'] ?? [] as $row) {
            $rows[] = $row;
        }
        if ($item->kind === 'faq') {
            $back = 'faq';
        } else {
            $count = count($this->items('guide', (string) $item->category));
            $back = $count > 1 ? 'guide_os_'.$item->category : 'guide';
        }
        $rows[] = [['text' => '↪️ | بازگشت', 'callback_data' => $back]];
        $title = e($item->title);
        $body = EmojiService::renderHtml((string) $item->body);
        $text = $item->kind === 'faq' ? $this->formattedEmoji('guide_faq', '❓')." <b>{$title}</b>\n\n{$body}" : $body;

        return ['text' => $text, 'reply_markup' => ['inline_keyboard' => $rows]];
    }

    private function emojiButton(string $key, string $fallback, string $label, string $callback, string $color, string $custom = ''): array
    {
        $emoji = BotEmoji::query()->where('emoji_key', $key)->first();
        $text = ($emoji?->emoji_char ?: $fallback).' | '.$label;
        $id = $custom !== '' ? $custom : (string) ($emoji?->custom_emoji_id ?? '');
        $button = ['text' => $text, 'callback_data' => $callback];
        if (in_array($color, ['primary', 'success', 'danger'], true)) {
            $button['style'] = $color;
        }
        if ($id !== '' && preg_match('/^\d{1,32}$/', $id) === 1) {
            $button['icon_custom_emoji_id'] = $id;
        }

        return $button;
    }

    private function styledUrlButton(string $text, string $url, string $color, string $emojiKey): array
    {
        $emoji = BotEmoji::query()->where('emoji_key', $emojiKey)->first();
        $button = ['text' => $text, 'url' => $url, 'style' => $color];
        if (filled($emoji?->custom_emoji_id)) {
            $button['text'] = 'دانلود نرم‌افزار';
            $button['icon_custom_emoji_id'] = (string) $emoji->custom_emoji_id;
        }

        return $button;
    }

    private function formattedEmoji(string $key, string $fallback): string
    {
        $emoji = BotEmoji::query()->where('emoji_key', $key)->first();
        if ($emoji !== null && preg_match('/^\d{1,32}$/', (string) $emoji->custom_emoji_id) === 1) {
            return '<tg-emoji emoji-id="'.$emoji->custom_emoji_id.'">'.e($emoji->emoji_char ?: $fallback).'</tg-emoji>';
        }

        return e($emoji?->emoji_char ?: $fallback);
    }
}
