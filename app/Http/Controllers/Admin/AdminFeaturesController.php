<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PanelSetting;
use App\Services\Features\AutoRenewService;
use App\Services\Features\DbBackupAdminService;
use App\Services\Features\ExtraTrafficService;
use App\Services\Features\PostConfigService;
use App\Services\Features\StartEmojiAdminService;
use App\Services\Features\WelcomeCreditAdminService;
use App\Services\Panel\AdminPermissionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * ویژگیهای ویژه — brand, start emoji, welcome credit and database backup.
 *
 * Port of the fork's features/index.php. The setup lock/unlock section is
 * intentionally not ported (the installer is guarded differently here).
 */
class AdminFeaturesController extends Controller
{
    public function index(Request $request, ExtraTrafficService $extraTraffic, AutoRenewService $autoRenew, PostConfigService $postConfig): View
    {
        $actionMsg = null;
        $canDbBackup = AdminPermissionService::can($request->user('admin'), 'db_backup');

        if ($request->isMethod('post')) {
            $form = (string) $request->input('form', '');

            // The page itself is protected by `features`, but the backup
            // controls are a separate v8 permission and must not inherit that
            // broader section grant.
            if (in_array($form, ['db_backup_schedule', 'db_backup_send_now'], true) && ! $canDbBackup) {
                abort(403);
            }

            try {
                if ($form === 'brand') {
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
                }
            } catch (ValidationException $e) {
                $actionMsg = ['type' => 'error', 'text' => 'اطلاعات واردشده معتبر نیست.'];
            } catch (\Throwable $e) {
                $actionMsg = ['type' => 'error', 'text' => 'خطا در پردازش: '.$e->getMessage()];
            }
        }

        $brandName = PanelSetting::query()->where('setting_key', 'brand_name')->value('setting_value') ?: 'Airoxnet';
        $brandChannel = (string) (PanelSetting::query()->where('setting_key', 'brand_channel_url')->value('setting_value') ?? '');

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
            'canDbBackup' => $canDbBackup,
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
        ]);
    }
}
