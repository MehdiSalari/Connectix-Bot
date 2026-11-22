@extends('layouts.admin')

@section('content')
    <div class="admin-page">
    <div class="page-header">
        <div>
            <h1>حساب‌های فروشنده Connectix</h1>
            <p class="page-desc">توکن‌ها به‌صورت رمزنگاری‌شده ذخیره می‌شوند و مقدار آن‌ها در این صفحه نمایش داده نمی‌شود. آدرس رسمی API: <span dir="ltr">{{ $baseUrl }}</span></p>
        </div>
    </div>

    @if ($legacyFallback)
        <div class="card"><div class="card-body">توکن قدیمی محیط برنامه فقط هنگام در دسترس نبودن مخزن حساب‌ها fallback است؛ خالی بودن فهرست یا غیرفعال بودن همه حساب‌ها باعث توقف امن درخواست می‌شود.</div></div>
    @endif

    <section class="card">
        <div class="card-header"><h3>افزودن حساب فروشنده</h3></div>
        <div class="card-body">
        <form method="POST" action="{{ route('admin.connectix-accounts.save') }}" class="form-grid two">
            @csrf
            <label>نام حساب
                <input name="name" value="{{ old('name') }}" maxlength="100" required>
            </label>
            <label>توکن فروشنده
                <input name="secret" type="password" value="" autocomplete="new-password" required dir="ltr">
            </label>
            <label>اولویت
                <input name="priority" type="number" value="{{ old('priority', 0) }}" required>
            </label>
            <label class="checkbox-label"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', true))> فعال</label>
            <button type="submit">ذخیره حساب</button>
        </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h3>حساب‌های ثبت‌شده</h3></div>
        <div class="card-body">
        @forelse ($accounts as $account)
            <article class="card" style="margin-bottom: 1rem">
                <div class="card-body">
                <form method="POST" action="{{ route('admin.connectix-accounts.save') }}" class="form-grid two">
                    @csrf
                    <input type="hidden" name="id" value="{{ $account['id'] }}">
                    <label>نام حساب
                        <input name="name" value="{{ $account['name'] }}" maxlength="100" required>
                    </label>
                    <label>توکن جدید (خالی = حفظ توکن فعلی)
                        <input name="secret" type="password" value="" autocomplete="new-password" dir="ltr">
                    </label>
                    <label>اولویت
                        <input name="priority" type="number" value="{{ $account['priority'] }}" required>
                    </label>
                    <label class="checkbox-label"><input type="checkbox" name="is_active" value="1" @checked($account['is_active'])> فعال</label>
                    <p>شناسه: {{ $account['id'] }} · اولویت: {{ $account['priority'] }} · مشتریان متصل: {{ $account['owner_count'] }} · {{ $account['has_secret'] ? 'توکن ثبت شده' : 'توکن ثبت نشده' }}</p>
                    @if ($account['breaker_open'])
                        <p class="text-danger">مدار محافظ باز است · HTTP {{ $account['last_fail_code'] ?? 'نامشخص' }} · {{ $account['last_fail_at'] ? \Illuminate\Support\Carbon::createFromTimestamp((int) $account['last_fail_at'])->diffForHumans() : 'زمان نامشخص' }}</p>
                    @else
                        <p class="text-muted">مدار محافظ بسته است</p>
                    @endif
                    <button type="submit">ذخیره تغییرات</button>
                </form>
                <form method="POST" action="{{ route('admin.connectix-accounts.delete') }}" onsubmit="return confirm('این حساب حذف شود؟')">
                    @csrf
                    <input type="hidden" name="id" value="{{ $account['id'] }}">
                    <button type="submit" class="button-danger">حذف حساب</button>
                </form>
                <form method="POST" action="{{ route('admin.connectix-accounts.test') }}">
                    @csrf
                    <input type="hidden" name="id" value="{{ $account['id'] }}">
                    <button type="submit" class="btn btn-sm btn-secondary">تست توکن</button>
                </form>
                </div>
            </article>
        @empty
            <p>هنوز حساب فروشنده‌ای ثبت نشده است.</p>
        @endforelse
        </div>
    </section>
    </div>
@endsection
