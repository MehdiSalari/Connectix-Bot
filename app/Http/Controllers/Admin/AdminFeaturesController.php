<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PanelSetting;
use App\Services\Admin\TwoFactorAuth;
use App\Services\Features\AutoRenewService;
use App\Services\Features\DbBackupAdminService;
use App\Services\Features\DbRestoreAdminService;
use App\Services\Features\ExtraTrafficService;
use App\Services\Features\FilesBackupAdminService;
use App\Services\Features\PostConfigService;
use App\Services\Features\StartEmojiAdminService;
use App\Services\Features\WelcomeCreditAdminService;
use App\Services\Panel\AdminPermissionService;
use App\Services\Plan\PlanService;
use App\Services\Plan\PlanVisibilityService;
use App\Services\Setup\SetupUnlockService;
use App\Services\Telegram\TicketButtonService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * ویژگیهای ویژه — brand, start emoji, welcome credit and database backup.
 *
 * Port of the fork's features/index.php, including the primary-admin-only
 * temporary installer unlock.
 */
class AdminFeaturesController extends Controller
{
    public function index(Request $request, ExtraTrafficService $extraTraffic, AutoRenewService $autoRenew, PostConfigService $postConfig, TicketButtonService $ticketButton, SetupUnlockService $setupUnlock, PlanService $plans, PlanVisibilityService $planVisibility): View|RedirectResponse
    {
        $actionMsg = null;
        $canDbBackup = AdminPermissionService::can($request->user('admin'), 'db_backup');
        $admin = $request->user('admin');
        $canUnlockSetup = $admin !== null && $admin->isAdmin() && (bool) $admin->is_primary;

        if ($request->isMethod('post')) {
            $form = (string) $request->input('form', '');

            if ($form === 'setup_unlock') {
                abort_unless($canUnlockSetup, 403);
            }

            // The page itself is protected by `features`, but the backup
            // controls are a separate v8 permission and must not inherit that
            // broader section grant.
            if (in_array($form, ['db_backup_schedule', 'db_backup_send_now', 'files_backup_send_now'], true) && ! $canDbBackup) {
                abort(403);
            }

            try {
                if ($form === 'setup_unlock') {
                    $setupUnlock->grantAdmin($request, (int) $admin->getKey());

                    return redirect()->route('setup.index')
                        ->with('status', 'راه‌انداز نصب برای ۱۵ دقیقه در همین مرورگر باز شد.');
                } elseif ($form === 'hidden_plans') {
                    $validated = $request->validate([
                        'listed' => ['required', 'array', 'min:1', 'max:2000'],
                        'listed.*' => ['required', 'string', 'max:128'],
                        'hidden' => ['sometimes', 'array', 'max:2000'],
                        'hidden.*' => ['required', 'string', 'max:128'],
                    ]);
                    $saved = $planVisibility->saveListed($validated['listed'], $validated['hidden'] ?? []);
                    $actionMsg = $saved
                        ? ['type' => 'success', 'text' => 'وضعیت نمایش پلن‌ها ذخیره شد.']
                        : ['type' => 'error', 'text' => 'ذخیره وضعیت پلن‌ها ناموفق بود؛ تنظیمات قبلی حفظ شدند.'];
                } elseif ($form === 'brand') {
                    $validated = $request->validate([
                        'brand_name' => ['nullable', 'string', 'max:60'],
                        'brand_channel_url' => ['nullable', 'string', 'max:200'],
                    ]);

                    $name = trim((string) ($validated['brand_name'] ?? ''));
                    PanelSetting::query()->updateOrInsert(
                        ['setting_key' => 'brand_name'],
                        ['setting_value' => $name !== '' ? $name : 'Airoxnet']
                    );
                    PanelSetting::query()->updateOrInsert(
                        ['setting_key' => 'brand_channel_url'],
                        ['setting_value' => trim((string) ($validated['brand_channel_url'] ?? ''))]
                    );

                    $actionMsg = ['type' => 'success', 'text' => 'تنظیمات برند ذخیره شد.'];
                } elseif ($form === 'start_emoji') {
                    $validated = $request->validate([
                        'emoji_enabled' => ['nullable', 'boolean'],
                        'emoji_char' => ['nullable', 'string', 'max:8'],
                        'custom_emoji_id' => ['nullable', 'string', 'max:32'],
                    ]);

                    StartEmojiAdminService::save([
                        'enabled' => ! empty($validated['emoji_enabled']),
                        'emoji_char' => $validated['emoji_char'] ?? '',
                        'custom_emoji_id' => $validated['custom_emoji_id'] ?? '',
                    ]);

                    $actionMsg = ['type' => 'success', 'text' => 'تنظیمات ایموجی استارت ذخیره شد.'];
                } elseif ($form === 'welcome_credit') {
                    $validated = $request->validate([
                        'wc_enabled' => ['nullable', 'boolean'],
                        'wc_amount' => ['nullable', 'string'],
                        'wc_starts_at' => ['nullable', 'string'],
                        'wc_ends_at' => ['nullable', 'string'],
                        'wc_notify' => ['nullable', 'boolean'],
                        'wc_message' => ['nullable', 'string', 'max:500'],
                    ]);

                    WelcomeCreditAdminService::save([
                        'enabled' => ! empty($validated['wc_enabled']),
                        'amount' => $validated['wc_amount'] ?? 0,
                        'starts_at' => $validated['wc_starts_at'] ?? '',
                        'ends_at' => $validated['wc_ends_at'] ?? '',
                        'notify' => ! empty($validated['wc_notify']),
                        'message' => $validated['wc_message'] ?? '',
                    ]);

                    $actionMsg = ['type' => 'success', 'text' => 'کمپین اعتبار خوشآمدگویی ذخیره شد.'];
                } elseif ($form === 'db_backup_schedule') {
                    $validated = $request->validate([
                        'bk_enabled' => ['nullable', 'boolean'],
                        'bk_frequency' => ['nullable', 'in:daily,weekly'],
                        'bk_time' => ['nullable', 'string'],
                        'bk_weekday' => ['nullable', 'integer', 'min:1', 'max:7'],
                        'bk_target' => ['nullable', 'in:admin_id,admin_id_2,admin_id_3,admin2,admin3,custom'],
                        'bk_custom_chat_id' => ['nullable', 'string', 'max:32'],
                    ]);

                    DbBackupAdminService::save([
                        'enabled' => ! empty($validated['bk_enabled']),
                        'frequency' => $validated['bk_frequency'] ?? 'daily',
                        'time' => $validated['bk_time'] ?? '03:00',
                        'weekday' => $validated['bk_weekday'] ?? 1,
                        'target' => $validated['bk_target'] ?? 'admin_id',
                        'custom_chat_id' => $validated['bk_custom_chat_id'] ?? '',
                    ]);

                    $actionMsg = ['type' => 'success', 'text' => 'زمان‌بندی ارسال خودکار بکاپ ذخیره شد.'];
                } elseif ($form === 'db_backup_send_now') {
                    $result = DbBackupAdminService::sendNow();
                    $actionMsg = $result['ok']
                        ? ['type' => 'success', 'text' => 'بکاپ ساخته و ارسال شد.']
                        : ['type' => 'error', 'text' => 'بکاپ ساخته شد؛ '.($result['error'] ?? 'ارسال انجام نشد.')];
                } elseif ($form === 'extra_traffic') {
                    $validated = $request->validate([
                        'xtra_enabled' => ['nullable', 'boolean'],
                        'xtra_packs' => ['nullable', 'array', 'max:8'],
                        'xtra_packs.*.gb' => ['nullable', 'numeric', 'min:0', 'max:10000'],
                        'xtra_packs.*.price' => ['nullable', 'string', 'max:20'],
                    ]);
                    $error = $extraTraffic->saveSettings(
                        ! empty($validated['xtra_enabled']),
                        $validated['xtra_packs'] ?? [],
                    );
                    $actionMsg = $error === null
                        ? ['type' => 'success', 'text' => 'تنظیمات حجم اضافه ذخیره شد.']
                        : ['type' => 'error', 'text' => $error];
                } elseif ($form === 'extra_traffic_resolve') {
                    $validated = $request->validate([
                        'order_id' => ['required', 'integer', 'min:1'],
                        'resolution' => ['required', 'in:applied,refund'],
                    ]);
                    $order = $extraTraffic->resolveManualReview((int) $validated['order_id'], $validated['resolution']);
                    $actionMsg = [
                        'type' => 'success',
                        'text' => $order->status === 'applied'
                            ? 'سفارش پس از تأیید اپراتور موفق ثبت شد.'
                            : 'سفارش پس از تأیید عدم اعمال روی پنل بازپرداخت شد.',
                    ];
                } elseif ($form === 'auto_renew') {
                    $validated = $request->validate([
                        'autorenew_enabled' => ['nullable', 'boolean'],
                        'autorenew_lead_hours' => ['required', 'integer', 'min:1', 'max:168'],
                    ]);
                    $autoRenew->saveSettings(! empty($validated['autorenew_enabled']), (int) $validated['autorenew_lead_hours']);
                    $actionMsg = ['type' => 'success', 'text' => 'تنظیمات تمدید خودکار ذخیره شد.'];
                } elseif ($form === 'post_config') {
                    $validated = $request->validate([
                        'post_enabled' => ['nullable', 'boolean'],
                        'post_text' => ['nullable', 'string', 'max:3500'],
                        'post_on_buy' => ['nullable', 'boolean'],
                        'post_on_renew' => ['nullable', 'boolean'],
                        'post_on_test' => ['nullable', 'boolean'],
                        'post_buttons' => ['nullable', 'array', 'max:12'],
                        'post_buttons.*' => ['nullable', 'array', 'max:4'],
                        'post_buttons.*.*.text' => ['nullable', 'string', 'max:60'],
                        'post_buttons.*.*.url' => ['nullable', 'string', 'max:512'],
                        'post_buttons.*.*.color' => ['nullable', 'in:primary,success,danger,none'],
                        'post_buttons.*.*.icon' => ['nullable', 'regex:/^\d{1,32}$/'],
                    ]);
                    $postConfig->saveSettings([
                        'enabled' => ! empty($validated['post_enabled']),
                        'text' => $validated['post_text'] ?? '',
                        'on_buy' => ! empty($validated['post_on_buy']),
                        'on_renew' => ! empty($validated['post_on_renew']),
                        'on_test' => ! empty($validated['post_on_test']),
                        'buttons' => $validated['post_buttons'] ?? [],
                    ]);
                    $actionMsg = ['type' => 'success', 'text' => 'تنظیمات پیام پس از خرید ذخیره شد.'];
                } elseif ($form === 'post_config_sample') {
                    $chatId = (string) ($request->user('admin')?->chat_id ?? '');
                    $sent = $chatId !== '' && $postConfig->sendSample($chatId);
                    $actionMsg = $sent
                        ? ['type' => 'success', 'text' => 'پیام نمونه برای حساب مدیر ارسال شد.']
                        : ['type' => 'error', 'text' => 'ارسال نمونه انجام نشد؛ متن و تنظیمات پیام را بررسی کنید.'];
                } elseif ($form === 'ticket_button') {
                    $validated = $request->validate([
                        'ticket_button_enabled' => ['nullable', 'boolean'],
                        'ticket_button_label' => ['nullable', 'string', 'max:60'],
                    ]);
                    $saved = $ticketButton->save(
                        ! empty($validated['ticket_button_enabled']),
                        (string) ($validated['ticket_button_label'] ?? ''),
                    );
                    $actionMsg = $saved
                        ? ['type' => 'success', 'text' => 'تنظیمات دکمه ارسال تیکت ذخیره شد.']
                        : ['type' => 'error', 'text' => 'ذخیره تنظیمات دکمه تیکت انجام نشد.'];
                } elseif ($form === 'files_backup_send_now') {
                    $result = FilesBackupAdminService::sendNow();
                    $actionMsg = $result['ok']
                        ? ['type' => 'success', 'text' => 'آرشیو فایل‌ها برای گیرنده بکاپ ارسال شد.']
                        : ['type' => 'error', 'text' => $result['error'] ?? 'ارسال آرشیو فایل‌ها ناموفق بود.'];
                }
            } catch (ValidationException $e) {
                $actionMsg = ['type' => 'error', 'text' => 'اطلاعات واردشده معتبر نیست.'];
            } catch (\Throwable $e) {
                $actionMsg = ['type' => 'error', 'text' => 'خطا در پردازش: '.$e->getMessage()];
            }
        }

        $brandName = PanelSetting::query()->where('setting_key', 'brand_name')->value('setting_value') ?: 'Airoxnet';
        $brandChannel = (string) (PanelSetting::query()->where('setting_key', 'brand_channel_url')->value('setting_value') ?? '');
        $planListAll = array_values(array_filter(
            $plans->allPlans(),
            static fn (array $plan): bool => isset($plan['id']) && ($plan['type'] ?? 'Premium') !== 'Free',
        ));

        return view('admin.features.index', [
            'active' => 'features',
            'title' => 'ویژگیهای ویژه',
            'actionMsg' => $actionMsg,
            'brandName' => $brandName,
            'brandChannel' => $brandChannel,
            'startEmoji' => StartEmojiAdminService::get(),
            'welcomeCredit' => WelcomeCreditAdminService::get(),
            'welcomeCreditStats' => WelcomeCreditAdminService::stats(),
            'backup' => DbBackupAdminService::get(),
            'dbBackupManifest' => $canDbBackup ? DbBackupAdminService::latestManifest() : null,
            'canDbBackup' => $canDbBackup,
            'canUnlockSetup' => $canUnlockSetup,
            'canRestoreDb' => $canDbBackup && (bool) $request->user('admin')?->is_primary,
            'canRestoreFiles' => $canDbBackup && (bool) $request->user('admin')?->is_primary,
            'dbRestorePending' => $canDbBackup && $request->session()->has('db_restore_token')
                ? DbRestoreAdminService::pending((string) $request->session()->get('db_restore_token'), (int) $request->user('admin')->getKey()) : null,
            'filesRestorePending' => $canDbBackup && $request->session()->has('files_restore_token')
                ? FilesBackupAdminService::pendingRestore((string) $request->session()->get('files_restore_token'), (int) $request->user('admin')->getKey()) : null,
            'extraTraffic' => [
                'enabled' => $extraTraffic->enabled(),
                'packs' => $extraTraffic->packs(),
                ...$extraTraffic->recent(30),
            ],
            'autoRenew' => [
                'enabled' => $autoRenew->available(),
                'lead_hours' => $autoRenew->leadHours(),
                ...$autoRenew->stats(),
            ],
            'postConfig' => $postConfig->settings(),
            'ticketButton' => $ticketButton->settings(),
            'hiddenPlanIds' => $planVisibility->ids(),
            'planListAll' => $planListAll,
        ]);
    }

