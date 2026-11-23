@extends('layouts.admin', ['title' => 'درگاه‌های پرداخت', 'active' => 'gateways'])

@section('content')
    <div class="card">
        <h2>درگاه‌های پرداخت آنلاین</h2>
        <p class="muted">فعال/غیرفعال کردن، تنظیم کلید API و حداقل مبلغ هر درگاه. درگاهی که کلیدش خالی باشد به کاربران نشان داده نمی‌شود.</p>

        @forelse ($gateways as $gateway)
            @php $driver = $gateway->gateway_name; @endphp
            <form method="post" action="{{ route('admin.gateways.update') }}" class="form-stack" style="margin-top:16px">
                @csrf
                <input type="hidden" name="gateway_name" value="{{ $driver }}">

                <div class="cell-user">
                    <div>
                        <h2>{{ $gateway->title ?? $drivers[$driver] ?? $driver }}</h2>
                        <p class="muted">
                            <span class="badge {{ $gateway->is_active ? 'ok' : 'no' }}">{{ $gateway->is_active ? 'فعال' : 'غیرفعال' }}</span>
                            @if ($gateway->is_active && trim((string) ($gateway->api_key ?? '')) === '' && trim((string) ($gateway->merchant_id ?? '')) === '')
                                <span class="badge wait">کلید API تنظیم نشده</span>
                            @endif
                        </p>
                    </div>
                </div>

                <p class="muted hint">{{ $hints[$driver] ?? '' }}</p>

                @if ($driver === 'zarinpal')
                    <div class="field">
                        <label for="merchant_id_{{ $driver }}">مرچنت‌کد (Merchant ID)</label>
                        <input type="text" id="merchant_id_{{ $driver }}" name="merchant_id" dir="ltr" autocomplete="off"
                               value="{{ old('merchant_id', $gateway->merchant_id) }}" maxlength="190">
                    </div>
                @else
                    <div class="field">
                        <label for="api_key_{{ $driver }}">{{ $keyLabels[$driver] ?? 'کلید API (ApiKey)' }}</label>
                        <input type="text" id="api_key_{{ $driver }}" name="api_key" dir="ltr" autocomplete="off"
                               value="{{ old('api_key', $gateway->api_key) }}" maxlength="500">
                    </div>
                @endif

                @if ($driver === 'nowpayments')
                    <div class="field">
                        <label for="usd_rate_toman">نرخ دلار (تومان) — مبلغ سفارش بر این اساس به دلار تبدیل می‌شود</label>
                        <input type="number" id="usd_rate_toman" name="usd_rate_toman" min="0"
                               value="{{ old('usd_rate_toman', ($gateway->config_json ? (json_decode((string) $gateway->config_json, true)['usd_rate_toman'] ?? 0) : 0)) }}">
                    </div>
                @endif

                @if (! in_array($driver, ['nowpayments', 'tetraminator', 'tetrapay'], true))
                    <div class="field">
                        <label for="currency_{{ $driver }}">واحد مبلغی که به درگاه ارسال می‌شود</label>
                        <select id="currency_{{ $driver }}" name="currency">
                            <option value="IRT" @selected(($gateway->currency ?? 'IRT') === 'IRT')>تومان</option>
                            <option value="IRR" @selected(($gateway->currency ?? 'IRT') === 'IRR')>ریال (۱۰ برابر تومان)</option>
                        </select>
                    </div>
                @endif

                @if ($driver === 'tetrapay')
                    @php $tetraConfig = json_decode((string) $gateway->config_json, true) ?: []; @endphp
                    <div class="field">
                        <label for="tetrapay_mode">نوع بازگشت از درگاه</label>
                        <select id="tetrapay_mode" name="tetrapay_mode">
                            <option value="site" @selected(old('tetrapay_mode', $tetraConfig['mode'] ?? 'site') === 'site')>بازگشت به سایت</option>
                            <option value="bot" @selected(old('tetrapay_mode', $tetraConfig['mode'] ?? 'site') === 'bot')>بازگشت به ربات تلگرام</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="tetrapay_webhook_secret">کلید امضای وب‌هوک (اختیاری)</label>
                        <input type="password" id="tetrapay_webhook_secret" name="tetrapay_webhook_secret" dir="ltr" autocomplete="new-password"
                               value="{{ old('tetrapay_webhook_secret') }}" placeholder="برای حفظ کلید فعلی خالی بگذارید">
                    </div>
                    <div class="field">
                        <label class="check">
                            <input type="checkbox" name="tetrapay_send_phone" value="1" @checked(old('tetrapay_send_phone', ($tetraConfig['send_phone'] ?? '0') === '1'))>
                            در صورت وجود، شماره موبایل مشتری به تتراپی ارسال شود
                        </label>
                    </div>
                @endif

                @if ($driver === 'tetraminator')
                    <p class="muted">محدوده مبلغ این درگاه: ۵۰٬۰۰۰ تا ۱۰٬۰۰۰٬۰۰۰ تومان. واحد مبلغ در API ثابت و تومان است.</p>
                @elseif ($driver === 'tetrapay')
                    <p class="muted">واحد مبلغ API ریال است؛ مبلغ تومان در سمت سرور ×۱۰ می‌شود. امضای وب‌هوک اختیاری است، اما Verify سمت سرور همیشه انجام می‌شود.</p>
                @endif

                <div class="field">
                    <label for="sandbox_{{ $driver }}">حالت آزمایشی</label>
                    <label class="check">
                        <input type="checkbox" name="sandbox" value="1" @checked((bool) $gateway->sandbox)>
                        حالت آزمایشی (Sandbox) — فقط برای تست؛ پرداخت واقعی انجام نمی‌شود
                    </label>
                </div>

                <div class="field">
                    <label for="min_amount_{{ $driver }}">حداقل مبلغ قابل پرداخت (تومان)</label>
                    <input type="number" id="min_amount_{{ $driver }}" name="min_amount" min="0"
                           value="{{ old('min_amount', (int) $gateway->min_amount) }}">
                </div>

                <div class="row row-spaced">
                    <label class="check">
                        <input type="checkbox" name="is_active" value="1" @checked((bool) $gateway->is_active)>
                        نمایش این روش پرداخت به کاربران
                    </label>
                    <button type="submit">ذخیره تغییرات</button>
                </div>
            </form>

            {{-- کلید فعال/غیرفعال سریع، بیرون از فرم ذخیره (فرم را نمی‌توان در فرم تودرتو کرد). --}}
            <form method="post" action="{{ route('admin.gateways.toggle') }}" class="inline-form" style="margin-top:8px">
                @csrf
                <input type="hidden" name="gateway_name" value="{{ $driver }}">
                <input type="hidden" name="active" value="{{ $gateway->is_active ? '0' : '1' }}">
                <button type="submit" class="mini-btn">{{ $gateway->is_active ? 'غیرفعال کردن سریع' : 'فعال‌سازی سریع' }}</button>
            </form>
        @empty
            <p class="muted">هیچ درگاه پرداختی یافت نشد.</p>
        @endforelse
    </div>

    <div class="card">
        <h2>روش‌های پرداخت و کد تخفیف</h2>
        <p class="muted">این گزینه‌ها ترتیب و نمایش روش‌های پرداخت در خرید و تمدید را کنترل می‌کنند. روش‌های آنلاین و کریپتو فقط در صورت فعال بودن و تکمیل تنظیمات خود نمایش داده می‌شوند.</p>
        <form method="post" action="{{ route('admin.gateways.payment-options') }}" class="form-stack">
            @csrf
            <label class="check">
                <input type="checkbox" name="card_to_card_enabled" value="1" @checked(old('card_to_card_enabled', $cardToCardEnabled))>
                پرداخت کارت‌به‌کارت برای خرید و تمدید فعال باشد
            </label>
            <label class="check">
                <input type="checkbox" name="coupon_first" value="1" @checked(old('coupon_first', $couponFirstEnabled))>
                نمایش کد تخفیف پیش از انتخاب روش پرداخت
            </label>
            <button type="submit">ذخیره تنظیمات پرداخت</button>
        </form>
    </div>

    <div class="card">
        <h2>محدودیت ساخت فاکتور درگاه</h2>
        <p class="muted">رفتار v8: حداکثر فاکتور باز برای هر کاربر و فاصله زمانی ساخت فاکتور کنترل می‌شود. مقدار صفر برای تعداد فاکتور یعنی فاکتورهای باز قبلی قبل از ساخت فاکتور جدید لغو شوند.</p>
        <form method="post" action="{{ route('admin.gateways.options') }}" class="form-stack">
            @csrf
            <div class="row row-spaced" style="align-items:end">
                <div class="field" style="flex:1">
                    <label for="gateway_open_limit">حداکثر فاکتور باز برای هر کاربر (۰ تا ۵۰)</label>
                    <input id="gateway_open_limit" type="number" name="open_limit" min="0" max="50" value="{{ old('open_limit', $gatewayOptions['open_limit']) }}" required>
                </div>
                <div class="field" style="flex:1">
                    <label for="gateway_order_cooldown">فاصله ساخت فاکتور جدید (ثانیه)</label>
                    <input id="gateway_order_cooldown" type="number" name="order_cooldown" min="0" max="3600" value="{{ old('order_cooldown', $gatewayOptions['order_cooldown']) }}" required>
                </div>
            </div>
            <div class="field">
                <label for="gateway_msg_open">پیام وجود فاکتورهای باز</label>
                <textarea id="gateway_msg_open" name="msg_open" rows="4" maxlength="1000">{{ old('msg_open', $gatewayOptions['msg_open']) }}</textarea>
                <p class="muted">جای‌نگهدارها: <code>{limit}</code> برای سقف فاکتور و <code>{list}</code> برای فهرست فاکتورهای باز.</p>
            </div>
            <div class="field">
                <label for="gateway_msg_cooldown">پیام محدودیت زمانی</label>
                <textarea id="gateway_msg_cooldown" name="msg_cooldown" rows="2" maxlength="1000">{{ old('msg_cooldown', $gatewayOptions['msg_cooldown']) }}</textarea>
                <p class="muted">جای‌نگهدار: <code>{seconds}</code> برای زمان باقی‌مانده.</p>
            </div>
            <button type="submit">ذخیره محدودیت فاکتورها</button>
        </form>
    </div>

    <div class="card">
        <h2>گزارش روزانه فروش و درگاه‌ها</h2>
        <p class="muted">در ساعت انتخابی، فروش اشتراک به تفکیک روش پرداخت، شارژ کیف پول، آمار درگاه‌ها، کاربران و اکانت‌های جدید و پرداخت‌های دیرهنگام در کانال خصوصی ارسال می‌شود. در صورت خطای ارسال، همان روز دوباره تلاش خودکار نمی‌شود.</p>
        <form method="post" action="{{ route('admin.gateways.report') }}" class="form-stack">
            @csrf
            <div class="field"><label class="check"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $gatewayReport['enabled']))> ارسال خودکار گزارش روزانه فعال باشد</label></div>
            <div class="row row-spaced" style="align-items:end">
                <div class="field" style="flex:2">
                    <label for="gateway_report_chat">شناسه کانال خصوصی (مثل -1001234567890 یا @mychannel)</label>
                    <input id="gateway_report_chat" name="chat" dir="ltr" value="{{ old('chat', $gatewayReport['chat']) }}" maxlength="64" placeholder="-100...">
                </div>
                <div class="field" style="flex:1">
                    <label for="gateway_report_time">ساعت ارسال (وقت تهران)</label>
                    <input id="gateway_report_time" type="time" name="time" value="{{ old('time', $gatewayReport['time']) }}">
                </div>
            </div>
            @if ($gatewayReport['last'] !== '')
                <p class="muted">آخرین روز claim‌شده: <span dir="ltr">{{ $gatewayReport['last'] }}</span></p>
            @endif
            @if ($gatewayReport['status'] !== '')
                <p class="muted">وضعیت آخرین ارسال: {{ $gatewayReport['status'] }}</p>
            @endif
            <div class="row row-spaced">
                <button type="submit">ذخیره تنظیمات گزارش</button>
                <button type="submit" formaction="{{ route('admin.gateways.report.test') }}" formmethod="post" class="mini-btn">ارسال گزارش آزمایشی همین الان</button>
            </div>
        </form>
    </div>

    <div class="card">
        <h2>کانال عمومی فروش</h2>
        <p class="muted">پس از تکمیل موفق خرید یا تمدید درگاه، پیام عمومی با شناسه و نام کاربری پوشانده‌شده ارسال می‌شود. شارژ کیف پول و نمایش مبلغ به‌صورت پیش‌فرض خاموش هستند.</p>
        <form method="post" action="{{ route('admin.gateways.public-sales') }}" class="form-stack">
            @csrf
            <div class="field">
                <label for="public_sales_chat">شناسه کانال یا گروه</label>
                <input id="public_sales_chat" name="chat" dir="ltr" value="{{ old('chat', $publicSales['chat']) }}" placeholder="@channel یا -1001234567890" maxlength="64">
            </div>
            <div class="field"><label class="check"><input type="checkbox" name="on" value="1" @checked(old('on', $publicSales['on']))> ارسال اعلان فروش فعال باشد</label></div>
            <div class="field"><label class="check"><input type="checkbox" name="wallet" value="1" @checked(old('wallet', $publicSales['wallet']))> اعلان شارژ کیف پول نیز ارسال شود</label></div>
            <div class="field"><label class="check"><input type="checkbox" name="amount" value="1" @checked(old('amount', $publicSales['amount']))> مبلغ سفارش در پیام نمایش داده شود</label></div>
            <div class="field"><label class="check"><input type="checkbox" name="footer" value="1" @checked(old('footer', $publicSales['footer']))> نام کاربری ربات در انتهای پیام نمایش داده شود</label></div>

            <h3>ایموجی‌های پیام</h3>
            <p class="muted">برای هر بخش می‌توانید ایموجی عادی و در صورت دسترسی، شناسه ایموجی پرمیوم تنظیم کنید.</p>
            @foreach ($publicSalesSlots as $slot => [$defaultEmoji, $label])
                <div class="row row-spaced" style="align-items:end">
                    <div class="field" style="flex:1">
                        <label for="pub_emoji_{{ $slot }}">{{ $label }}</label>
                        <input id="pub_emoji_{{ $slot }}" name="emojis[{{ $slot }}][emoji]" value="{{ old('emojis.'.$slot.'.emoji', $publicSales['emojis'][$slot]['emoji'] ?? $defaultEmoji) }}" maxlength="16">
                    </div>
                    <div class="field" style="flex:1">
                        <label for="pub_custom_{{ $slot }}">شناسه ایموجی پرمیوم</label>
                        <input id="pub_custom_{{ $slot }}" name="emojis[{{ $slot }}][custom]" dir="ltr" inputmode="numeric" value="{{ old('emojis.'.$slot.'.custom', $publicSales['emojis'][$slot]['custom'] ?? '') }}" maxlength="32">
                    </div>
                </div>
            @endforeach
            <button type="submit">ذخیره تنظیمات کانال عمومی</button>
        </form>
        <div class="row row-spaced" style="margin-top:16px">
            <span class="muted">وضعیت آخرین تلاش: {{ $publicSales['status'] }}</span>
            <form method="post" action="{{ route('admin.gateways.public-sales.test') }}">
                @csrf
                <button type="submit" class="mini-btn">ارسال پیام آزمایشی</button>
            </form>
        </div>
    </div>
@endsection
