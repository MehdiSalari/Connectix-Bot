<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Gateways\GatewayConfigService;
use App\Services\Gateways\GatewayReportService;
use App\Services\Gateways\OnlineGatewayService;
use App\Services\Gateways\PublicSalesChannelService;
use App\Services\Panel\PanelSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * درگاه‌های پرداخت — the online payment gateway configuration.
 *
 * Port of the fork's gateways/index.php admin form: one card per gateway row
 * with its key, sandbox flag, minimum amount and the active toggle, plus the
 * USD rate only for the driver that prices orders in dollars, plus the
 * TetraPay-specific webhook and return-mode options.
 */
class AdminGatewayController extends Controller
{
    public function __construct(
        private readonly GatewayConfigService $gateways,
        private readonly OnlineGatewayService $onlineGateways,
    ) {}

    public function index(): View
    {
        $rows = $this->gateways->list();

        return view('admin.gateways.index', [
            'appName' => app(PanelSettingsService::class)->appName(),
            'drivers' => $this->gateways->supportedDrivers(),
            'gateways' => $rows,
            'keyLabels' => [
                'zarinpal' => 'مرچنت‌کد (Merchant ID)',
                'nextpay' => 'کلید API (api_key)',
                'nowpayments' => 'کلید API (API Key)',
                'tetraminator' => 'کلید API (X-API-KEY)',
                'tetrapay' => 'کلید API (Bearer Token)',
            ],
            'hints' => [
                'zarinpal' => 'مرچنت‌کد ۳۶ کاراکتری از پنل زرین‌پال.',
                'nextpay' => 'کلید API از پنل نکست‌پی (nextpay.org).',
                'nowpayments' => 'API Key از پنل NOWPayments. مبلغ به دلار حساب می‌شود، پس «نرخ دلار (تومان)» الزامی است.',
                'tetraminator' => 'کلید API از پنل تترامینیتور. مبلغ به تومان ارسال می‌شود؛ حداقل ۵۰٬۰۰۰ و حداکثر ۱۰٬۰۰۰٬۰۰۰ تومان.',
                'tetrapay' => 'کلید API از پنل تتراپی. مبلغ به ریال ارسال می‌شود و نتیجه فقط با Verify سمت سرور معتبر است.',
            ],
            'publicSales' => app(PublicSalesChannelService::class)->settings(),
            'publicSalesSlots' => PublicSalesChannelService::slots(),
            'gatewayReport' => app(GatewayReportService::class)->settingsView(),
            'gatewayOptions' => $this->onlineGateways->gatewayOptions(),
            'cardToCardEnabled' => app(PanelSettingsService::class)->flag('connectix_bot.card_to_card_enabled', 'card_to_card_enabled', true),
            'couponFirstEnabled' => app(PanelSettingsService::class)->flag('connectix_bot.coupon_first', 'coupon_first', true),
        ]);
    }

    public function updatePaymentOptions(Request $request): RedirectResponse
    {
        $request->validate([
            'card_to_card_enabled' => ['nullable', 'boolean'],
            'coupon_first' => ['nullable', 'boolean'],
        ]);

        app(PanelSettingsService::class)->saveOverrides([
            'card_to_card_enabled' => $request->boolean('card_to_card_enabled') ? '1' : '0',
            'coupon_first' => $request->boolean('coupon_first') ? '1' : '0',
        ]);

        return redirect()->route('admin.gateways.index')->with('success', 'تنظیمات نمایش روش‌های پرداخت ذخیره شد.');
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'gateway_name' => ['required', Rule::in(array_keys(GatewayConfigService::DRIVERS))],
            'title' => ['nullable', 'string', 'max:190'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'merchant_id' => ['nullable', 'string', 'max:190'],
            'secret_key' => ['nullable', 'string', 'max:500'],
            'min_amount' => ['nullable', 'numeric', 'min:0'],
            'usd_rate_toman' => ['nullable', 'integer', 'min:0'],
            'config_json' => ['nullable', 'string'],
            'tetrapay_mode' => ['nullable', Rule::in(['site', 'bot'])],
            'tetrapay_webhook_secret' => ['nullable', 'string', 'max:500'],
            'tetrapay_send_phone' => ['nullable', 'boolean'],
            'sandbox' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $fields = [
            'title' => $validated['title'] ?? null,
            'api_key' => $validated['api_key'] ?? null,
            'merchant_id' => $validated['merchant_id'] ?? null,
            'secret_key' => $validated['secret_key'] ?? null,
            'sandbox' => $request->boolean('sandbox'),
            'is_active' => $request->boolean('is_active'),
            'min_amount' => (float) ($validated['min_amount'] ?? 0),
        ];

        if ($validated['gateway_name'] === 'nowpayments') {
            $fields['usd_rate_toman'] = (int) ($validated['usd_rate_toman'] ?? 0);
        }

        if ($validated['gateway_name'] === 'tetrapay') {
            $fields['tetrapay_mode'] = $validated['tetrapay_mode'] ?? 'site';
            $fields['tetrapay_send_phone'] = $request->boolean('tetrapay_send_phone');

            if (filled($validated['tetrapay_webhook_secret'] ?? null)) {
                $fields['tetrapay_webhook_secret'] = $validated['tetrapay_webhook_secret'];
            }
        }

        try {
            $this->gateways->save($validated['gateway_name'], $fields);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()
            ->route('admin.gateways.index')
            ->with('success', 'تنظیمات درگاه با موفقیت ذخیره شد.');
    }

    public function toggle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'gateway_name' => ['required', Rule::in(array_keys(GatewayConfigService::DRIVERS))],
            'active' => ['required', 'boolean'],
        ]);

