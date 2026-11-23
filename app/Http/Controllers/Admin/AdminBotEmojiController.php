<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\AdminRole;
use App\Http\Controllers\Controller;
use App\Services\Bot\EmojiAssignmentService;
use App\Services\Bot\EmojiService;
use App\Services\Features\StartEmojiAdminService;
use App\Services\Panel\AdminPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * مدیریت ایموجی‌ها — the central emoji registry and imported premium packs.
 *
 * Port of the fork's emojis/index.php: section tabs, a per-emoji edit row
 * (fallback char + premium Custom Emoji ID), the import-pack form and the
 * star favourites on the imported packs.
 */
class AdminBotEmojiController extends Controller
{
    public function __construct(
        private readonly EmojiService $emojis,
        private readonly EmojiAssignmentService $assignments,
    ) {}

    public function index(Request $request): View
    {
        $section = (string) $request->query('section', '');

        return view('admin.emojis.index', [
            'active' => 'emojis',
            'title' => 'ایموجی‌های پرمیوم',
            'sections' => EmojiService::SECTIONS,
            'section' => $section,
            'grouped' => $this->emojis->sections(),
            'packs' => $this->emojis->packList(),
            'packEmojis' => collect($this->emojis->packList())
                ->mapWithKeys(fn (array $pack): array => [
                    $pack['set_name'] => $this->emojis->packEmojis($pack['set_name']),
                ])
                ->all(),
            'canAssignStart' => (bool) $request->user('admin')?->is_primary
                && AdminPermissionService::can($request->user('admin'), 'features'),
            'canManageEmojis' => (bool) $request->user('admin')?->is_primary
                && $request->user('admin')?->role === AdminRole::Admin
                && AdminPermissionService::can($request->user('admin'), 'emojis'),
            'startEmoji' => StartEmojiAdminService::get(),
        ]);
    }

