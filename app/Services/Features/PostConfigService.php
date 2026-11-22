<?php

declare(strict_types=1);

namespace App\Services\Features;

use App\Exceptions\TelegramApiException;
use App\Models\PanelSetting;
use App\Models\User;
use App\Services\Bot\EmojiService;
use App\Services\Telegram\GlassButtonsService;
use App\Services\Telegram\TelegramService;
use Illuminate\Support\Facades\Log;

/** Configurable post-provisioning text and GlassButtons URL rows. */
class PostConfigService
{
    public function __construct(
        private readonly GlassButtonsService $buttons,
        private readonly TelegramService $telegram,
    ) {}

    /** @return array{enabled: bool, text: string, on_buy: bool, on_renew: bool, on_test: bool, buttons: array} */
    public function settings(): array
    {
        $raw = PanelSetting::query()->where('setting_key', 'post_config_message')->value('setting_value');
        $stored = is_string($raw) ? json_decode($raw, true) : null;
        $stored = is_array($stored) ? $stored : [];

        return [
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'text' => mb_substr((string) ($stored['text'] ?? ''), 0, 3500),
            'on_buy' => (bool) ($stored['on_buy'] ?? true),
            'on_renew' => (bool) ($stored['on_renew'] ?? false),
            'on_test' => (bool) ($stored['on_test'] ?? true),
            // Read the legacy `rows` key; `buttons` is accepted for early Laravel drafts.
            'buttons' => $this->buttons->normalizeRows($stored['rows'] ?? $stored['buttons'] ?? []),
        ];
    }

    public function saveSettings(array $input): void
    {
        $settings = [
            'enabled' => ! empty($input['enabled']),
            'text' => mb_substr(trim((string) ($input['text'] ?? '')), 0, 3500),
            'on_buy' => ! empty($input['on_buy']),
            'on_renew' => ! empty($input['on_renew']),
            'on_test' => ! empty($input['on_test']),
            'rows' => $this->buttons->normalizeRows($input['buttons'] ?? $input['rows'] ?? []),
        ];

        PanelSetting::query()->updateOrCreate(
            ['setting_key' => 'post_config_message'],
            ['setting_value' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
        );
    }

    public function send(string $chatId, string $context, array $variables = []): bool
    {
        try {
            $settings = $this->settings();
            $enabledForContext = match ($context) {
                'buy' => $settings['on_buy'],
                'renew' => $settings['on_renew'],
                'test' => $settings['on_test'],
                default => false,
            };
            if (! $settings['enabled'] || ! $enabledForContext || trim($settings['text']) === '') {
                return false;
            }

            $user = User::query()->where('chat_id', $chatId)->first();
            $text = strtr($settings['text'], [
                '{name}' => e((string) ($user?->name ?? '')),
                '{username}' => e((string) ($variables['username'] ?? '')),
            ]);

            return $this->deliver($chatId, EmojiService::renderText($text), $settings);
        } catch (\Throwable $exception) {
            // Optional post-delivery copy must never turn an already-created
            // account/gift into a failed or retryable provisioning result.
            Log::warning('Post-config message could not be prepared.', [
                'chat_id' => $chatId,
                'exception' => class_basename($exception),
            ]);

            return false;
        }
    }

    /** Panel sample ignores enabled/context switches, as in v8. */
    public function sendSample(string $chatId): bool
    {
        try {
            $settings = $this->settings();
            if (trim($settings['text']) === '') {
                return false;
            }
            $user = User::query()->where('chat_id', $chatId)->first();
            $text = strtr($settings['text'], [
                '{name}' => e((string) ($user?->name ?? 'مدیر')),
                '{username}' => '<code>sample_user</code>',
            ]);

            return $this->deliver($chatId, EmojiService::renderText($text), $settings);
        } catch (\Throwable $exception) {
            Log::warning('Post-config sample could not be prepared.', [
                'chat_id' => $chatId,
                'exception' => class_basename($exception),
            ]);

            return false;
        }
    }

    private function deliver(string $chatId, string $text, array $settings): bool
    {
        $params = [
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];
        if ($settings['buttons'] !== []) {
            $params['reply_markup'] = json_encode($this->buttons->markup($settings['buttons']), JSON_UNESCAPED_UNICODE);
        }

        try {
            $response = $this->telegram->sendMessage($chatId, $text, $params);
            if (($response['ok'] ?? false) === true) {
                return true;
            }
            $description = strtolower((string) ($response['description'] ?? ''));

            return $this->fallbackAfterExplicitRejection($chatId, $text, $settings, $description);
        } catch (TelegramApiException $exception) {
            return $this->fallbackAfterExplicitRejection($chatId, $text, $settings, strtolower((string) $exception->description()), $exception->errorCode());
        } catch (\Throwable $exception) {
            // Never retry a notification after a transport error: Telegram may already have accepted it.
            Log::warning('Post-config message delivery failed.', ['chat_id' => $chatId, 'exception' => class_basename($exception)]);

            return false;
        }
    }

    private function fallbackAfterExplicitRejection(string $chatId, string $text, array $settings, string $description, ?int $status = 400): bool
    {
        if ($status !== 400) {
            Log::warning('Post-config message was rejected by Telegram.', ['chat_id' => $chatId, 'status' => $status]);

            return false;
        }

        $params = ['link_preview_options' => ['is_disabled' => true]];
        if (str_contains($description, "can't parse entities")) {
            $fallbackText = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($settings['buttons'] !== []) {
                $params['reply_markup'] = json_encode($this->buttons->markup($settings['buttons']), JSON_UNESCAPED_UNICODE);
            }
        } elseif (str_contains($description, 'style') || str_contains($description, 'emoji') || str_contains($description, 'icon')) {
            $fallbackText = $text;
            $params['parse_mode'] = 'HTML';
            if ($settings['buttons'] !== []) {
                $params['reply_markup'] = json_encode($this->buttons->markup($settings['buttons'], false), JSON_UNESCAPED_UNICODE);
            }
        } else {
            Log::warning('Post-config message was rejected by Telegram.', ['chat_id' => $chatId, 'status' => $status]);

            return false;
        }

        try {
            $response = $this->telegram->sendMessage($chatId, $fallbackText, $params);

            return ($response['ok'] ?? false) === true;
        } catch (\Throwable $exception) {
            Log::warning('Post-config fallback delivery failed.', ['chat_id' => $chatId, 'exception' => class_basename($exception)]);

            return false;
        }
    }
}
