<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Connectix\ConnectixService;
use App\Services\Coupon\CouponService;
use App\Services\Coupons\LocalCouponService;
use App\Services\Panel\PanelSettingsService;
use App\Services\Panels\LocalPanelAccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * Local and Seller coupon administration, matching v8 coupons/index.php.
 *
 * Port of the local-coupons half of the fork's coupons/index.php (the remote
 * Local codes live in the v8-compatible local_coupons table; Seller coupons
 * remain read-only except for their local usage cap in coupon_restrictions.
 */
class AdminCouponController extends Controller
{
    public function __construct(
        private readonly LocalCouponService $coupons,
        private readonly CouponService $couponRules,
        private readonly ConnectixService $connectix,
        private readonly LocalPanelAccountService $localPlans,
    ) {}

    public function index(Request $request): View
    {
        $editCode = trim((string) $request->query('edit', ''));
        $remoteCoupons = [];
        $remoteUnavailable = false;

        try {
            foreach ($this->connectix->getCoupons() as $coupon) {
                $code = trim((string) ($coupon['coupon_code'] ?? ''));
                if ($code === '') {
                    continue;
                }
                $coupon['usage_count'] = $this->couponRules->getUsageCount($code);
                $coupon['usage_limit'] = $this->couponRules->getLimit($code);
                $remoteCoupons[] = $coupon;
            }
        } catch (Throwable) {
            $remoteUnavailable = true;
        }

        $localPlans = array_values(array_filter(
            $this->localPlans->sellablePlans(),
            static fn (array $plan): bool => str_starts_with((string) ($plan['id'] ?? ''), 'L'),
        ));

        return view('admin.coupons.index', [
            'appName' => app(PanelSettingsService::class)->appName(),
            'coupons' => $this->coupons->all(),
            'editing' => $editCode !== '' ? $this->coupons->find($editCode) : null,
            'localPlans' => $localPlans,
            'remoteCoupons' => $remoteCoupons,
            'remoteUnavailable' => $remoteUnavailable,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]{3,40}$/'],
            'kind' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'integer', 'min:1'],
            'max_uses' => ['nullable', 'integer', 'min:0'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'plan_ids' => ['nullable', 'array'],
            'plan_ids.*' => ['string', 'regex:/^L[1-9][0-9]*$/'],
            'note' => ['nullable', 'string', 'max:255'],
            'all_plans' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $allowedPlanIds = array_map(static fn (array $plan): string => (string) $plan['id'], $this->localPlans->sellablePlans());
        $selectedPlanIds = array_values(array_unique(array_filter(
            array_map('strval', $validated['plan_ids'] ?? []),
            static fn (string $id): bool => in_array($id, $allowedPlanIds, true),
        )));
        if (! $request->boolean('all_plans') && $selectedPlanIds === []) {
            return back()->withErrors(['plan_ids' => 'حداقل یک پلن محلی انتخاب کنید یا گزینه همه پلن‌ها را فعال کنید.'])->withInput();
        }

        $fields = [
            'code' => $validated['code'],
            'kind' => $validated['kind'],
            'value' => (int) $validated['value'],
            'max_uses' => (int) ($validated['max_uses'] ?? 0),
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'plan_ids' => $request->boolean('all_plans') ? null : $selectedPlanIds,
            'note' => trim((string) ($validated['note'] ?? '')),
            'is_active' => $request->boolean('is_active'),
        ];

        $original = trim((string) $request->input('original_code', ''));

        try {
            if ($original !== '') {
                $this->coupons->update($original, $fields);
                if ($original !== $fields['code']) {
                    $this->couponRules->setLimit($original, null);
                }
            } else {
                $this->coupons->add($fields);
            }

            $this->couponRules->setLimit(
                $fields['code'],
                $request->filled('max_uses') ? (int) $fields['max_uses'] : null,
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()
            ->route('admin.coupons.index')
            ->with('success', 'کد تخفیف محلی ذخیره شد.');
    }

    public function toggle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'on' => ['required', 'boolean'],
        ]);

        $this->coupons->setActive($validated['code'], (bool) $validated['on']);

        return redirect()
            ->route('admin.coupons.index')
            ->with('success', 'وضعیت کد تخفیف تغییر کرد.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
        ]);

        $this->coupons->delete($validated['code']);
        $this->couponRules->setLimit($validated['code'], null);

        return redirect()
            ->route('admin.coupons.index')
            ->with('success', 'کد تخفیف محلی حذف شد.');
    }

    /** Persist a local usage cap for one seller coupon, matching v8 coupon_restrictions. */
    public function setRemoteLimit(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'coupon_code' => ['required', 'string', 'max:100'],
            'usage_limit' => ['nullable', 'integer', 'min:0'],
        ]);

        try {
            $coupon = collect($this->connectix->getCoupons())->first(
                static fn (array $item): bool => strcasecmp((string) ($item['coupon_code'] ?? ''), $validated['coupon_code']) === 0,
            );
        } catch (Throwable) {
            return back()->withErrors(['coupon_code' => 'در حال حاضر امکان بررسی کد فروشنده وجود ندارد.']);
        }

        if ($coupon === null) {
            return back()->withErrors(['coupon_code' => 'کد فروشنده معتبر نیست.']);
        }

        $rawLimit = $validated['usage_limit'] ?? null;
        $this->couponRules->setLimit(
            $validated['coupon_code'],
            $rawLimit === null || $rawLimit === '' ? null : (int) $rawLimit,
        );

        return redirect()->route('admin.coupons.index')->with('success', 'سقف استفاده کد فروشنده ذخیره شد.');
    }
}
