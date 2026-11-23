<?php

declare(strict_types=1);

namespace App\Services\Panel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resolves the reseller's own branding and bot copy.
 *
 * v8 stores reseller branding and bot copy locally in setup/bot_config.json.
 * Seller External API does not expose the old telegram-bot configuration
 * endpoint, so this service resolves local environment and admin overrides only.
 *
 * This service maps that local configuration into the Laravel settings model:
 *
 *  - local .env values win when they are set;
 *  - otherwise a local override written by the admin settings page
 *    (`panel_settings`) is used;
 *  - finally the caller's built-in default is used. v8 has no remote bot-config API.
 *
 * Local admin overrides are memoised per request; no remote payload/cache exists.
 */
class PanelSettingsService
{
    /**
     * Message keys the legacy installer read out of `telegramMessages`.
     *
     * @var list<string>
     */
    private const MESSAGE_KEYS = [
        'welcome_text',
        'contact_support',
        'questions_and_answers',
        'guide_intro',
        'free_test_account_created',
    ];

    /**
     * The local environment key used for each branding field.
     *
     * @var array<string, string>
     */
    private const LOCAL_KEYS = [
        'app_name' => 'connectix_bot.app_name',
        'support_telegram' => 'connectix_bot.support_telegram',
        'channel_telegram' => 'connectix_bot.channel_telegram',
        'telegram_channel_id' => 'connectix_bot.telegram_channel_id',
        'card_number' => 'connectix_bot.card.number',
        'card_name' => 'connectix_bot.card.name',
    ];

    /**
     * Memoised `panel_settings` values for the current request.
     *
     * @var array<string, string>|null
     */
    private ?array $overridesResolved = null;

    public function __construct() {}

    /**
     * The branded application name, e.g. the reseller's own product name.
     *
     * Falls back to the product name of this project so an unconfigured
     * install still says something sensible.
     */
    public function appName(): string
    {
        $name = $this->value('app_name');

        return $name !== '' ? $name : 'Connectix Bot';
    }