    public function downloadFilesBackup(Request $request): BinaryFileResponse
    {
        abort_unless(AdminPermissionService::can($request->user('admin'), 'db_backup'), 403);

        try {
            $archive = FilesBackupAdminService::buildZip();
        } catch (\Throwable) {
            abort(500, 'ساخت آرشیو بکاپ فایل‌ها ناموفق بود.');
        }

        $response = response()->download($archive['path'], $archive['name'])->deleteFileAfterSend(true);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    public function analyzeDbRestore(Request $request)
    {
        $admin = $request->user('admin');
        abort_unless(AdminPermissionService::can($admin, 'db_backup') && (bool) $admin?->is_primary, 403);
        $request->validate(['backup' => ['required', 'file', 'max:524288']]);
        $upload = $request->file('backup');
        try {
            $staged = DbRestoreAdminService::stage($upload->getRealPath(), $upload->getClientOriginalName(), (int) $admin->getKey());
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (\Throwable) {
            return back()->with('error', 'اعتبارسنجی فایل دیتابیس ناموفق بود.');
        }
        $old = (string) $request->session()->pull('db_restore_token', '');
        if ($old !== '') {
            DbRestoreAdminService::discard($old);
        }
        $request->session()->put('db_restore_token', $staged['token']);

        return redirect()->route('admin.features.index')->with('status', 'فایل SQL اعتبارسنجی شد؛ جدول‌های موردنظر را انتخاب کنید.');
    }

    public function applyDbRestore(Request $request)
    {
        $admin = $request->user('admin');
        abort_unless(AdminPermissionService::can($admin, 'db_backup') && (bool) $admin?->is_primary, 403);
        $validated = $request->validate([
            'tables' => ['required', 'array', 'min:1', 'max:5000'],
            'tables.*' => ['required', 'string', 'max:128'],
            'current_password' => ['required', 'string', 'max:255'],
            'totp_code' => ['nullable', 'string', 'max:32'],
            'confirm_text' => ['required', 'in:RESTORE'],
            'understand' => ['accepted'],
        ]);
        abort_unless(Hash::check($validated['current_password'], (string) $admin->password), 422, 'رمز عبور نادرست است.');
        if ((bool) $admin->totp_enabled) {
            $code = (string) ($validated['totp_code'] ?? '');
            $valid = TwoFactorAuth::verifyCode((string) $admin->totp_secret, $code)
                || TwoFactorAuth::verifyAndConsumeBackupCode($admin, $code);
            abort_unless($valid, 422, 'کد دومرحله‌ای معتبر نیست.');
        }
        $token = (string) $request->session()->get('db_restore_token', '');
        $pending = DbRestoreAdminService::pending($token, (int) $admin->getKey());
        abort_unless($pending !== null, 422, 'فایل موقت منقضی شده است؛ دوباره آپلود کنید.');
        try {
            $result = DbRestoreAdminService::restore($pending['path'], $pending['catalog'], $validated['tables']);
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (\Throwable) {
            return back()->with('error', 'بازگردانی دیتابیس پیش از تکمیل متوقف شد. نسخه ایمنی را بررسی کنید.');
        }
        DbRestoreAdminService::discard($token);
        $request->session()->forget('db_restore_token');

        return redirect()->route('admin.features.index')->with($result['ok'] ? 'status' : 'error', $result['ok']
            ? 'بازگردانی جدول‌های انتخاب‌شده انجام شد؛ نسخه ایمنی: '.$result['snapshot']['name']
            : 'بازگردانی انجام نشد. '.(! empty($result['rolled_back']) ? 'نسخه ایمنی بازیابی شد.' : 'وضعیت نسخه ایمنی را بررسی کنید.'));
    }

    public function analyzeFilesRestore(Request $request)
    {
        $admin = $request->user('admin');
        abort_unless(AdminPermissionService::can($admin, 'db_backup') && (bool) $admin?->is_primary, 403);
        $request->validate(['archive' => ['required', 'file', 'max:262144']]);
        $upload = $request->file('archive');
        try {
            $staged = FilesBackupAdminService::stageRestore($upload->getRealPath(), $upload->getClientOriginalName(), (int) $admin->getKey());
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (\Throwable) {
            return back()->with('error', 'اعتبارسنجی آرشیو فایل‌ها ناموفق بود.');
        }
        $old = (string) $request->session()->pull('files_restore_token', '');
        if ($old !== '') {
            FilesBackupAdminService::discardRestore($old);
        }
        $request->session()->put('files_restore_token', $staged['token']);

        return redirect()->route('admin.features.index')->with('status', 'آرشیو فایل‌ها اعتبارسنجی شد؛ فایل‌های موردنظر را انتخاب کنید.');
    }

    public function applyFilesRestore(Request $request)
    {
        $admin = $request->user('admin');
        abort_unless(AdminPermissionService::can($admin, 'db_backup') && (bool) $admin?->is_primary, 403);
        $validated = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20000'],
            'files.*' => ['required', 'string', 'max:512'],
            'current_password' => ['required', 'string', 'max:255'],
            'totp_code' => ['nullable', 'string', 'max:32'],
            'confirm_text' => ['required', 'in:RESTORE FILES'],
            'understand' => ['accepted'],
        ]);
        abort_unless(Hash::check($validated['current_password'], (string) $admin->password), 422, 'رمز عبور نادرست است.');
        if ((bool) $admin->totp_enabled) {
            $code = (string) ($validated['totp_code'] ?? '');
            $valid = TwoFactorAuth::verifyCode((string) $admin->totp_secret, $code)
                || TwoFactorAuth::verifyAndConsumeBackupCode($admin, $code);
            abort_unless($valid, 422, 'کد دومرحله‌ای معتبر نیست.');
        }
        $token = (string) $request->session()->get('files_restore_token', '');
        $pending = FilesBackupAdminService::pendingRestore($token, (int) $admin->getKey());
        abort_unless($pending !== null, 422, 'آرشیو موقت منقضی شده است؛ دوباره آپلود کنید.');
        try {
            $result = FilesBackupAdminService::restoreSelected($pending['path'], $pending['catalog'], $validated['files']);
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (\Throwable) {
            return back()->with('error', 'بازیابی فایل‌ها پیش از تکمیل متوقف شد. نسخه ایمنی را بررسی کنید.');
        }
        FilesBackupAdminService::discardRestore($token);
        $request->session()->forget('files_restore_token');

        return redirect()->route('admin.features.index')->with($result['ok'] ? 'status' : 'error', $result['ok']
            ? 'فایل‌های انتخاب‌شده بازیابی شدند. نسخه ایمنی: '.$result['snapshot']
            : 'بازیابی فایل‌ها ناموفق بود. '.(! empty($result['rolled_back']) ? 'فایل‌های قبلی بازیابی شدند.' : 'بازیابی خودکار کامل نشد.'));
    }
}
