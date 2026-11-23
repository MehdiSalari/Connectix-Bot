@extends('layouts.admin')

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl font-black">🎁 مدیریت کدهای هدیه</h1>
            <p class="text-sm text-gray-500 mt-1">صدور، فروش، رهگیری، لغو و بازپرداخت کدهای هدیه</p>
        </div>
        <span class="text-xs text-gray-500">{{ number_format($total) }} رکورد</span>
    </div>

    @if ($flash)
        <div class="rounded-xl p-3 text-sm {{ ($flash['type'] ?? '') === 'success' ? 'bg-emerald-50 text-emerald-800' : 'bg-red-50 text-red-800' }}">{{ $flash['text'] ?? '' }}</div>
    @endif

    <div class="grid grid-cols-2 xl:grid-cols-5 gap-3">
        @foreach ([['کدهای فعال', $stats['active']], ['استفاده‌شده', $stats['redeemed']], ['لغوشده', $stats['cancelled']], ['نیازمند بررسی', $stats['review']], ['فروش کدها (تومان)', number_format($stats['sold'])]] as [$label, $value])
            <div class="rounded-2xl border border-gray-200 bg-white p-4">
                <div class="text-xs text-gray-500">{{ $label }}</div>
                <div class="text-xl font-black mt-2">{{ $value }}</div>
            </div>
        @endforeach
    </div>

    <form method="POST" action="{{ route('admin.gifts.store') }}" class="rounded-2xl border border-gray-200 bg-white p-5 space-y-4">
        @csrf
        <input type="hidden" name="action" value="settings">
        <input type="hidden" name="excluded_present" value="1">
        <h2 class="font-black">تنظیمات فروش و دریافت هدیه</h2>
        <label class="flex items-center gap-2 text-sm font-bold"><input type="checkbox" name="enabled" value="1" @checked($settings['enabled'])> فعال بودن بخش هدیه در ربات</label>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="allow_message" value="1" @checked($settings['allow_message'])> خریدار بتواند پیام شخصی اضافه کند</label>
        <label class="block text-sm">اعتبار پیش‌فرض کد (روز؛ صفر یعنی بدون انقضا)
            <input type="number" min="0" max="3650" name="expire_days" value="{{ $settings['expire_days'] }}" class="mt-1 block w-full md:w-64 rounded-xl border border-gray-300 px-3 py-2">
        </label>
        <label class="block text-sm">متن معرفی
            <textarea name="intro_text" data-premium-emoji="text" rows="2" maxlength="600" class="mt-1 block w-full rounded-xl border border-gray-300 p-3">{{ $settings['intro_text'] }}</textarea>
        </label>
        <label class="block text-sm">قالب پیام اشتراک‌گذاری (متغیرها: {code}، {link}، {plan}، {expires}، {message})
            <textarea name="share_text" data-premium-emoji="text" rows="3" maxlength="1200" class="mt-1 block w-full rounded-xl border border-gray-300 p-3">{{ $settings['share_text'] }}</textarea>
        </label>
        <div>
            <div class="text-sm font-bold mb-2">پلن‌های مستثنا از فروش عمومی هدیه</div>
            <div class="grid sm:grid-cols-2 xl:grid-cols-3 gap-2 max-h-56 overflow-y-auto rounded-xl border border-gray-100 p-3">
                @foreach ($plans as $plan)
                    <label class="flex items-center gap-2 text-xs"><input type="checkbox" name="excluded[]" value="{{ $plan['id'] }}" @checked(in_array((string) $plan['id'], $settings['excluded'], true))> {{ $plan['title'] ?? $plan['id'] }}</label>
                @endforeach
            </div>
        </div>
        <button class="rounded-xl bg-violet-600 px-5 py-2.5 font-bold text-white">ذخیره تنظیمات</button>
    </form>

    <form method="POST" action="{{ route('admin.gifts.store') }}" class="rounded-2xl border border-gray-200 bg-white p-5 space-y-4">
        @csrf
        <input type="hidden" name="action" value="issue">
        <h2 class="font-black">صدور کد هدیه رایگان/کمپینی</h2>
        <div class="grid md:grid-cols-2 xl:grid-cols-4 gap-3">
            <label class="text-sm">پلن
                <select name="plan_id" required class="mt-1 block w-full rounded-xl border border-gray-300 px-3 py-2">
                    <option value="">انتخاب پلن</option>
                    @foreach ($plans as $plan)
                        <option value="{{ $plan['id'] }}">{{ $plan['title'] ?? $plan['id'] }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm">تعداد (۱ تا ۱۰۰)
                <input type="number" name="count" min="1" max="100" value="1" required class="mt-1 block w-full rounded-xl border border-gray-300 px-3 py-2">
            </label>
            <label class="text-sm">اعتبار (روز؛ صفر یعنی بدون انقضا)
                <input type="number" name="expire_days" min="0" max="3650" value="{{ $settings['expire_days'] }}" required class="mt-1 block w-full rounded-xl border border-gray-300 px-3 py-2">
            </label>
            <label class="text-sm">یادداشت داخلی
                <input type="text" name="note" maxlength="250" class="mt-1 block w-full rounded-xl border border-gray-300 px-3 py-2">
            </label>
        </div>
        <button class="rounded-xl bg-emerald-600 px-5 py-2.5 font-bold text-white">صدور کد</button>
    </form>

    <form method="GET" action="{{ route('admin.gifts.index') }}" class="rounded-2xl border border-gray-200 bg-white p-4 flex flex-wrap gap-2">
        <input name="q" value="{{ $search }}" placeholder="کد، شناسه خریدار/گیرنده یا یادداشت" class="min-w-64 flex-1 rounded-xl border border-gray-300 px-3 py-2 text-sm">
        <select name="status" class="rounded-xl border border-gray-300 px-3 py-2 text-sm">
            <option value="">همه وضعیت‌ها</option>
            @foreach (['active' => 'فعال', 'expired' => 'منقضی', 'processing' => 'در حال فعال‌سازی', 'manual_review' => 'بررسی دستی', 'redeemed' => 'استفاده‌شده', 'cancelled' => 'لغوشده'] as $key => $label)
                <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
            @endforeach
        </select>
        <button class="rounded-xl bg-gray-800 px-5 py-2 text-sm font-bold text-white">جستجو</button>
    </form>

    <div class="overflow-x-auto rounded-2xl border border-gray-200 bg-white">
        <table class="w-full text-right text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500"><tr><th class="p-3">کد</th><th class="p-3">پلن</th><th class="p-3">قیمت</th><th class="p-3">منبع/خریدار</th><th class="p-3">گیرنده</th><th class="p-3">وضعیت</th><th class="p-3">انقضا</th><th class="p-3">عملیات</th></tr></thead>
            <tbody>
            @forelse ($gifts as $gift)
                <tr class="border-t border-gray-100 align-top">
                    <td class="p-3 font-mono whitespace-nowrap">{{ $gift->code }}<div class="text-[10px] text-gray-400">#{{ $gift->id }}</div></td>
                    <td class="p-3">{{ $gift->plan_title }}@if($gift->note)<div class="text-[10px] text-gray-400">یادداشت: {{ $gift->note }}</div>@endif @if($gift->message)<div class="mt-1 max-w-xs break-words text-xs text-gray-500">پیام: {{ $gift->message }}</div>@endif</td>
                    <td class="p-3 whitespace-nowrap">{{ number_format($gift->price) }}</td>
                    <td class="p-3"><div>{{ $gift->source === 'admin' ? 'مدیریتی' : 'خرید کاربر' }}</div><div class="font-mono text-xs text-gray-500">{{ $gift->buyer_chat_id ?: '—' }}</div></td>
                    <td class="p-3 font-mono text-xs">{{ $gift->redeemed_by ?: '—' }}@if($gift->client_id)<div>{{ $gift->client_id }}</div>@endif</td>
                    <td class="p-3">{{ app(\App\Services\Features\GiftService::class)->statusLabel($gift) }}@if($gift->provisioning_error)<div class="mt-1 max-w-xs break-words text-[10px] text-amber-700">{{ $gift->provisioning_error }}</div>@endif</td>
                    <td class="p-3 whitespace-nowrap">{{ $gift->expires_at?->timezone('Asia/Tehran')->format('Y/m/d H:i') ?: 'بدون انقضا' }}</td>
                    <td class="p-3">
                        @if ($gift->status === 'active')
                            <form method="POST" action="{{ route('admin.gifts.store') }}" class="space-y-2">
                                @csrf<input type="hidden" name="action" value="cancel"><input type="hidden" name="gift_id" value="{{ $gift->id }}">
                                @if($gift->source === 'user' && $gift->price > 0)<label class="flex items-center gap-1 text-xs"><input type="checkbox" name="refund" value="1" checked> بازپرداخت</label>@endif
                                <button class="text-xs font-bold text-red-600" onclick="return confirm('این کد لغو شود؟')">لغو کد</button>
                            </form>
                        @elseif ($gift->status === 'manual_review')
                            <form method="POST" action="{{ route('admin.gifts.store') }}" class="min-w-56 space-y-2">
                                @csrf<input type="hidden" name="action" value="resolve"><input type="hidden" name="gift_id" value="{{ $gift->id }}">
                                <select name="resolution" class="w-full rounded-lg border border-gray-300 px-2 py-1 text-xs" required>
                                    <option value="complete">اکانت ساخته شده؛ تحویل دستی</option>
                                    <option value="release">اکانتی ساخته نشده؛ آزادسازی کد</option>
                                    @if($gift->source === 'user' && $gift->price > 0 && !$gift->refunded_at)<option value="refund">اکانتی ساخته نشده؛ بازپرداخت</option>@endif
                                </select>
                                <input type="text" name="client_id" maxlength="100" value="{{ $gift->client_id }}" placeholder="شناسه اکانت (برای تأیید ایجاد)" dir="ltr" class="w-full rounded-lg border border-gray-300 px-2 py-1 text-xs font-mono">
                                <button class="text-xs font-bold text-amber-700" onclick="return confirm('فقط پس از بررسی وضعیت واقعی پنل، این تصمیم ثبت شود. هیچ درخواست ساختی ارسال نخواهد شد.')">ثبت نتیجه بررسی دستی</button>
                            </form>
                        @else
                            <span class="text-xs text-gray-400">—</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="p-8 text-center text-gray-400">کدی پیدا نشد.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