    /**
     * The administrator chat ids, from local config or the admin settings page.
     *
     * @return list<string>
     */
    public function adminIds(): array
    {
        $local = $this->localAdminIds();

        if ($local !== []) {
            return $local;
        }

        $ids = [];

        foreach (['admin_id', 'admin_id_2', 'admin_id_3'] as $key) {
            $id = $this->string($this->overrides()[$key] ?? null);

            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function supportTelegram(): string
    {
        return $this->stripAt($this->value('support_telegram'));
    }

    public function channelTelegram(): string
    {
        return $this->stripAt($this->value('channel_telegram'));
    }

    public function channelId(): ?string
    {
        $id = $this->value('telegram_channel_id');

        return $id === '' ? null : $id;
    }

    public function cardNumber(): string
    {
        return $this->value('card_number');
    }

    public function cardName(): string
    {
        return $this->value('card_name');
    }

    /**
     * The configured WebApp base URL, or null when no WebApp is configured
     * (the home keyboard then omits the panel/profile row).
     */
    public function webAppUrl(): ?string
    {
        $url = $this->string(config('connectix_bot.webapp_url'));

        return $url === '' ? null : $url;
    }

    /**
     * One bot message. Order of precedence: local environment, local admin
     * settings, and finally the built-in default supplied by the caller.
     */
    public function message(string $key, ?string $default = null): string
    {
        $override = $this->string(config("connectix_bot.messages.{$key}"));

        if ($override !== '') {
            return $override;
        }

        $stored = $this->string($this->overrides()["messages.{$key}"] ?? null);

        if ($stored !== '') {
            return $stored;
        }

        return $default ?? '';
    }

    /**
     * All editable message texts, resolved through {@see message()}.
     *
     * @param  array<string, string>  $defaults
     * @return array<string, string>
     */
    public function messages(array $defaults = []): array
    {
        $messages = [];

        foreach (self::MESSAGE_KEYS as $key) {
            $messages[$key] = $this->message($key, $defaults[$key] ?? null);
        }

        return $messages;
    }

    /**
     * The raw merged payload, mainly for the admin panel and diagnostics.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $admins = $this->adminIds();

        return [
            'app_name' => $this->appName(),
            'admin_id' => $admins[0] ?? '',
            'admin_id_2' => $admins[1] ?? '',
            'admin_id_3' => $admins[2] ?? '',
            'support_telegram' => $this->supportTelegram(),
            'channel_telegram' => $this->channelTelegram(),
            'telegram_channel_id' => $this->channelId() ?? '',
            'card_number' => $this->cardNumber(),
            'card_name' => $this->cardName(),
            'telegramMessages' => $this->messages(),
            'bot_active' => $this->flag('connectix_bot.active', 'bot_active', true),
            'test' => $this->flag('connectix_bot.test_enabled', 'test', true),
            'force_channel_join' => $this->flag('connectix_bot.force_channel_join', 'force_channel_join', false),
        ];
    }

    /**
     * The local override store, keyed by setting name.
     *
     * Absent or empty rows are dropped, so a cleared field reverts to local
     * environment/default configuration. The query is guarded: on an installation that has
     * not run this migration yet, or in a unit test that never touches the
     * database, the store is simply empty instead of throwing.
     *
     * @return array<string, string>
     */
    public function overrides(): array
    {
        if ($this->overridesResolved !== null) {
            return $this->overridesResolved;
        }

        try {
            $rows = DB::table('panel_settings')->pluck('setting_value', 'setting_key');
        } catch (Throwable $e) {
            Log::debug('Panel settings overrides are unavailable.', [
                'error' => $e->getMessage(),
            ]);

            return $this->overridesResolved = [];
        }

        return $this->overridesResolved = $rows
            ->map(static fn ($value): string => trim((string) $value))
            ->filter(static fn (string $value): bool => $value !== '')
            ->all();
    }

    /** Read the latest persisted overrides, including changes made earlier in a long-lived worker. */
    public function freshOverrides(): array
    {
        $this->overridesResolved = null;

        return $this->overrides();
    }

    /**
     * Store a set of admin-edited values as local overrides.
     *
     * A blank value removes the override, bringing the local environment/default
     * value back into effect - the "clear this field" action of the settings page.
     * Non-blank values become the highest locally stored answer for that key.
     *
     * @param  array<string, string|null>  $values
     */
    public function saveOverrides(array $values): void
    {
        foreach ($values as $key => $value) {
            $value = $this->string($value);

            if ($value === '') {
                DB::table('panel_settings')->where('setting_key', $key)->delete();

                continue;
            }

            DB::table('panel_settings')->updateOrInsert(
                ['setting_key' => $key],
                ['setting_value' => $value, 'updated_at' => now()]
            );
        }

        $this->overridesResolved = null;
    }

    /**
     * A text value with the same local-config → local-admin-settings →
     * default precedence the resolved fields use, for keys the bot reads
     * straight from configuration.
     */
    public function text(string $configKey, string $tableKey, string $default = ''): string
    {
        $config = $this->string(config($configKey));

        if ($config !== '') {
            return $config;
        }

        $override = $this->string($this->overrides()[$tableKey] ?? null);

        return $override !== '' ? $override : $default;
    }

    /**
     * A boolean feature toggle with the same precedence as {@see text()}: the
     * admin settings page can flip it at runtime, and the .env value or the
     * fallback apply only while no override row exists.
     */
    public function flag(string $configKey, string $tableKey, bool $default): bool
    {
        $overridden = $this->overrides()[$tableKey] ?? null;

        if ($overridden !== null) {
            return filter_var($this->string($overridden), FILTER_VALIDATE_BOOL);
        }

        $configured = config($configKey);

        return is_bool($configured) ? $configured : $default;
    }

    /**
     * The seller plan groups, keyed by their English group name, with the
     * labels the admin can rename at runtime.
     *
     * Legacy wrote these to setup/bot_config.json and the settings page could
     * edit them there, so the labels are overrides on top of the config map
     * rather than config alone. Per group: an override wins when it is not
     * blank, and the config value is the fallback, so removing an override
     * restores the shipped spelling instead of emptying the label.
     *
     * @return array<string, string>
     */
    public function planGroupNames(): array
    {
        $groups = (array) config('connectix_bot.plan_groups', []);
        $out = [];

        foreach ($groups as $group => $label) {
            $key = 'plan_group_'.$this->groupKey($group);
            $override = trim($this->string($this->overrides()[$key] ?? null));

            $out[(string) $group] = $override !== '' ? $override : (string) $label;
        }

        return $out;
    }

    /**
     * A group name turned into a settings key: lower case, spaces to
     * underscores, so 'Business Class' becomes 'plan_group_business_class'.
     */
    private function groupKey(string $group): string
    {
        return str_replace(' ', '_', strtolower($group));
    }

    // -----------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------

    /**
     * Re-resolve local values for the installer. No remote request is made:
     * v8 keeps bot configuration local.
     *
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $this->overridesResolved = null;

        return $this->all();
    }

    /**
     * Local .env value when set, otherwise the local admin settings store.
     */
    private function value(string $key): string
    {
        $local = $this->string(config(self::LOCAL_KEYS[$key] ?? ''));

        if ($local !== '') {
            return $local;
        }

        foreach (["messages.{$key}", $key] as $overrideKey) {
            $override = $this->string($this->overrides()[$overrideKey] ?? null);

            if ($override !== '') {
                return $override;
            }
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function localAdminIds(): array
    {
        $ids = [];

        foreach ((array) config('connectix_bot.admin_ids', []) as $id) {
            $id = trim($this->string($id));

            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function string(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (! is_string($value)) {
            return '';
        }

        $value = trim($value);

        return $value === 'null' ? '' : $value;
    }

    private function stripAt(string $value): string
    {
        return ltrim($value, '@');
    }
}