    /**
     * One emoji's save (create or update by key) — the per-card form and the
     * «تعریف کلید جدید» form both land here.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'emoji_key' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:190'],
            'section' => ['required', 'string', 'max:64'],
            'emoji_char' => ['required', 'string', 'max:32'],
            'custom_emoji_id' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $this->emojis->upsert(
            $validated['emoji_key'],
            $validated['name'],
            $validated['section'],
            $validated['emoji_char'],
            (string) ($validated['custom_emoji_id'] ?? ''),
            (string) ($validated['description'] ?? ''),
        );

        return back()
            ->with('success', 'ایموجی با موفقیت ذخیره شد.')
            ->withFragment('emoji-card-'.$validated['emoji_key']);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'emoji_key' => ['required', 'string', 'max:64'],
        ]);

        $deleted = $this->emojis->delete($validated['emoji_key']);

        return back()->with($deleted ? 'success' : 'error', $deleted ? 'ایموجی با موفقیت حذف شد.' : 'خطا در حذف ایموجی.');
    }

    /**
     * The import-pack form: one row of a premium sticker set, keyed by its
     * custom_emoji_id. Re-importing the same id refreshes the row.
     */
    public function importPack(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'set_name' => ['required', 'string', 'max:190'],
            'custom_emoji_id' => ['required', 'string', 'max:100'],
            'emoji_char' => ['required', 'string', 'max:32'],
        ]);

        $this->emojis->importPack(
            $validated['set_name'],
            $validated['custom_emoji_id'],
            $validated['emoji_char'],
        );

        return back()->with('success', 'پک ایموجی وارد شد. شناسه‌ها را می‌توانید در فرم هر کلید جای‌گذاری کنید.');
    }

    /**
     * The star toggle on one imported emoji.
     */
    public function toggleFavorite(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'custom_emoji_id' => ['required', 'string', 'max:100'],
        ]);

        $state = $this->emojis->toggleFavorite($validated['custom_emoji_id']);

        if ($state === null) {
            return back()->with('error', 'این ایموجی در پک‌های وارد‌شده پیدا نشد.');
        }

        return back()->with('success', $state ? 'به علاقه‌مندی‌ها اضافه شد.' : 'از علاقه‌مندی‌ها حذف شد.');
    }

    /**
     * Remove a whole imported pack from the picker.
     */
    public function destroyPack(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'set_name' => ['required', 'string', 'max:190'],
        ]);

        $deleted = $this->emojis->deletePack($validated['set_name']);

        return back()->with($deleted ? 'success' : 'error', $deleted ? 'پک از لیست انتخاب حذف شد.' : 'پک پیدا نشد.');
    }

    public function assignmentStatus(Request $request): JsonResponse
    {
        $this->requirePrimaryAdmin($request);

        return response()->json(['pending' => $this->assignments->pending()]);
    }

    public function assignmentBegin(Request $request): JsonResponse
    {
        $this->requirePrimaryAdmin($request);
        $data = $request->validate(['target' => ['required', 'string', 'max:80']]);
        $permission = match (true) {
            $data['target'] === 'start' => 'features',
            str_starts_with($data['target'], 'key:') => 'emojis',
            str_starts_with($data['target'], 'button:') => 'buttons',
            default => null,
        };
        abort_if($permission === null || ! AdminPermissionService::can($request->user('admin'), $permission), 403);

        try {
            return response()->json($this->assignments->begin($data['target']));
        } catch (\Throwable) {
            return response()->json(['ok' => false, 'message' => 'ارسال درخواست به تلگرام ناموفق بود. چت ادمین و تنظیمات ربات را بررسی کنید.'], 502);
        }
    }

    public function assignmentWait(Request $request): JsonResponse
    {
        $this->requirePrimaryAdmin($request);
        $data = $request->validate([
            'mode' => ['nullable', 'in:emoji,text'],
            'save' => ['required_if:mode,text', 'nullable', 'string', 'max:80'],
        ]);
        if (($data['mode'] ?? 'emoji') === 'text') {
            $save = (string) $data['save'];
            $permission = match (true) {
                str_starts_with($save, 'msg:') => 'features',
                str_starts_with($save, 'crypto:') => 'crypto',
                str_starts_with($save, 'cplan:') => 'custom_plan',
                in_array($save, ['pcfg:text', 'wcredit:message'], true) => 'features',
                $save === 'winback:message_text' => 'winback',
                in_array($save, ['none', 'htmlnone'], true) => 'dashboard',
                default => null,
            };
            abort_if($permission === null || ! AdminPermissionService::can($request->user('admin'), $permission), 403);
        }
        try {
            return response()->json(($data['mode'] ?? 'emoji') === 'text'
                ? $this->assignments->beginText((string) $data['save'])
                : $this->assignments->beginInbox());
        } catch (\Throwable) {
            return response()->json(['ok' => false, 'message' => 'ارسال درخواست به تلگرام ناموفق بود. چت ادمین و تنظیمات ربات را بررسی کنید.'], 502);
        }
    }

    public function assignmentCancel(Request $request): JsonResponse
    {
        $this->requirePrimaryAdmin($request);

        return response()->json($this->assignments->cancel());
    }

    public function assignmentPoll(Request $request): JsonResponse
    {
        $this->requirePrimaryAdmin($request);
        $data = $request->validate(['token' => ['required', 'regex:/^[A-Za-z0-9]{32}$/']]);

        return response()->json($this->assignments->poll($data['token']));
    }

    public function assignmentPreview(Request $request): JsonResponse
    {
        $this->requirePrimaryAdmin($request);
        $data = $request->validate(['custom_emoji_id' => ['required', 'regex:/^\d{1,100}$/'], 'emoji_char' => ['nullable', 'string', 'max:32'], 'title' => ['nullable', 'string', 'max:190']]);

        try {
            return response()->json($this->assignments->preview($data['custom_emoji_id'], (string) ($data['emoji_char'] ?? '⭐'), (string) ($data['title'] ?? '')));
        } catch (\Throwable) {
            return response()->json(['ok' => false, 'message' => 'پیش‌نمایش تلگرام ناموفق بود؛ مالک ربات باید Premium یا username واجد شرایط داشته باشد.'], 502);
        }
    }

    public function assignmentPreviewPack(Request $request): JsonResponse
    {
        $this->requirePrimaryAdmin($request);
        abort_unless(AdminPermissionService::can($request->user('admin'), 'emojis'), 403);
        $data = $request->validate(['set_name' => ['required', 'string', 'max:190']]);

        try {
            return response()->json($this->assignments->previewPack($data['set_name']));
        } catch (\Throwable) {
            return response()->json(['ok' => false, 'message' => 'ارسال پیش‌نمایش پک به تلگرام ناموفق بود؛ دسترسی ربات و Premium مالک را بررسی کنید.'], 502);
        }
    }

    public function assignmentClear(Request $request): JsonResponse
    {
        $this->requirePrimaryAdmin($request);
        $data = $request->validate([
            'target' => ['nullable', 'string', 'max:80'],
            'emoji_key' => ['nullable', 'string', 'max:64', 'required_without:target'],
        ]);
        $target = (string) ($data['target'] ?? ('key:'.$data['emoji_key']));
        $permission = match (true) {
            $target === 'start' => 'features',
            str_starts_with($target, 'key:') => 'emojis',
            str_starts_with($target, 'button:') => 'buttons',
            $target === 'inbox' => 'dashboard',
            default => null,
        };
        abort_if($permission === null || ! AdminPermissionService::can($request->user('admin'), $permission), 403);
        $ok = $this->assignments->clearTarget($target);

        return response()->json(['ok' => $ok, 'message' => $ok ? 'شناسه پرمیوم پاک شد.' : 'مقصد ایموجی پیدا نشد.']);
    }

    public function importFromTelegram(Request $request): JsonResponse
    {
        $this->requirePrimaryAdmin($request);
        abort_unless(AdminPermissionService::can($request->user('admin'), 'emojis'), 403);
        $data = $request->validate(['custom_emoji_ids' => ['required', 'array', 'min:1', 'max:200'], 'custom_emoji_ids.*' => ['required', 'regex:/^\d{1,100}$/']]);

        return response()->json($this->assignments->importPacksFromEmojiIds($data['custom_emoji_ids']));
    }

    private function requirePrimaryAdmin(Request $request): void
    {
        abort_unless((bool) $request->user('admin')?->is_primary, 403);
    }
}
