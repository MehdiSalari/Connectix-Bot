@extends('layouts.admin')

@section('content')
<div class="max-w-6xl mx-auto space-y-6">
    <section class="bg-white rounded-2xl shadow p-6 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div><h1 class="font-black text-xl">پایش سلامت سیستم</h1><p class="text-sm text-gray-500 mt-1">آخرین بررسی: {{ $health['last'] ?: 'هنوز اجرا نشده' }}</p></div>
            <form method="POST" action="{{ route('admin.monitoring.check') }}">@csrf<button class="rounded-xl bg-sky-700 text-white px-4 py-2">بررسی سلامت اکنون</button></form>
        </div>
        <form method="POST" action="{{ route('admin.monitoring.store') }}" class="border-t pt-4 space-y-4">
            @csrf<input type="hidden" name="form" value="health">
            <label class="flex items-center gap-2 font-bold"><input type="checkbox" name="on" value="1" @checked($health['settings']['on'])> پایش خودکار فعال باشد</label>
            <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
                @foreach (['interval'=>'فاصله بررسی (دقیقه)','window'=>'پنجره سفارش (دقیقه)','rate'=>'درصد خطا','min_orders'=>'حداقل سفارش','streak'=>'توالی خطا','panel_fails'=>'خطای متوالی پنل','cooldown'=>'فاصله هشدار (دقیقه)'] as $key=>$label)
                    <label class="text-sm font-bold">{{ $label }}<input type="number" name="{{ $key }}" value="{{ $health['settings'][$key] }}" required class="mt-1 w-full rounded-lg border px-3 py-2"></label>
                @endforeach
                <label class="text-sm font-bold">گیرنده هشدار<select name="target" class="mt-1 w-full rounded-lg border px-3 py-2"><option value="main" @selected($health['settings']['target']==='main')>ادمین اصلی</option><option value="all" @selected($health['settings']['target']==='all')>همه ادمین‌ها</option></select></label>
            </div>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="recovery" value="1" @checked($health['settings']['recovery'])> هنگام رفع مشکل پیام بازیابی ارسال شود</label>
            <button class="rounded-xl bg-violet-700 text-white px-5 py-2">ذخیره تنظیمات سلامت</button>
        </form>
        @if ($health['state'])<div class="border-t pt-3"><h2 class="font-bold mb-2">موارد در وضعیت هشدار</h2><ul class="text-sm space-y-1">@foreach ($health['state'] as $key=>$state)<li>{{ $key }} — {{ !empty($state['bad_since']) ? date('Y-m-d H:i', $state['bad_since']) : 'در دوره بازیابی' }}</li>@endforeach</ul></div>@endif
    </section>

    <section class="bg-white rounded-2xl shadow p-6 space-y-4">
        <h2 class="font-black text-lg">محافظ اسپم تلگرام</h2><p class="text-sm text-gray-500">برای هر کاربر پنجره لغزان مستقل دارد؛ مدیران ربات محدود نمی‌شوند. در صورت خطای ذخیره وضعیت، محدودکننده fail-open است.</p>
        <form method="POST" action="{{ route('admin.monitoring.store') }}" class="space-y-4">@csrf<input type="hidden" name="form" value="flood">
            <label class="flex items-center gap-2 font-bold"><input type="checkbox" name="on" value="1" @checked($flood['on'])> محافظ اسپم فعال باشد</label>
            <div class="grid sm:grid-cols-3 gap-3">
                <label class="text-sm font-bold">حداکثر پیام/کلیک<input type="number" name="max" min="3" max="200" value="{{ $flood['max'] }}" class="mt-1 w-full rounded-lg border px-3 py-2"></label>
                <label class="text-sm font-bold">پنجره زمانی (ثانیه)<input type="number" name="flood_window" min="2" max="120" value="{{ $flood['window'] }}" class="mt-1 w-full rounded-lg border px-3 py-2"></label>
                <label class="text-sm font-bold">مدت مسدودی (ثانیه)<input type="number" name="block" min="10" max="3600" value="{{ $flood['block'] }}" class="mt-1 w-full rounded-lg border px-3 py-2"></label>
            </div><button class="rounded-xl bg-violet-700 text-white px-5 py-2">ذخیره محافظ اسپم</button>
        </form>
    </section>

    <section class="bg-white rounded-2xl shadow p-6 space-y-3">
        <h2 class="font-black text-lg">وضعیت زمان‌بند لاراول</h2>
        <p class="text-xs text-gray-500">وضعیت‌ها از heartbeat اجرای scheduler و اجرای taskهای instrument شده ثبت می‌شوند. اجرای واقعی cron روی هاست باید جداگانه تأیید شود.</p>
        <div class="overflow-x-auto"><table class="w-full text-sm text-right"><thead><tr class="border-b text-gray-500"><th class="py-2">کار</th><th>وضعیت</th><th>آخرین اجرا</th><th>تعداد اجرا</th><th>خطا</th></tr></thead><tbody>
            @foreach ($cron as $job)<tr class="border-b"><td class="py-2 font-bold">{{ $job['label'] }}</td><td>{{ ['ok'=>'سالم','running'=>'در حال اجرا','error'=>'خطا','late'=>'با تأخیر','never'=>'ثبت نشده'][$job['status']] ?? $job['status'] }}</td><td>{{ !empty($job['record']['end']) ? date('Y-m-d H:i:s',$job['record']['end']) : '—' }}</td><td>{{ $job['record']['runs'] ?? 0 }}</td><td>{{ $job['record']['fails'] ?? 0 }}</td></tr>@endforeach
        </tbody></table></div>
    </section>
</div>
@endsection
