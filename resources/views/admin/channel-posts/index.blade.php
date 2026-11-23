@extends('layouts.admin', ['title' => 'ارسال پست به کانال', 'active' => 'channel-posts'])

@section('content')
    @if (session('success')) <div class="alert success">{{ session('success') }} @if (session('channel_post_link')) <a href="{{ session('channel_post_link') }}" target="_blank" rel="noopener">مشاهده پست</a> @endif</div> @endif
    @if (session('error')) <div class="alert danger">{{ session('error') }}</div> @endif

    <div class="card">
        <h2>کانال‌ها و گروه‌ها</h2>
        <p class="muted">ربات باید در کانال ادمین و دارای مجوز ارسال پیام باشد. هنگام افزودن، دسترسی با Telegram بررسی می‌شود.</p>
        <form method="post" action="{{ route('admin.channel-posts.channels.store') }}" class="row">
            @csrf
            <input name="chat" dir="ltr" placeholder="@MyChannel یا -1001234567890" required>
            <button type="submit">بررسی و افزودن کانال</button>
        </form>
        <table>
            <thead><tr><th>عنوان</th><th>شناسه</th><th></th></tr></thead>
            <tbody>
                @forelse ($channels as $channel)
                    <tr>
                        <td>{{ $channel['title'] ?? $channel['chat'] }}</td>
                        <td dir="ltr">{{ $channel['chat'] }}</td>
                        <td>
                            <form method="post" action="{{ route('admin.channel-posts.channels.destroy') }}" class="inline-form" data-confirm="این کانال از فهرست حذف شود؟">
                                @csrf <input type="hidden" name="chat" value="{{ $channel['chat'] }}">
                                <button class="btn danger" type="submit">حذف</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="muted">هنوز کانالی ثبت نشده است.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="card">
        <h2>ساخت و ارسال پست</h2>
        <p class="muted">متن بدون تصویر تا ۴۰۹۶ و کپشن تصویر تا ۱۰۲۴ کاراکتر. تصویر JPG، PNG یا WebP تا ۱۰ مگابایت.</p>
        <form method="post" enctype="multipart/form-data" class="form-stack">
            @csrf
            <label>کانال مقصد</label>
            <select name="chat" required>
                <option value="">انتخاب کانال</option>
                @foreach ($channels as $channel)
                    <option value="{{ $channel['chat'] }}" @selected(old('chat') === $channel['chat'])>{{ $channel['title'] ?? $channel['chat'] }} ({{ $channel['chat'] }})</option>
                @endforeach
            </select>
            <label>یا شناسه کانال را دستی وارد کنید</label>
            <input name="chat_manual" dir="ltr" placeholder="@MyChannel یا -100…" value="{{ old('chat_manual') }}">
            <label>متن پست (HTML تلگرام)</label>
            <textarea name="text" data-premium-emoji="text" data-premium-save="htmlnone" rows="7" maxlength="4096" placeholder="متن پیام…">{{ old('text') }}</textarea>
            <label>تصویر (اختیاری)</label>
            <input type="file" name="photo" accept="image/jpeg,image/png,image/webp">
            <label>یا نشانی تصویر</label>
            <input type="url" name="photo_url" dir="ltr" placeholder="https://example.com/image.jpg" value="{{ old('photo_url') }}">

            <div class="row">
                <label><input type="checkbox" name="silent" value="1" @checked(old('silent'))> ارسال بی‌صدا</label>
                <label><input type="checkbox" name="protect" value="1" @checked(old('protect'))> جلوگیری از ذخیره/فوروارد</label>
                <label><input type="checkbox" name="no_preview" value="1" @checked(old('no_preview'))> غیرفعال‌کردن پیش‌نمایش لینک</label>
                <label><input type="checkbox" name="pin" value="1" @checked(old('pin'))> پین‌کردن پس از ارسال</label>
            </div>

            <div class="card" style="padding:14px">
                <h3>دکمه‌های لینک رنگی</h3>
                <p class="muted">حداکثر ۱۲ ردیف و ۴ دکمه در هر ردیف. شناسه ایموجی پرمیوم اختیاری است.</p>
                <div id="channel-post-button-editor" data-old="{{ json_encode(old('rows', []), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG) }}"></div>
            </div>
            <div class="row">
                <button type="submit" formaction="{{ route('admin.channel-posts.preview') }}">ارسال نمونه به تلگرام من</button>
                <button type="submit" formaction="{{ route('admin.channel-posts.send') }}">ارسال در کانال</button>
            </div>
        </form>
    </div>

    <div class="card">
        <h2>تاریخچه ارسال‌ها</h2>
        <table>
            <thead><tr><th>زمان</th><th>کانال</th><th>پیش‌نمایش</th><th>پیوند</th></tr></thead>
            <tbody>
                @forelse ($history as $item)
                    <tr>
                        <td>{{ $item['at'] ?? '' }}</td>
                        <td dir="ltr">{{ $item['chat'] ?? '' }}</td>
                        <td>{{ $item['preview'] ?? '' }}</td>
                        <td>@if (!empty($item['link'])) <a href="{{ $item['link'] }}" target="_blank" rel="noopener">مشاهده</a> @else — @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="muted">تاریخچه‌ای وجود ندارد.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <script>
        (function () {
            const root = document.getElementById('channel-post-button-editor');
            if (!root) return;
            let rows = [];
            try { rows = JSON.parse(root.dataset.old || '[]'); } catch (_) { rows = []; }
            const colors = [['primary', 'آبی'], ['success', 'سبز'], ['danger', 'قرمز'], ['none', 'بدون رنگ']];
            let nextRowIndex = 0;
            function field(type, name, placeholder, value, dir) {
                const el = document.createElement(type === 'select' ? 'select' : 'input');
                el.name = name;
                if (type !== 'select') { el.type = 'text'; el.placeholder = placeholder; el.value = value || ''; }
                if (dir) el.dir = dir;
                if (type === 'select') {
                    colors.forEach(([key, label]) => { const option = document.createElement('option'); option.value = key; option.textContent = label; option.selected = key === (value || 'primary'); el.appendChild(option); });
                }
                return el;
            }
            function button(row, rowIndex, buttonIndex, data) {
                const wrap = document.createElement('div'); wrap.className = 'row';
                wrap.append(
                    field('input', `rows[${rowIndex}][${buttonIndex}][icon]`, 'شناسه ایموجی', data?.icon, 'ltr'),
                    field('input', `rows[${rowIndex}][${buttonIndex}][text]`, 'متن دکمه', data?.text),
                    field('input', `rows[${rowIndex}][${buttonIndex}][url]`, 'https://… یا @username', data?.url, 'ltr'),
                    field('select', `rows[${rowIndex}][${buttonIndex}][color]`, '', data?.color)
                );
                const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'btn danger'; remove.textContent = 'حذف دکمه'; remove.onclick = () => wrap.remove(); wrap.appendChild(remove);
                row.querySelector('.channel-post-buttons').appendChild(wrap);
            }
            function addRow(data) {
                const rowIndex = nextRowIndex++;
                if (root.querySelectorAll('.channel-post-row').length >= 12) return;
                const row = document.createElement('div'); row.className = 'channel-post-row card'; row.style.padding = '12px';
                const buttons = document.createElement('div'); buttons.className = 'channel-post-buttons'; row.appendChild(buttons);
                let nextButtonIndex = 0;
                const addButton = (item) => { if (nextButtonIndex < 4) button(row, rowIndex, nextButtonIndex++, item); };
                const actions = document.createElement('div'); actions.className = 'row';
                const add = document.createElement('button'); add.type = 'button'; add.textContent = '+ دکمه'; add.onclick = () => addButton(null);
                const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'btn danger'; remove.textContent = 'حذف ردیف'; remove.onclick = () => row.remove();
                actions.append(add, remove); row.appendChild(actions); root.appendChild(row);
                (Array.isArray(data) && data.length ? data.slice(0, 4) : [null]).forEach(addButton);
            }
            (Array.isArray(rows) && rows.length ? rows.slice(0, 12) : [[]]).forEach(addRow);
            const addRowButton = document.createElement('button'); addRowButton.type = 'button'; addRowButton.textContent = '+ ردیف جدید'; addRowButton.onclick = () => addRow([]); root.appendChild(addRowButton);
        })();
    </script>
@endsection