        try {
            $this->gateways->toggle($validated['gateway_name'], (bool) $validated['active']);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()
            ->route('admin.gateways.index')
            ->with('success', 'وضعیت درگاه تغییر کرد.');
    }

    public function updatePublicSales(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'chat' => ['nullable', 'string', 'max:64', 'regex:/^(?:@[A-Za-z][A-Za-z0-9_]{4,31}|-?\d{5,20})?$/'],
            'on' => ['nullable', 'boolean'],
            'wallet' => ['nullable', 'boolean'],
            'amount' => ['nullable', 'boolean'],
            'footer' => ['nullable', 'boolean'],
            'emojis' => ['nullable', 'array'],
            'emojis.*.emoji' => ['nullable', 'string', 'max:16'],
            'emojis.*.custom' => ['nullable', 'regex:/^\d{0,32}$/'],
        ]);

        $emojis = [];
        foreach (PublicSalesChannelService::slots() as $slot => $_meta) {
            $emojis[$slot] = [
                'emoji' => trim((string) ($validated['emojis'][$slot]['emoji'] ?? '')),
                'custom' => preg_replace('/\D/', '', (string) ($validated['emojis'][$slot]['custom'] ?? '')),
            ];
        }

        app(PanelSettingsService::class)->saveOverrides([
            'gw_pub_on' => $request->boolean('on') ? '1' : '0',
            'gw_pub_chat' => trim((string) ($validated['chat'] ?? '')),
            'gw_pub_wallet' => $request->boolean('wallet') ? '1' : '0',
            'gw_pub_amount' => $request->boolean('amount') ? '1' : '0',
            'gw_pub_footer' => $request->boolean('footer') ? '1' : '0',
            'gw_pub_emojis' => json_encode($emojis, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        return redirect()->route('admin.gateways.index')->with('success', 'تنظیمات کانال عمومی فروش ذخیره شد.');
    }

    public function testPublicSales(): RedirectResponse
    {
        $result = app(PublicSalesChannelService::class)->sendTest();

        return redirect()->route('admin.gateways.index')->with(
            $result['ok'] ? 'success' : 'error',
            $result['ok'] ? 'پیام آزمایشی به کانال ارسال شد.' : 'ارسال آزمایشی ناموفق بود: '.$result['error'],
        );
    }

    public function updateReport(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'chat' => ['nullable', 'string', 'max:64'],
            'time' => ['nullable', 'date_format:H:i'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        try {
            app(GatewayReportService::class)->save([
                'chat' => $validated['chat'] ?? '',
                'time' => $validated['time'] ?? '23:55',
                'enabled' => $request->boolean('enabled'),
            ]);
        } catch (\InvalidArgumentException $exception) {
            return back()->withErrors(['chat' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('admin.gateways.index')->with('success', 'تنظیمات گزارش روزانه ذخیره شد.');
    }

    public function testReport(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'chat' => ['nullable', 'string', 'max:64'],
            'time' => ['nullable', 'date_format:H:i'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        try {
            app(GatewayReportService::class)->save([
                'chat' => $validated['chat'] ?? '',
                'time' => $validated['time'] ?? '23:55',
                'enabled' => $request->boolean('enabled'),
            ]);
        } catch (\InvalidArgumentException $exception) {
            return back()->withErrors(['chat' => $exception->getMessage()])->withInput();
        }

        $result = app(GatewayReportService::class)->sendNow();

        return redirect()->route('admin.gateways.index')->with(
            $result['ok'] ? 'success' : 'error',
            $result['ok'] ? 'گزارش آزمایشی به کانال ارسال شد.' : 'ارسال گزارش آزمایشی ناموفق بود: '.$result['error'],
        );
    }

    public function updateOptions(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'open_limit' => ['required', 'integer', 'min:0', 'max:50'],
            'order_cooldown' => ['required', 'integer', 'min:0', 'max:3600'],
            'msg_open' => ['nullable', 'string', 'max:1000'],
            'msg_cooldown' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->onlineGateways->saveGatewayOptions([
            'open_limit' => (int) $validated['open_limit'],
            'order_cooldown' => (int) $validated['order_cooldown'],
            'msg_open' => (string) ($validated['msg_open'] ?? ''),
            'msg_cooldown' => (string) ($validated['msg_cooldown'] ?? ''),
        ]);

        return redirect()->route('admin.gateways.index')->with('success', 'محدودیت فاکتورهای درگاه ذخیره شد.');
    }
}
