<?php

declare(strict_types=1);

namespace App\Services\Telegram;

/** Normalizes the legacy GlassButtons URL-button rows for Telegram inline keyboards. */
class GlassButtonsService
{
    /** @return array<int, array<int, array{text: string, url: string, color: string, icon: string}>> */
    public function normalizeRows(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }
        $rows = [];
        foreach (array_slice($input, 0, 12) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $buttons = [];
            foreach (array_slice($row, 0, 4) as $button) {
                if (! is_array($button)) {
                    continue;
                }
                $text = trim(strip_tags((string) ($button['text'] ?? '')));
                $url = $this->cleanUrl((string) ($button['url'] ?? ''));
                if ($text === '' || $url === '') {
                    continue;
                }
                $color = (string) ($button['color'] ?? $button['style'] ?? 'primary');
                if (! in_array($color, ['primary', 'success', 'danger', 'none'], true)) {
                    $color = 'primary';
                }
                $icon = (string) ($button['icon'] ?? $button['emoji_id'] ?? '');
                if (preg_match('/^\d{1,32}$/', $icon) !== 1) {
                    $icon = '';
                }
                $buttons[] = ['text' => mb_substr($text, 0, 60), 'url' => $url, 'color' => $color, 'icon' => $icon];
            }
            if ($buttons !== []) {
                $rows[] = $buttons;
            }
        }

        return $rows;
    }

    public function cleanUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 512) {
            return '';
        }
        if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return '';
        }
        if (preg_match('/^@[A-Za-z0-9_]{4,32}$/', $url) === 1) {
            return 'https://t.me/'.substr($url, 1);
        }
        if (preg_match('~^(t\.me|telegram\.me)/~i', $url) === 1) {
            $url = 'https://'.$url;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (in_array($scheme, ['http', 'https'], true) && ! empty($parts['host'])) {
            return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : '';
        }
        if ($scheme === 'tg' && ! empty($parts['host'])) {
            return $url;
        }

        return '';
    }

    /** @param array<int, array<int, array{text: string, url: string, color?: string, icon?: string}>> $rows */
    public function markup(array $rows, bool $includeStyle = true): array
    {
        $keyboard = [];
        foreach ($rows as $row) {
            $buttons = [];
            foreach ($row as $button) {
                $item = ['text' => (string) ($button['text'] ?? ''), 'url' => (string) ($button['url'] ?? '')];
                if ($includeStyle && in_array(($button['color'] ?? 'none'), ['primary', 'success', 'danger'], true)) {
                    $item['style'] = $button['color'];
                }
                if ($includeStyle && filled($button['icon'] ?? null)) {
                    $item['icon_custom_emoji_id'] = (string) $button['icon'];
                }
                if ($item['text'] !== '' && $item['url'] !== '') {
                    $buttons[] = $item;
                }
            }
            if ($buttons !== []) {
                $keyboard[] = $buttons;
            }
        }

        return ['inline_keyboard' => $keyboard];
    }
}
