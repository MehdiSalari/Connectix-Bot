<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Panel\PanelSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * ظاهر و تم — the panel's default skin choices.
 *
 * Port of the fork's appearance/index.php and ThemeService settings.
 * The saved pair lands in the same key/value store the settings page uses:
 * `panel_theme` is what a browser that has not picked its own theme shows and
 * `webapp_theme` is what the Telegram WebApp opens with; both may be null,
 * which is the fork's «auto» — dark by default in the panel, Telegram's own
 * scheme inside the WebApp.
 */
class AdminAppearanceController extends Controller
{
    /** The eight selectable theme ids; gold/violet are forced panel skins. */
    public const THEMES = [
        'dark' => 'تیره بنفش',
        'light' => 'روشن بنفش',
        'ocean' => 'اقیانوس',
        'forest' => 'جنگل',
        'sunset' => 'غروب',
        'rose' => 'رز',
        'midnight' => 'نیمه‌شب',
        'graphite' => 'گرافیت',
    ];

    public function __construct(
        private readonly PanelSettingsService $settings,
    ) {}

    public function show(): View
    {
        $overrides = $this->settings->freshOverrides();

        return view('admin.appearance.index', [
            'active' => 'appearance',
            'title' => 'ظاهر و تم',
            'themes' => self::THEMES,
            'panelTheme' => $this->validTheme($overrides['panel_theme'] ?? null),
            'webappTheme' => $this->validTheme($overrides['webapp_theme'] ?? null),
            'panelStyle' => in_array($overrides['panel_style'] ?? 'classic', ['classic', 'gold', 'violet'], true) ? ($overrides['panel_style'] ?? 'classic') : 'classic',
            'webappThemeSwitch' => ($overrides['webapp_theme_switch'] ?? '1') === '1',
            'glassUi' => ($overrides['glass_ui'] ?? '1') === '1',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'panel_theme' => ['nullable', Rule::in(array_keys(self::THEMES))],
            'webapp_theme' => ['nullable', Rule::in(array_keys(self::THEMES))],
            'panel_style' => ['sometimes', 'required', Rule::in(['classic', 'gold', 'violet'])],
            'webapp_theme_switch' => ['sometimes', 'required', Rule::in(['0', '1'])],
            'glass_ui' => ['sometimes', 'required', Rule::in(['0', '1'])],
        ]);

        $this->settings->saveOverrides([
            'panel_theme' => $validated['panel_theme'] ?? '',
            'webapp_theme' => $validated['webapp_theme'] ?? '',
            ...array_intersect_key($validated, array_flip(['panel_style', 'webapp_theme_switch', 'glass_ui'])),
        ]);

        return redirect()
            ->route('admin.appearance')
            ->with('success', 'تنظیمات ظاهر ذخیره شد.');
    }

    /** An empty or unknown stored id reads as «no explicit default». */
    private function validTheme(?string $id): ?string
    {
        return $id !== null && $id !== '' && isset(self::THEMES[$id]) ? $id : null;
    }
}
