<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Features\GiftService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminGiftController extends Controller
{
    public function __construct(private readonly GiftService $gifts) {}

    public function index(Request $request): View
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));
        $listing = $this->gifts->adminList($status, $search, 200);

        return view('admin.gifts.index', [
            'active' => 'gifts',
            'title' => 'کدهای هدیه',
            'settings' => $this->gifts->settings(),
            'stats' => $this->gifts->adminStats(),
            'plans' => $this->gifts->adminPlans(),
            'gifts' => $listing['rows'],
            'total' => $listing['total'],
            'status' => $status,
            'search' => $search,
            'flash' => session('gift_flash'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $action = (string) $request->input('action', '');
        try {
            if ($action === 'settings') {
                $validated = $request->validate([
                    'enabled' => ['nullable', 'boolean'],
                    'expire_days' => ['required', 'integer', 'min:0', 'max:3650'],
                    'intro_text' => ['nullable', 'string', 'max:600'],
                    'share_text' => ['nullable', 'string', 'max:1200'],
                    'allow_message' => ['nullable', 'boolean'],
                    'excluded_present' => ['required', 'in:1'],
                    'excluded' => ['nullable', 'array', 'max:200'],
                    'excluded.*' => ['string', 'max:64'],
                ]);
                $this->gifts->saveSettings($validated);
                $message = 'تنظیمات کد هدیه ذخیره شد.';
            } elseif ($action === 'issue') {
                $validated = $request->validate([
                    'plan_id' => ['required', 'string', 'max:64'],
                    'count' => ['required', 'integer', 'min:1', 'max:100'],
                    'note' => ['nullable', 'string', 'max:250'],
                    'expire_days' => ['required', 'integer', 'min:0', 'max:3650'],
                ]);
                [$ok, $message, $codes] = $this->gifts->adminCreate(
                    $validated['plan_id'],
                    (int) $validated['count'],
                    (string) ($validated['note'] ?? ''),
                    (int) $validated['expire_days'],
                );
                if (! $ok) {
                    return back()->with('gift_flash', ['type' => 'error', 'text' => $message]);
                }
                if ($ok) {
                    $message .= ' کدها: '.implode('، ', $codes);
                }
            } elseif ($action === 'cancel') {
                $validated = $request->validate([
                    'gift_id' => ['required', 'integer', 'min:1'],
                    'refund' => ['nullable', 'boolean'],
                ]);
                [$ok, $message] = $this->gifts->cancelCode((int) $validated['gift_id'], ! empty($validated['refund']));
                if (! $ok) {
                    return back()->with('gift_flash', ['type' => 'error', 'text' => $message]);
                }
            } elseif ($action === 'resolve') {
                $validated = $request->validate([
                    'gift_id' => ['required', 'integer', 'min:1'],
                    'resolution' => ['required', 'in:complete,release,refund'],
                    'client_id' => ['nullable', 'string', 'max:100'],
                ]);
                [$ok, $message] = $this->gifts->resolveManualReview(
                    (int) $validated['gift_id'],
                    $validated['resolution'],
                    $validated['client_id'] ?? null,
                );
                if (! $ok) {
                    return back()->with('gift_flash', ['type' => 'error', 'text' => $message]);
                }
            } else {
                return back()->with('gift_flash', ['type' => 'error', 'text' => 'عملیات نامعتبر است.']);
            }

            return back()->with('gift_flash', ['type' => 'success', 'text' => $message]);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            Log::error('Admin gift action failed.', ['action' => $action, 'exception' => class_basename($exception)]);

            return back()->with('gift_flash', ['type' => 'error', 'text' => 'خطا در اجرای عملیات کد هدیه. وضعیت کیف پول و کد را دوباره بررسی کنید.']);
        }
    }
}
