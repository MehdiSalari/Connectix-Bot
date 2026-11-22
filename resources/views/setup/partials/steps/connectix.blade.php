<div class="alert {{ $stepData['hasToken'] ? 'ok' : 'warn' }}">
    @if ($stepData['hasToken'])
        توکن Seller API ثبت شده است. مقدار آن برای امنیت نمایش داده نمی‌شود.
    @else
        اتصال به Seller API اختیاری است؛ در v8 ورود با ایمیل/رمز فروشنده وجود ندارد. برای استفاده از پنل محلی می‌توانید این مرحله را بدون توکن ادامه دهید.
    @endif
</div>

<form method="post" action="{{ route('setup.connectix') }}">
    @csrf

    <h3>توکن Seller API نسخه ۸</h3>
    <p class="muted">توکن را از بخش مدیریت حساب فروشنده دریافت کنید. آدرس API ثابت است و از <code>seller-api.connectix.vip/externel/v1</code> استفاده می‌شود.</p>

    <div class="field">
        <label for="token">توکن API (اختیاری)</label>
        <input type="password" id="token" name="token" autocomplete="off">
    </div>

    <p class="muted">توکن در فایل <code>.env</code> ذخیره می‌شود، نه در کد یا فایل قابل‌دسترسی وب؛ مقدار آن هرگز دوباره نمایش داده نمی‌شود.</p>

    <div class="actions">
        <button type="submit">آزمایش اتصال و ادامه</button>
        <a href="{{ route('setup.show', ['step' => $step->previous()->value]) }}">
            <button type="button" class="secondary">مرحله قبل</button>
        </a>
    </div>
</form>
