@extends('layouts.admin', ['title' => 'کد تخفیف', 'active' => 'coupons'])

@section('content')
    @php $editing = $editing ?? null; @endphp

    <div class="card">
        <h2>{{ $editing ? 'ویرایش کد تخفیف محلی' : 'ساخت کد تخفیف محلی' }}</h2>
        <p class="muted">این کدها مستقل از پنل Connectix در همین دیتابیس ذخیره می‌شوند و در ربات کار می‌کنند. زمان‌ها به وقت تهران است؛ محدودیت مصرف فقط پس از پرداخت موفق محاسبه می‌شود.</p>

        <form method="post" action="{{ route('admin.coupons.store') }}" class="form-stack">
            @csrf
            @if ($editing)
                <input type="hidden" name="original_code" value="{{ $editing['code'] }}">
            @endif

            <div class="row">
                <div>
                    <label for="coupon-code">کد</label>
                    <input type="text" id="coupon-code" name="code" dir="ltr" required maxlength="40"
                           placeholder="WELCOME20" value="{{ old('code', $editing['code'] ?? '') }}">
                    @error('code')
                        <p class="muted">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="coupon-kind">نوع تخفیف</label>
                    <select id="coupon-kind" name="kind">
                        <option value="percent" @selected(old('kind', $editing['kind'] ?? 'percent') === 'percent')>درصدی</option>
                        <option value="fixed" @selected(old('kind', $editing['kind'] ?? 'percent') === 'fixed')>مبلغ ثابت (تومان)</option>
                    </select>
                </div>
                <div>
                    <label for="coupon-value">مقدار</label>
                    <input type="number" id="coupon-value" name="value" required min="1"
                           value="{{ old('value', $editing['value'] ?? '') }}">
                    @error('value')
                        <p class="muted">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="row">
                <div>
                    <label for="coupon-starts">شروع (اختیاری)</label>
                    <input type="datetime-local" id="coupon-starts" name="starts_at"
                           value="{{ old('starts_at', isset($editing['starts_at']) && $editing['starts_at'] ? substr(str_replace(' ', 'T', (string) $editing['starts_at']), 0, 16) : '') }}">
                </div>
                <div>
                    <label for="coupon-ends">پایان (اختیاری)</label>
                    <input type="datetime-local" id="coupon-ends" name="ends_at"
                           value="{{ old('ends_at', isset($editing['ends_at']) && $editing['ends_at'] ? substr(str_replace(' ', 'T', (string) $editing['ends_at']), 0, 16) : '') }}">
                    @error('ends_at')
                        <p class="muted">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="coupon-max-uses">سقف تعداد استفاده (خالی = بدون سقف؛ صفر = بستن استفاده جدید)</label>
                    <input type="number" id="coupon-max-uses" name="max_uses" min="0"
                           value="{{ old('max_uses', $editing['max_uses'] ?? '') }}">
                </div>
            </div>

            <div class="field">
                <label class="check">
                    <input type="checkbox" name="all_plans" value="1" @checked(old('all_plans', ! $editing || empty($editing['plan_ids'])))>
                    قابل استفاده برای همه پلن‌های محلی
                </label>
                <p class="muted">برای محدود کردن کد، این گزینه را بردارید و حداقل یک پلن محلی را انتخاب کنید.</p>
                <div class="grid grid-2">
                    @foreach ($localPlans as $plan)
                        <label class="check">
                            <input type="checkbox" name="plan_ids[]" value="{{ $plan['id'] }}"
                                   @checked(in_array((string) $plan['id'], array_map('strval', (array) old('plan_ids', $editing['plan_ids'] ?? [])), true))>
                            {{ $plan['title'] ?? $plan['id'] }}
                        </label>
                    @endforeach
                </div>
                @error('plan_ids')
                    <p class="muted">{{ $message }}</p>
                @enderror
            </div>

            <div class="field">
                <label for="coupon-note">یادداشت مدیر (اختیاری)</label>
                <input type="text" id="coupon-note" name="note" maxlength="255" value="{{ old('note', $editing['note'] ?? '') }}">
            </div>

            <label class="check">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editing ? (bool) $editing['is_active'] : true))>
                فعال
            </label>

            <div class="row row-spaced">
                <button type="submit">ذخیره کد</button>
                @if ($editing)
                    <a href="{{ route('admin.coupons.index') }}" class="btn ghost">انصراف</a>
                @endif
            </div>
        </form>
    </div>

    <div class="card">
        <h2>کدهای تخفیف پنل Connectix</h2>
        <p class="muted">این کدها از Seller API خوانده می‌شوند. سقف مصرف در دیتابیس همین ربات نگهداری می‌شود و تعداد استفاده فقط از پرداخت‌های موفق محاسبه خواهد شد.</p>
        @if ($remoteUnavailable)
            <p class="muted">در حال حاضر امکان دریافت فهرست کدهای پنل وجود ندارد؛ کدهای محلی همچنان مستقل کار می‌کنند.</p>
        @elseif ($remoteCoupons === [])
            <p class="muted">کد تخفیف فعالی از پنل Connectix دریافت نشد.</p>
        @else
            <div class="table-wrap">
                <table>
                    <thead><tr><th>کد</th><th>تخفیف</th><th>وضعیت</th><th>مصرف موفق</th><th>سقف محلی</th></tr></thead>
                    <tbody>
                        @foreach ($remoteCoupons as $coupon)
                            <tr>
                                <td class="ltr">{{ $coupon['coupon_code'] }}</td>
                                <td>{{ ! empty($coupon['per_cent']) ? ((int) $coupon['per_cent']).'٪' : number_format((int) ($coupon['amount'] ?? 0)).' تومان' }}</td>
                                <td><span class="badge {{ ($coupon['is_active'] ?? false) ? 'ok' : 'no' }}">{{ ($coupon['is_active'] ?? false) ? 'فعال' : 'غیرفعال' }}</span></td>
                                <td>{{ (int) $coupon['usage_count'] }}</td>
                                <td>
                                    <form method="post" action="{{ route('admin.coupons.remote-limit') }}" class="inline-form">
                                        @csrf
                                        <input type="hidden" name="coupon_code" value="{{ $coupon['coupon_code'] }}">
                                        <input type="number" name="usage_limit" min="0" value="{{ $coupon['usage_limit'] ?? '' }}" placeholder="بدون سقف" style="width:110px">
                                        <button type="submit" class="mini-btn">ذخیره</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card">
        <h2>کدهای محلی</h2>

        @if ($coupons === [])
            <p class="muted">هنوز کد تخفیفی نساخته‌اید.</p>
        @else
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>کد</th>
                            <th>تخفیف</th>
                            <th>بازه</th>
                            <th>استفاده</th>
                            <th>وضعیت</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($coupons as $coupon)
                            <tr>
                                <td class="ltr">{{ $coupon['code'] }}</td>
                                <td>{{ $coupon['kind'] === 'percent' ? ((int) $coupon['value']).'٪' : number_format((int) $coupon['value']).' تومان' }}</td>
                                <td class="muted">{{ $coupon['starts_at'] ?? '—' }} ← {{ $coupon['ends_at'] ?? '—' }}</td>
                                <td>{{ $coupon['used_count'] }}{{ (int) $coupon['max_uses'] > 0 ? ' / '.(int) $coupon['max_uses'] : '' }}</td>
                                <td><span class="badge {{ $coupon['is_active'] ? 'ok' : 'no' }}">{{ $coupon['is_active'] ? 'فعال' : 'غیرفعال' }}</span></td>
                                <td class="cell-actions">
                                    {{-- سه عملیات ردیف: تغییر وضعیت، ویرایش و حذف.
                                         فرم‌ها در یک سطر نمی‌توانند تودرتو باشند؛ هر
                                         کدام فرم مستقل خودش است. --}}
                                    <form method="post" action="{{ route('admin.coupons.toggle') }}" class="inline-form">
                                        @csrf
                                        <input type="hidden" name="code" value="{{ $coupon['code'] }}">
                                        <input type="hidden" name="on" value="{{ $coupon['is_active'] ? '0' : '1' }}">
                                        <button type="submit" class="mini-btn">{{ $coupon['is_active'] ? 'غیرفعال' : 'فعال‌سازی' }}</button>
                                    </form>
                                    <a href="{{ route('admin.coupons.index', ['edit' => $coupon['code']]) }}" class="mini-btn">ویرایش</a>
                                    <form method="post" action="{{ route('admin.coupons.destroy') }}" class="inline-form"
                                          data-confirm="کد تخفیف «{{ $coupon['code'] }}» حذف می‌شود و دیگر در ربات کار نمی‌کند."
                                          data-confirm-title="حذف کد تخفیف"
                                          data-confirm-accept="حذف کن">
                                        @csrf
                                        <input type="hidden" name="code" value="{{ $coupon['code'] }}">
                                        <button type="submit" class="mini-btn danger">حذف</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
