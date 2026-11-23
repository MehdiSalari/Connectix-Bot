@extends('layouts.admin')

@section('title', 'ویژگیهای ویژه')

@section('content')
<div class="container mx-auto px-4 py-8 max-w-4xl">
    <div class="bg-white rounded-2xl shadow-xl p-6 mb-8 flex flex-col md:flex-row items-center justify-between gap-4">
        <div class="flex items-center gap-4">
            <div class="w-14 h-14 bg-gradient-to-tr from-violet-500 to-fuchsia-600 rounded-2xl flex items-center justify-center text-white text-2xl shadow-lg">
                <i class="fas fa-magic"></i>
            </div>
            <div>
                <h1 class="text-2xl font-black text-gray-800">ویژگیهای ویژه</h1>
                <p class="text-sm text-gray-500">برند، ایموجی استارت، اعتبار خوشآمدگویی، تمدید خودکار، حجم اضافه و بکاپ دیتابیس</p>
            </div>
        </div>
        <a href="{{ route('admin.dashboard') }}" class="bg-gray-100 hover:bg-gray-200 text-gray-700 px-5 py-3 rounded-xl font-bold transition flex items-center gap-2">
            <i class="fas fa-arrow-right"></i> بازگشت به پنل
        </a>
    </div>

    @if ($actionMsg)
        <div class="p-4 rounded-xl mb-6 font-bold {{ $actionMsg['type'] === 'success' ? 'bg-green-600 text-white' : 'bg-red-600 text-white' }}">
            {{ $actionMsg['text'] }}
        </div>
    @endif
    @if (session('status') || session('error'))
        <div class="p-4 rounded-xl mb-6 font-bold {{ session('status') ? 'bg-green-600 text-white' : 'bg-red-600 text-white' }}">
            {{ session('status') ?? session('error') }}
        </div>
    @endif
    @if ($errors->any())
        <div class="p-4 rounded-xl mb-6 bg-red-50 border border-red-200 text-red-800 font-bold">
            {{ $errors->first() }}
        </div>
    @endif

    @if ($canUnlockSetup)
        <form method="POST" action="{{ route('admin.features.store') }}" class="bg-amber-50 border border-amber-200 rounded-2xl p-6 mb-6 space-y-3">
            @csrf
            <input type="hidden" name="form" value="setup_unlock">
            <h2 class="font-black text-lg text-amber-900"><i class="fas fa-lock-open ml-2"></i> بازگشایی موقت راه‌انداز نصب</h2>
            <p class="text-sm text-amber-900">راه‌انداز فقط برای همین مرورگر و حداکثر ۱۵ دقیقه باز می‌شود؛ پس از تکمیل موفق دوباره قفل خواهد شد. دسترسی فقط به مدیر اصلی داده می‌شود.</p>
            <button class="bg-amber-700 hover:bg-amber-800 text-white font-bold px-5 py-2.5 rounded-xl transition">بازگشایی راه‌انداز برای ۱۵ دقیقه</button>
        </form>
    @endif

    <!-- Brand -->
    <form method="POST" class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        @csrf
        <input type="hidden" name="form" value="brand">
        <h2 class="font-black text-lg"><i class="fas fa-crown ml-2 text-amber-500"></i> برند پنل</h2>
        <div class="grid md:grid-cols-2 gap-4">
            <label class="text-sm font-bold">نام برند
                <input type="text" name="brand_name" maxlength="60" value="{{ $brandName }}" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm">
            </label>
            <label class="text-sm font-bold">لینک کانال
                <input type="text" name="brand_channel_url" maxlength="200" dir="ltr" value="{{ $brandChannel }}" placeholder="https://t.me/..." class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm">
            </label>
        </div>
        <button class="bg-violet-600 hover:bg-violet-700 text-white font-bold px-6 py-2.5 rounded-xl transition">ذخیره برند</button>
    </form>

    <!-- Start emoji -->
    <form method="POST" class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        @csrf
        <input type="hidden" name="form" value="start_emoji">
        <h2 class="font-black text-lg"><i class="fas fa-smile ml-2 text-amber-500"></i> ایموجی ابتدای /start</h2>
        <label class="flex items-center gap-2 text-sm font-bold cursor-pointer">
            <input type="checkbox" name="emoji_enabled" value="1" {{ $startEmoji['enabled'] ? 'checked' : '' }} class="w-5 h-5 rounded">
            نمایش ایموجی در ابتدای پیام خوشآمدگویی
        </label>
        <div class="grid md:grid-cols-2 gap-4">
            <label class="text-sm font-bold">ایموجی (فقط متنی، اگر شناسهٔ پرمیوم ندارید)
                <input type="text" name="emoji_char" maxlength="8" value="{{ $startEmoji['emoji_char'] }}" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm">
            </label>
            <label class="text-sm font-bold">شناسهٔ ایموجی پرمیوم (اختیاری)
                <input type="text" name="custom_emoji_id" maxlength="32" dir="ltr" value="{{ $startEmoji['custom_emoji_id'] }}" placeholder="مثلاً 5368324170671202286" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm font-mono">
            </label>
        </div>
        <p class="text-xs text-gray-500">اگر شناسهٔ پرمیوم پر باشد، همان استفاده میشود؛ در غیر این صورت ایموجی متنی نمایش داده میشود.</p>
        <button class="bg-violet-600 hover:bg-violet-700 text-white font-bold px-6 py-2.5 rounded-xl transition">ذخیره ایموجی</button>
    </form>

    <!-- Welcome credit -->
    <form method="POST" class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        @csrf
        <input type="hidden" name="form" value="welcome_credit">
        <h2 class="font-black text-lg"><i class="fas fa-gift ml-2 text-amber-500"></i> اعتبار خوشآمدگویی</h2>
        <label class="flex items-center gap-2 text-sm font-bold cursor-pointer">
            <input type="checkbox" name="wc_enabled" value="1" {{ $welcomeCredit['enabled'] ? 'checked' : '' }} class="w-5 h-5 rounded">
            فعال بودن اعتبار خوشآمدگویی
        </label>
        <div class="grid md:grid-cols-3 gap-4">
            <label class="text-sm font-bold">مبلغ اعتبار (تومان)
                <input type="number" name="wc_amount" min="0" value="{{ $welcomeCredit['amount'] }}" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm font-mono">
            </label>
            <label class="text-sm font-bold">از تاریخ (اختیاری)
                <input type="datetime-local" name="wc_starts_at" value="{{ $welcomeCredit['starts_at'] !== '' ? str_replace(' ', 'T', $welcomeCredit['starts_at']) : '' }}" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm">
            </label>
            <label class="text-sm font-bold">تا تاریخ (اختیاری)
                <input type="datetime-local" name="wc_ends_at" value="{{ $welcomeCredit['ends_at'] !== '' ? str_replace(' ', 'T', $welcomeCredit['ends_at']) : '' }}" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm">
            </label>
        </div>
        <label class="flex items-center gap-2 text-sm font-bold cursor-pointer">
            <input type="checkbox" name="wc_notify" value="1" {{ $welcomeCredit['notify'] ? 'checked' : '' }} class="w-5 h-5 rounded">
            بعد از اضافهشدن اعتبار، به کاربر پیام بده
        </label>
        <label class="text-sm font-bold">متن پیام
            <textarea name="wc_message" data-premium-emoji="text" data-premium-save="wcredit:message" rows="3" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm">{{ $welcomeCredit['message'] }}</textarea>
            <span class="block text-xs font-normal text-gray-400 mt-1">از <code>{amount}</code> برای درج مبلغ استفاده کنید.</span>
        </label>
        <div class="text-xs text-gray-500 bg-gray-50 rounded-xl p-3">
            شرایط دریافت: کاربر ثبتشده باشد، هیچ خرید موفقی نداشته باشد و قبلاً اعتباری نگرفته باشد.
            <br>تاکنون <b>{{ number_format($welcomeCreditStats['count']) }}</b> کاربر مجموعاً <b>{{ number_format($welcomeCreditStats['total']) }}</b> تومان اعتبار گرفتهاند.
        </div>
        <button class="bg-violet-600 hover:bg-violet-700 text-white font-bold px-6 py-2.5 rounded-xl transition">ذخیره اعتبار خوشآمدگویی</button>
    </form>

    <!-- Post config / GlassButtons -->
    <form method="POST" class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        @csrf
        <input type="hidden" name="form" value="post_config">
        <h2 class="font-black text-lg"><i class="fas fa-comment-dots ml-2 text-amber-500"></i> پیام پس از خرید و دکمه‌های شیشه‌ای</h2>
        <label class="flex items-center gap-2 text-sm font-bold"><input type="checkbox" name="post_enabled" value="1" @checked($postConfig['enabled'])> فعال بودن پیام تکمیلی</label>
        <div class="flex flex-wrap gap-4 text-sm">
            <label class="flex items-center gap-2"><input type="checkbox" name="post_on_buy" value="1" @checked($postConfig['on_buy'])> خرید جدید</label>
            <label class="flex items-center gap-2"><input type="checkbox" name="post_on_renew" value="1" @checked($postConfig['on_renew'])> تمدید</label>
            <label class="flex items-center gap-2"><input type="checkbox" name="post_on_test" value="1" @checked($postConfig['on_test'])> اکانت تست</label>
        </div>
        <label class="block text-sm font-bold">متن پیام (HTML مجاز؛ متغیرها: <code>{name}</code>، <code>{username}</code>)
            <textarea name="post_text" data-premium-emoji="text" data-premium-save="pcfg:text" rows="4" maxlength="3500" class="mt-1 w-full rounded-xl border border-gray-300 p-3">{{ $postConfig['text'] }}</textarea>
        </label>
        <div class="space-y-3">
            <div class="text-sm font-bold">دکمه‌های لینک (هر ردیف حداکثر دو دکمه)</div>
            @for ($row = 0; $row < 3; $row++)
                <div class="grid md:grid-cols-2 gap-3 rounded-xl border border-gray-200 p-3">
                    @for ($button = 0; $button < 2; $button++)
                        @php($item = $postConfig['buttons'][$row][$button] ?? ['text' => '', 'url' => '', 'color' => 'primary', 'icon' => ''])
                        <div class="space-y-2">
                            <label class="block text-xs">متن دکمه
                                <input name="post_buttons[{{ $row }}][{{ $button }}][text]" maxlength="60" value="{{ $item['text'] ?? '' }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5">
                            </label>
                            <label class="block text-xs">لینک (HTTP/HTTPS یا tg://)
                                <input name="post_buttons[{{ $row }}][{{ $button }}][url]" maxlength="512" dir="ltr" value="{{ $item['url'] ?? '' }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5 font-mono">
                            </label>
                            <div class="grid grid-cols-2 gap-2">
                                <label class="block text-xs">رنگ
                                <select name="post_buttons[{{ $row }}][{{ $button }}][color]" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5">
                                        <option value="primary" @selected(($item['color'] ?? 'primary') === 'primary')>آبی</option>
                                        <option value="success" @selected(($item['color'] ?? '') === 'success')>سبز</option>
                                        <option value="danger" @selected(($item['color'] ?? '') === 'danger')>قرمز</option>
                                        <option value="none" @selected(($item['color'] ?? '') === 'none')>بدون رنگ</option>
                                    </select>
                                </label>
                                <label class="block text-xs">شناسه ایموجی پرمیوم
                                    <input name="post_buttons[{{ $row }}][{{ $button }}][icon]" maxlength="32" dir="ltr" value="{{ $item['icon'] ?? '' }}" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5 font-mono">
                                </label>
                            </div>
                        </div>
                    @endfor
                </div>
            @endfor
        </div>
        <div class="flex flex-wrap gap-2">
            <button class="rounded-xl bg-violet-600 px-5 py-2.5 font-bold text-white">ذخیره پیام و دکمه‌ها</button>
        </div>
    </form>
    <form method="POST" class="mb-6">
        @csrf
        <input type="hidden" name="form" value="post_config_sample">
        <button class="rounded-xl border border-violet-300 bg-violet-50 px-5 py-2.5 text-sm font-bold text-violet-800">ارسال پیام نمونه به مدیر</button>
    </form>

    <!-- Customer plan visibility -->
    <section class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        <div>
            <h2 class="font-black text-lg"><i class="fas fa-eye-slash ml-2 text-rose-500"></i> مخفی کردن پلن‌ها</h2>
            <p class="mt-1 text-xs text-gray-500">پلن‌های انتخاب‌شده از فهرست خرید و انتخاب پلن مشتریان حذف می‌شوند؛ اگر تمام پلن‌های یک گروه مخفی شوند، گروه نیز نمایش داده نمی‌شود. پلن در پنل باقی می‌ماند و تمدید اکانت‌های فعلی روی همان پلن همچنان ممکن است.</p>
        </div>
        @if ($planListAll === [])
            <p class="text-sm text-gray-500">در حال حاضر پلن پولی برای مدیریت نمایش دریافت نشد.</p>
        @else
            <form method="POST" action="{{ route('admin.features.store') }}" class="space-y-3">
                @csrf
                <input type="hidden" name="form" value="hidden_plans">
                <div class="grid md:grid-cols-2 gap-2">
                    @foreach ($planListAll as $plan)
                        @php($planId = (string) $plan['id'])
                        @php($isHidden = in_array($planId, $hiddenPlanIds, true))
                        <label class="flex items-center gap-3 rounded-xl border p-3 cursor-pointer text-sm {{ $isHidden ? 'border-rose-300 bg-rose-50' : 'border-gray-200 bg-gray-50' }}">
                            <input type="hidden" name="listed[]" value="{{ $planId }}">
                            <input type="checkbox" name="hidden[]" value="{{ $planId }}" @checked($isHidden) class="h-4 w-4 accent-rose-600">
                            <span class="flex-1 min-w-0">
                                <span class="block font-bold text-gray-700">{{ $plan['title'] ?? $planId }}</span>
                                <span class="block text-[11px] text-gray-400">{{ $plan['group_name'] ?? '' }}{{ ! empty($plan['is_local']) ? ' • پنل محلی' : '' }}{{ isset($plan['sell_price']) ? ' • '.number_format((float) str_replace(',', '', (string) $plan['sell_price'])).' تومان' : '' }}{{ (($plan['is_displayed_in_robot'] ?? true) != true) ? ' • در ربات نمایش داده نمی‌شود' : '' }}</span>
                            </span>
                            @if ($isHidden)
                                <span class="text-[11px] font-bold text-rose-600">مخفی</span>
                            @endif
                        </label>
                    @endforeach
                </div>
                <button class="rounded-xl bg-rose-600 px-6 py-2.5 font-bold text-white hover:bg-rose-700">ذخیره وضعیت نمایش پلن‌ها</button>
            </form>
        @endif
    </section>

    <!-- Auto renew -->
    <form method="POST" class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        @csrf
        <input type="hidden" name="form" value="auto_renew">
        <h2 class="font-black text-lg"><i class="fas fa-sync-alt ml-2 text-amber-500"></i> تمدید خودکار اشتراک</h2>
        <label class="flex items-center gap-2 text-sm font-bold cursor-pointer">
            <input type="checkbox" name="autorenew_enabled" value="1" {{ $autoRenew['enabled'] ? 'checked' : '' }} class="w-5 h-5 rounded">
            فعال بودن تمدید خودکار برای کاربران
        </label>
        <label class="block text-sm font-bold">چند ساعت پیش از انقضا بررسی شود؟
            <input type="number" name="autorenew_lead_hours" min="1" max="168" value="{{ $autoRenew['lead_hours'] }}" class="mt-1 w-full md:w-64 border border-gray-300 rounded-xl px-3 py-2.5 text-sm font-mono">
        </label>
        <p class="text-xs text-gray-500">قیمت هنگام هر تمدید از نو محاسبه می‌شود و تخفیف نماینده/حراج اعمال خواهد شد. موجودی ناکافی باعث برداشت نمی‌شود. نتیجه مبهم عملیات پنل به بررسی دستی منتقل می‌شود و نه retry کور و نه بازپرداخت خودکار دارد.</p>
        <button class="bg-violet-600 hover:bg-violet-700 text-white font-bold px-6 py-2.5 rounded-xl transition">ذخیره تنظیمات تمدید خودکار</button>
        <div class="text-sm text-gray-500">اکانت‌های دارای تمدید فعال: <b>{{ number_format($autoRenew['enabled']) }}</b></div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-right">
                <thead><tr class="border-b text-gray-500"><th class="p-2">اکانت</th><th class="p-2">کاربر</th><th class="p-2">سفارش جاری</th><th class="p-2">وضعیت</th><th class="p-2">آخرین نتیجه</th></tr></thead>
                <tbody>
                @forelse ($autoRenew['rows'] as $rule)
                    <tr class="border-b border-gray-100">
                        <td class="p-2 font-mono">{{ $rule->client_id }}</td>
                        <td class="p-2 font-mono">{{ $rule->chat_id }}</td>
                        <td class="p-2 font-mono">{{ $rule->current_payment_id ? '#'.$rule->current_payment_id : '—' }}</td>
                        <td class="p-2">{{ $rule->state === 'manual_review' ? 'بررسی دستی' : ($rule->enabled ? 'فعال' : 'خاموش') }}</td>
                        <td class="p-2 max-w-sm break-words">{{ $rule->last_result }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-4 text-center text-gray-400">هنوز تمدید خودکاری ثبت نشده است.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </form>

    <!-- Extra traffic -->
    <form method="POST" class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        @csrf
        <input type="hidden" name="form" value="extra_traffic">
        <h2 class="font-black text-lg"><i class="fas fa-database ml-2 text-amber-500"></i> بسته‌های حجم اضافه</h2>
        <label class="flex items-center gap-2 text-sm font-bold cursor-pointer">
            <input type="checkbox" name="xtra_enabled" value="1" {{ $extraTraffic['enabled'] ? 'checked' : '' }} class="w-5 h-5 rounded">
            فعال بودن خرید حجم اضافه برای اکانت‌های پنل محلی و Bundle
        </label>
        <div class="grid md:grid-cols-2 gap-3">
            @for ($i = 0; $i < 8; $i++)
                @php($pack = old("xtra_packs.$i", $extraTraffic['packs'][$i] ?? ['gb' => '', 'price' => '']))
                <div class="grid grid-cols-2 gap-3 rounded-xl border border-gray-200 p-3">
                    <label class="text-sm font-bold">بسته {{ $i + 1 }} — گیگابایت
                        <input type="number" step="0.01" min="0" max="10000" name="xtra_packs[{{ $i }}][gb]" value="{{ $pack['gb'] ?? '' }}" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm font-mono">
                    </label>
                    <label class="text-sm font-bold">قیمت (تومان)
                        <input type="number" min="0" name="xtra_packs[{{ $i }}][price]" value="{{ $pack['price'] ?? '' }}" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm font-mono">
                    </label>
                </div>
            @endfor
        </div>
        <p class="text-xs text-gray-500">قیمت فقط از تنظیمات سرور خوانده می‌شود. اکانت نامحدود، اکانت فروشنده Connectix و سرویس‌های در بررسی دستی واجد شرایط نیستند. در صورت نتیجه مبهم پنل، سفارش بدون retry و بازپرداخت خودکار متوقف می‌شود.</p>
        <button class="bg-violet-600 hover:bg-violet-700 text-white font-bold px-6 py-2.5 rounded-xl transition">ذخیره بسته‌های حجم اضافه</button>
    </form>

    <section class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-black text-lg">سفارش‌های حجم اضافه</h2>
            <div class="text-sm text-gray-500">موفق: {{ number_format($extraTraffic['count']) }} | درآمد: {{ number_format($extraTraffic['revenue']) }} تومان | بررسی دستی: {{ number_format($extraTraffic['review']) }}</div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-right">
                <thead><tr class="border-b text-gray-500"><th class="p-2">شناسه</th><th class="p-2">کاربر</th><th class="p-2">اکانت</th><th class="p-2">حجم</th><th class="p-2">مبلغ</th><th class="p-2">وضعیت</th><th class="p-2">جزئیات</th></tr></thead>
                <tbody>
                @forelse ($extraTraffic['orders'] as $order)
                    <tr class="border-b border-gray-100">
                        <td class="p-2 font-mono">#{{ $order->id }}</td>
                        <td class="p-2 font-mono">{{ $order->chat_id }}</td>
                        <td class="p-2 font-mono">{{ $order->client_id }}</td>
                        <td class="p-2">{{ $order->gb }} GB</td>
                        <td class="p-2">{{ number_format((int) $order->price) }}</td>
                        <td class="p-2">{{ match ($order->status) { 'applied' => 'موفق', 'refunded' => 'بازپرداخت‌شده', 'manual_review' => 'بررسی دستی', default => 'در حال پردازش' } }}</td>
                        <td class="p-2 max-w-xs break-words">
                            {{ $order->review_reason }}
                            @if ($order->status === 'manual_review')
                                <div class="mt-2 flex flex-wrap gap-2">
                                    <form method="POST" onsubmit="return confirm('آیا وضعیت پنل را بررسی کرده‌اید و اعمال حجم را تأیید می‌کنید؟');">
                                        @csrf
                                        <input type="hidden" name="form" value="extra_traffic_resolve">
                                        <input type="hidden" name="order_id" value="{{ $order->id }}">
                                        <input type="hidden" name="resolution" value="applied">
                                        <button class="rounded-lg bg-emerald-600 px-2 py-1 text-xs font-bold text-white">تأیید اعمال</button>
                                    </form>
                                    <form method="POST" onsubmit="return confirm('فقط پس از اطمینان از عدم اعمال حجم روی پنل، بازپرداخت انجام شود. ادامه می‌دهید؟');">
                                        @csrf
                                        <input type="hidden" name="form" value="extra_traffic_resolve">
                                        <input type="hidden" name="order_id" value="{{ $order->id }}">
                                        <input type="hidden" name="resolution" value="refund">
                                        <button class="rounded-lg bg-red-600 px-2 py-1 text-xs font-bold text-white">تأیید عدم اعمال و بازپرداخت</button>
                                    </form>
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="p-4 text-center text-gray-400">هنوز سفارشی ثبت نشده است.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <!-- Ticket button for broadcast and winback -->
    <form method="POST" class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        @csrf
        <input type="hidden" name="form" value="ticket_button">
        <h2 class="font-black text-lg"><i class="fas fa-ticket-alt ml-2 text-amber-500"></i> دکمه ارسال تیکت در پیام‌های همگانی</h2>
        <label class="flex items-center gap-2 text-sm font-bold cursor-pointer">
            <input type="checkbox" name="ticket_button_enabled" value="1" @checked($ticketButton['enabled']) class="w-5 h-5 rounded">
            افزودن دکمه شروع تیکت به پیام‌های Broadcast و Winback
        </label>
        <label class="block text-sm font-bold">متن دکمه
            <input type="text" name="ticket_button_label" maxlength="60" value="{{ $ticketButton['label'] }}" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm">
        </label>
        <p class="text-xs text-gray-500">دکمه به‌عنوان آخرین ردیف inline keyboard افزوده می‌شود؛ reply keyboard و پیام‌هایی که از قبل دکمه <code>tickets_new</code> دارند تغییر نمی‌کنند.</p>
        <button class="bg-violet-600 hover:bg-violet-700 text-white font-bold px-6 py-2.5 rounded-xl transition">ذخیره دکمه تیکت</button>
    </form>

    @if ($canDbBackup)
    <!-- DB backup -->
    <form method="POST" class="bg-white rounded-2xl shadow-lg p-6 mb-6 space-y-4">
        @csrf
        <input type="hidden" name="form" value="db_backup_schedule">
        <h2 class="font-black text-lg"><i class="fas fa-database ml-2 text-amber-500"></i> بکاپ دیتابیس</h2>
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 space-y-2">
            <strong>این بکاپ فقط جدول‌های اصلی دیتابیس را ذخیره می‌کند.</strong> View، Trigger، Routine و Event داخل SQL نیستند و در Restore هم بازسازی نمی‌شوند.
            @if (!empty($dbBackupManifest['omitted_objects']))
                @foreach ($dbBackupManifest['omitted_objects'] as $type => $names)
                    @if ($names === null)
                        <p>فهرست {{ ['views' => 'View', 'triggers' => 'Trigger', 'routines' => 'Routine', 'events' => 'Event'][$type] ?? $type }} در آخرین بکاپ قابل بررسی نبود.</p>
                    @elseif (count($names) > 0)
                        <p>{{ ['views' => 'View', 'triggers' => 'Trigger', 'routines' => 'Routine', 'events' => 'Event'][$type] ?? $type }} حذف‌شده ({{ count($names) }}): {{ implode('، ', array_slice($names, 0, 10)) }}{{ count($names) > 10 ? '، …' : '' }}</p>
                    @endif
                @endforeach
            @endif
            @if (!empty($dbBackupManifest['warnings']))
                <p>هشدارهای آخرین manifest: {{ implode(' | ', array_slice($dbBackupManifest['warnings'], 0, 3)) }}</p>
            @endif
        </div>
        <label class="flex items-center gap-2 text-sm font-bold cursor-pointer">
            <input type="checkbox" name="bk_enabled" value="1" {{ $backup['enabled'] ? 'checked' : '' }} class="w-5 h-5 rounded">
            ارسال خودکار بکاپ
        </label>
        <div class="grid md:grid-cols-4 gap-4">
            <label class="text-sm font-bold">تناوب
                <select name="bk_frequency" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm bg-white">
                    <option value="daily" {{ $backup['frequency'] === 'daily' ? 'selected' : '' }}>روزانه</option>
                    <option value="weekly" {{ $backup['frequency'] === 'weekly' ? 'selected' : '' }}>هفتگی</option>
                </select>
            </label>
            <label class="text-sm font-bold">ساعت ارسال
                <input type="time" name="bk_time" value="{{ $backup['time'] }}" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm font-mono">
            </label>
            <label class="text-sm font-bold">روز هفته (برای هفتگی)
                <select name="bk_weekday" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm bg-white">
                    @foreach ([1 => 'شنبه', 2 => 'یکشنبه', 3 => 'دوشنبه', 4 => 'سه‌شنبه', 5 => 'چهارشنبه', 6 => 'پنجشنبه', 7 => 'جمعه'] as $d => $label)
                        <option value="{{ $d }}" {{ (int) $backup['weekday'] === $d ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm font-bold">گیرنده
                <select name="bk_target" class="mt-1 w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm bg-white">
                    <option value="admin_id" {{ $backup['target'] === 'admin_id' ? 'selected' : '' }}>ادمین اصلی</option>
                    <option value="admin_id_2" {{ $backup['target'] === 'admin_id_2' ? 'selected' : '' }}>ادمین دوم</option>
                    <option value="admin_id_3" {{ $backup['target'] === 'admin_id_3' ? 'selected' : '' }}>ادمین سوم</option>
                    <option value="custom" {{ $backup['target'] === 'custom' ? 'selected' : '' }}>آیدی دلخواه</option>
                </select>
            </label>
        </div>
        <label class="text-sm font-bold">آیدی چت دلخواه (فقط وقتی گیرنده «دلخواه» است)
            <input type="text" name="bk_custom_chat_id" dir="ltr" value="{{ $backup['custom_chat_id'] }}" class="mt-1 w-full md:w-96 border border-gray-300 rounded-xl px-3 py-2.5 text-sm font-mono">
        </label>
        <div class="flex flex-wrap items-center gap-3">
            <button class="bg-violet-600 hover:bg-violet-700 text-white font-bold px-6 py-2.5 rounded-xl transition">ذخیره زمانبندی</button>
            @if ($backup['last_sent_at'] !== '')
                <span class="text-xs text-gray-500">آخرین ارسال موفق: <span class="font-mono">{{ $backup['last_sent_at'] }}</span></span>
            @endif
            @if ($backup['last_error'] !== '')
                <span class="text-xs text-red-600">آخرین خطا: {{ $backup['last_error'] }}</span>
            @endif
        </div>
    </form>

    <form method="POST" class="bg-white rounded-2xl shadow-lg p-6" onsubmit="return confirm('الان یک بکاپ ساخته و برای گیرنده ارسال شود؟');">
        @csrf
        <input type="hidden" name="form" value="db_backup_send_now">
        <button class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-6 py-3 rounded-xl transition">
            <i class="fas fa-download ml-1"></i> ساخت و ارسال بکاپ الان
        </button>
        <p class="text-xs text-gray-500 mt-2">فایل بکاپ به‌صورت اسکریپت SQL در پوشهٔ <code>storage/app/backups</code> ذخیره میشود و به گیرندهٔ انتخابشده فرستاده میشود.</p>
    </form>

    @if ($canRestoreDb)
    <section class="bg-white rounded-2xl shadow-lg p-6 mt-6 space-y-4">
        <h2 class="font-black text-lg text-red-700">بازگردانی انتخابی دیتابیس</h2>
        <p class="text-sm text-gray-600">فایل SQL یا ZIP بکاپ MySQL از Connectix و بکاپ‌های جدولی نسخه v8 پذیرفته می‌شود. ابتدا فایل بدون تغییر دیتابیس بررسی می‌شود؛ سپس جدول‌ها را انتخاب می‌کنید. قبل از اجرا یک بکاپ ایمنی کامل ذخیره می‌شود. این قابلیت فقط برای MySQL/MariaDB فعال است. View، Trigger، Routine و Event نسخه v8 به‌دلیل کد اجرایی داخل آن‌ها بازیابی نمی‌شوند.</p>
        <form method="POST" enctype="multipart/form-data" action="{{ route('admin.features.db-restore.analyze') }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <label class="text-sm font-bold">فایل SQL بکاپ
                <input type="file" name="backup" accept=".sql,.zip,text/plain,application/zip" required class="block mt-1 text-sm">
            </label>
            <button class="rounded-xl bg-red-700 px-5 py-2.5 font-bold text-white">اعتبارسنجی و نمایش جدول‌ها</button>
        </form>
        @if (!empty($dbRestorePending))
            <form method="POST" action="{{ route('admin.features.db-restore.apply') }}" class="border-t pt-4 space-y-3">
                @csrf
                <p class="text-sm font-bold">{{ $dbRestorePending['name'] }} — {{ number_format(count($dbRestorePending['catalog']['tables'])) }} جدول</p>
                <div class="grid md:grid-cols-3 gap-2 max-h-64 overflow-y-auto border rounded-xl p-3">
                    @foreach ($dbRestorePending['catalog']['tables'] as $table => $info)
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="tables[]" value="{{ $table }}" class="rounded"> <code>{{ $table }}</code> <span class="text-gray-400">{{ number_format($info['rows']) }}</span></label>
                    @endforeach
                </div>
                <label class="block text-sm font-bold">رمز فعلی ادمین اصلی<input type="password" name="current_password" required autocomplete="current-password" class="mt-1 w-full md:w-96 border rounded-xl px-3 py-2"></label>
                @if (auth('admin')->user()?->totp_enabled)
                    <label class="block text-sm font-bold">کد دومرحله‌ای یا کد پشتیبان<input name="totp_code" required inputmode="numeric" class="mt-1 w-full md:w-64 border rounded-xl px-3 py-2"></label>
                @endif
                <label class="block text-sm font-bold">برای تأیید عبارت RESTORE را وارد کنید<input name="confirm_text" required pattern="RESTORE" class="mt-1 w-full md:w-64 border rounded-xl px-3 py-2 font-mono"></label>
                <label class="flex items-center gap-2 text-sm text-red-700"><input type="checkbox" name="understand" value="1" required> متوجه‌ام که محتوای جدول‌های انتخاب‌شده جایگزین می‌شود.</label>
                <button class="rounded-xl bg-red-700 px-5 py-2.5 font-bold text-white" onclick="return confirm('جدول‌های انتخاب‌شده جایگزین شوند؟')">اجرای بازگردانی انتخابی</button>
            </form>
        @endif
    </section>
    @endif

    <section class="bg-white rounded-2xl shadow-lg p-6 mt-6 space-y-3">
        <h2 class="font-black text-lg"><i class="fas fa-folder-open ml-2 text-amber-500"></i> بکاپ فایل‌ها و تنظیمات</h2>
        <p class="text-sm text-gray-600">آرشیو شامل <code>config.php</code>، تنظیمات اختیاری ربات و فایل‌های <code>assets</code> همراه با manifest و SHA-256 است. این آرشیو ممکن است رمز دیتابیس و توکن ربات داشته باشد؛ آن را محرمانه نگه دارید.</p>
        <div class="flex flex-wrap gap-3">
            <form method="POST" action="{{ route('admin.features.files-backup.download') }}">
                @csrf
                <button class="bg-slate-700 hover:bg-slate-800 text-white font-bold px-5 py-2.5 rounded-xl">دانلود آرشیو فایل‌ها</button>
            </form>
            <form method="POST" onsubmit="return confirm('آرشیو حساس فایل‌ها برای گیرنده بکاپ ارسال شود؟');">
                @csrf
                <input type="hidden" name="form" value="files_backup_send_now">
                <button class="bg-amber-600 hover:bg-amber-700 text-white font-bold px-5 py-2.5 rounded-xl">ارسال آرشیو به تلگرام</button>
            </form>
        </div>
        @if ($canRestoreFiles)
        <form method="POST" enctype="multipart/form-data" action="{{ route('admin.features.files-restore.analyze') }}" class="border-t pt-4 flex flex-wrap items-end gap-3">
            @csrf
            <label class="text-sm font-bold">آپلود آرشیو فایل‌ها برای بازیابی
                <input type="file" name="archive" accept=".zip,application/zip" required class="block mt-1 text-sm">
            </label>
            <button class="rounded-xl bg-red-700 px-5 py-2.5 font-bold text-white">اعتبارسنجی آرشیو</button>
        </form>
        @if (!empty($filesRestorePending))
            <form method="POST" action="{{ route('admin.features.files-restore.apply') }}" class="border-t pt-4 space-y-3">
                @csrf
                <p class="text-sm font-bold">{{ $filesRestorePending['name'] }} — {{ number_format(count($filesRestorePending['catalog'])) }} فایل</p>
                <div class="grid md:grid-cols-2 gap-2 max-h-64 overflow-y-auto border rounded-xl p-3">
                    @foreach ($filesRestorePending['catalog'] as $name => $info)
                        <label class="flex items-center gap-2 text-xs break-all"><input type="checkbox" name="files[]" value="{{ $name }}" class="rounded"> <code>{{ $name }}</code></label>
                    @endforeach
                </div>
                <p class="text-xs text-red-700">فایل‌های انتخاب‌شده جایگزین می‌شوند. نسخه ایمنی فایل‌های فعلی پیش از جایگزینی در storage/app/backups نگه‌داری می‌شود.</p>
                <label class="block text-sm font-bold">رمز فعلی ادمین اصلی<input type="password" name="current_password" required autocomplete="current-password" class="mt-1 w-full md:w-96 border rounded-xl px-3 py-2"></label>
                @if (auth('admin')->user()?->totp_enabled)
                    <label class="block text-sm font-bold">کد دومرحله‌ای یا کد پشتیبان<input name="totp_code" required inputmode="numeric" class="mt-1 w-full md:w-64 border rounded-xl px-3 py-2"></label>
                @endif
                <label class="block text-sm font-bold">برای تأیید عبارت RESTORE FILES را وارد کنید<input name="confirm_text" required pattern="RESTORE FILES" class="mt-1 w-full md:w-64 border rounded-xl px-3 py-2 font-mono"></label>
                <label class="flex items-center gap-2 text-sm text-red-700"><input type="checkbox" name="understand" value="1" required> متوجه‌ام که فایل‌های انتخاب‌شده جایگزین می‌شوند.</label>
                <button class="rounded-xl bg-red-700 px-5 py-2.5 font-bold text-white" onclick="return confirm('فایل‌های انتخاب‌شده جایگزین شوند؟')">بازیابی فایل‌های انتخاب‌شده</button>
            </form>
        @endif
        @endif
    </section>
    @endif
</div>
@endsection
