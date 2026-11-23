<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\PanelSetting;
use Illuminate\Support\Facades\Log;

/** Optional ticket-entry inline button for broadcast and winback messages. */
class TicketButtonService
{
    private const KEY = 'ticket_button';

    private const DEFAULT_LABEL = '🎫 ارسال تیکت به پشتیبانی';

    /** @return array{enabled: bool, label: string} */
    public function settings(): array
    {
        try {
            $raw = PanelSetting::query()->where('setting_key', self::KEY)->value('setting_value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $label = trim((string) (is_array($decoded) ? ($decoded['label'] ?? '') : ''));

            return [
                'enabled' => is_array($decoded) && ! empty($decoded['enabled']),
                'label' => mb_substr($label !== '' ? $label : self::DEFAULT_LABEL, 0, 60),
            ];
        } catch (\Throwable $exception) {
            Log::warning('Ticket button settings could not be read.', ['exception' => class_basename($exception)]);

            return ['enabled' => false, 'label' => self::DEFAULT_LABEL];
        }
    }

    public function enabled(): bool
    {
        return $this->settings()['enabled'];
    }

    public function save(bool $enabled, string $label): bool
    {
        $label = mb_substr(trim($label) !== '' ? trim($label) : self::DEFAULT_LABEL, 0, 60);

        try {
            PanelSetting::query()->updateOrInsert(
                ['setting_key' => self::KEY],
                ['setting_value' => json_encode(['enabled' => $enabled, 'label' => $label], JSON_UNESCAPED_UNICODE)],
            );

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Ticket button settings could not be saved.', ['exception' => class_basename($exception)]);

            return false;
        }
    }

    /**
     * Append the ticket entry as the last inline row. Reply keyboards and an
     * already-present `tickets_new` button are left untouched. The input
     * representation (array/JSON string/null) is preserved like v8.
     */
    public function append(mixed $markup): mixed
    {
        try {
            $settings = $this->settings();
            if (! $settings['enabled']) {
                return $markup;
            }

            $wasString = is_string($markup);
            $array = $wasString ? json_decode($markup, true) : $markup;
            if ($markup === null || $markup === '') {
                $array = ['inline_keyboard' => []];
            }
            if (! is_array($array) || isset($array['keyboard']) || isset($array['remove_keyboard'])) {
                return $markup;
            }

            $rows = $array['inline_keyboard'] ?? [];
            foreach ($rows as $row) {
                foreach ((array) $row as $button) {
                    if (is_array($button) && ($button['callback_data'] ?? '') === 'tickets_new') {
                        return $markup;
                    }
                }
            }

            $rows[] = [['text' => $settings['label'], 'callback_data' => 'tickets_new']];
            $array['inline_keyboard'] = $rows;

            if ($wasString || $markup === null || $markup === '') {
                return json_encode($array, JSON_UNESCAPED_UNICODE);
            }

            return $array;
        } catch (\Throwable $exception) {
            Log::warning('Ticket button could not be appended.', ['exception' => class_basename($exception)]);

            return $markup;
        }
    }
}
