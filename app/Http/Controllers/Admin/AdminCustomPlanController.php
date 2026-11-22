<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Panel;
use App\Services\Panel\PanelSettingsService;
use App\Services\Shop\CustomPlanConfigService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * پلن سفارشی — the custom volume/duration plan pricing and limits.
 *
 * Port of the fork's custom-plan/index.php settings form. The bot texts are
 * stored in panel_settings (customplan_text_*) rather than columns, so the
 * form here posts the same field names the fork did and the service splits
 * them across the two stores.
 */
class AdminCustomPlanController extends Controller
{
    public function __construct(
        private readonly CustomPlanConfigService $plans,
    ) {}

    public function index(): View
    {
        $settings = $this->plans->all();

        return view('admin.custom-plan.index', [
            'appName' => app(PanelSettingsService::class)->appName(),
            'settings' => $settings,
            'localPanels' => Panel::query()->where('is_active', true)->where('type', '!=', 'connectix')->orderBy('name')->get(['id', 'name', 'type']),
            // The fork's live pricing example, computed from the stored rates.
            'exampleGb' => 20,
            'exampleDays' => 30,
            'examplePrice' => $this->plans->priceFor(20, 30, 'default'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $allowedPanelIds = Panel::query()
            ->where('is_active', true)
            ->where('type', '!=', 'connectix')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $allowedPanelIds = array_merge([0, -1], $allowedPanelIds);

        $validated = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            'price_per_gb' => ['required', 'numeric', 'min:0'],
            'price_per_day' => ['required', 'numeric', 'min:0'],
            'min_gb' => ['required', 'numeric', 'min:0.1'],
            'max_gb' => ['required', 'numeric', 'min:0.1'],
            'min_days' => ['required', 'integer', 'min:1'],
            'max_days' => ['required', 'integer', 'min:1'],
            'default_devices' => ['required', 'integer', 'min:1'],
            'days_options' => ['nullable', 'string', 'max:500'],
            'special_active' => ['nullable', 'boolean'],
            'eco_active' => ['nullable', 'boolean'],
            'price_per_gb_eco' => ['nullable', 'numeric', 'min:0'],
            'price_per_day_eco' => ['nullable', 'numeric', 'min:0'],
            'auto_provision' => ['nullable', 'boolean'],
            'match_tolerance' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'auto_create_panel' => ['nullable', 'integer', Rule::in($allowedPanelIds)],
            'auto_create_panel_eco' => ['nullable', 'integer', Rule::in($allowedPanelIds)],
            'text_ask_gb' => ['nullable', 'string', 'max:1000'],
            'text_ask_days' => ['nullable', 'string', 'max:1000'],
            'text_summary_title' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->plans->save([
                'is_active' => $request->boolean('is_active'),
                'price_per_gb' => $validated['price_per_gb'],
                'price_per_day' => $validated['price_per_day'],
                'min_gb' => $validated['min_gb'],
                'max_gb' => $validated['max_gb'],
                'min_days' => $validated['min_days'],
                'max_days' => $validated['max_days'],
                'default_devices' => $validated['default_devices'],
                'days_options' => $validated['days_options'] ?? '',
                'special_active' => $request->boolean('special_active'),
                'eco_active' => $request->boolean('eco_active'),
                'price_per_gb_eco' => $validated['price_per_gb_eco'] ?? 3500,
                'price_per_day_eco' => $validated['price_per_day_eco'] ?? 700,
                'auto_provision' => $request->boolean('auto_provision'),
                'match_tolerance' => $validated['match_tolerance'] ?? 50,
                'auto_create_panel' => $validated['auto_create_panel'] ?? 0,
                'auto_create_panel_eco' => $validated['auto_create_panel_eco'] ?? 0,
                'text_ask_gb' => $validated['text_ask_gb'] ?? '',
                'text_ask_days' => $validated['text_ask_days'] ?? '',
                'text_summary_title' => $validated['text_summary_title'] ?? '',
            ]);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()
            ->route('admin.custom-plan.index')
            ->with('success', 'تنظیمات پلن سفارشی ذخیره شد.');
    }
}
