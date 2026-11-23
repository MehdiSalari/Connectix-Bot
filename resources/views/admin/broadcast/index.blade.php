@extends('layouts.admin', ['title' => 'پیام همگانی', 'active' => 'broadcast'])

@section('content')
    <div class="card">
        <h2>ارسال پیام همگانی</h2>

        @if (! empty($running))
            <div class="flash warning">
                یک ارسال در حال اجراست ({{ number_format($sent ?? 0) }} نفر ارسال شده). اتصال گزارش با رفرش صفحه بازیابی می‌شود.
            </div>
        @endif

        <form id="broadcast-form" method="post" action="{{ route('admin.broadcast.start') }}" enctype="multipart/form-data">
            @csrf
            <div>
                <label>نوع ارسال</label>
                <select name="type" id="broadcast-type">
                    <option value="SEND">ارسال متن / رسانه</option>
                    <option value="COPY">کپی پیام از چت مبدأ (بدون برچسب فوروارد)</option>
                    <option value="FORWARD">فوروارد پیام</option>
                </select>
            </div>
            <div id="broadcast-source" style="display:none">
                <label>شناسه چت مبدأ</label>
                <input name="from_chat_id" placeholder="مثلاً -1001234567890">
                <label>شناسه پیام مبدأ</label>
                <input name="message_id" inputmode="numeric" placeholder="مثلاً 123">
            </div>
            <div>
                <label>متن پیام</label>
                <textarea name="message" id="broadcast-message" data-premium-emoji="text" data-premium-save="htmlnone" placeholder="متن پیام به همه کاربران..."></textarea>
            </div>
            <div>
                <label>رسانه (اختیاری)</label>
                <input type="file" name="media">
            </div>
            <div>
                <label>مخاطبان</label>
                <select name="segment" id="broadcast-segment">
                    <option value="all">همه کاربران</option>
                    <option value="buyers">خریداران</option>
                    <option value="non_buyers">کاربران بدون خرید موفق</option>
                    <option value="inactive_days">خریداران غیرفعال</option>
                    <option value="test_users">کاربران تست</option>
                    <option value="joined_between">بازه عضویت</option>
                </select>
                <div id="broadcast-segment-days" style="display:none"><label>حداقل روز غیرفعالی</label><input type="number" name="segment_days" min="1" max="3650" value="30"></div>
                <div id="broadcast-segment-dates" style="display:none"><label>از تاریخ</label><input type="date" name="segment_from"><label>تا تاریخ</label><input type="date" name="segment_to"></div>
                <p id="broadcast-segment-count" class="muted">تعداد مخاطبان پس از انتخاب معیار محاسبه می‌شود.</p>
            </div>
            <div>
                <label><input type="checkbox" name="pin" value="1"> پیام ارسال‌شده به‌صورت خودکار سنجاق شود (در صورت امکان)</label>
            </div>
            <div>
                <label>
                    <input type="checkbox" name="test" value="1" id="broadcast-test">
                    حالت تست — فقط برای خودم ارسال شود
                </label>
            </div>
            <div style="margin-top:16px">
                <button type="submit" id="broadcast-send">شروع ارسال</button>
            </div>
        </form>
        <button type="button" id="broadcast-stop" style="margin-top:12px" {{ empty($running) ? 'disabled' : '' }}>توقف ارسال فعال</button>
    </div>

    <div class="card">
        <h3>زمان‌بندی کپی پیام تلگرام</h3>
        <form id="broadcast-schedule-form" method="post" action="{{ route('admin.broadcast.schedule') }}">
            @csrf
            <label>شناسه چت مبدأ</label><input name="source_chat_id" required>
            <label>شناسه پیام</label><input name="source_message_id" required>
            <label>زمان اجرا</label><input type="datetime-local" name="scheduled_at" required>
            <button type="submit">ثبت زمان‌بندی</button>
        </form>
    </div>

    <div class="card">
        <h3>تاریخچه ارسال‌ها</h3>
        <div style="overflow-x:auto">
            <table>
                <thead><tr><th>شناسه</th><th>مخاطبان</th><th>نوع</th><th>پین</th><th>کل</th><th>موفق</th><th>ناموفق</th><th>بلاک</th><th>وضعیت</th><th>زمان</th></tr></thead>
                <tbody>
                @forelse ($history as $item)
                    <tr>
                        <td>#{{ $item->id }}</td><td>{{ $item->segment_label ?? 'همه کاربران' }}</td><td>{{ $item->type }}</td>
                        <td>{{ $item->is_pinned ? 'بله' : 'خیر' }}</td><td>{{ number_format($item->total_count) }}</td>
                        <td>{{ number_format($item->success_count) }}</td><td>{{ number_format($item->failed_count) }}</td>
                        <td>{{ number_format($item->blocked_count) }}</td><td>{{ $item->status }}</td><td>{{ $item->created_at }}</td>
                    </tr>
                @empty
                    <tr><td colspan="10">هنوز ارسالی ثبت نشده است.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card" id="broadcast-log-card" style="display:none">
        <h2>گزارش ارسال</h2>
        <p id="broadcast-counter" class="muted"></p>
        <div id="broadcast-log" style="font-size:13px; max-height:320px; overflow:auto; direction:ltr; text-align:left">
        </div>
    </div>

    <script>
        (function () {
            const form = document.getElementById('broadcast-form');
            const sendBtn = document.getElementById('broadcast-send');
            const logCard = document.getElementById('broadcast-log-card');
            const log = document.getElementById('broadcast-log');
            const counter = document.getElementById('broadcast-counter');
            const stopButton = document.getElementById('broadcast-stop');

            const type = document.getElementById('broadcast-type');
            const message = document.getElementById('broadcast-message');
            const segment = document.getElementById('broadcast-segment');
            function syncFields() {
                const sourceMode = type.value !== 'SEND';
                document.getElementById('broadcast-source').style.display = sourceMode ? 'block' : 'none';
                message.required = !sourceMode;
                document.getElementById('broadcast-segment-days').style.display = segment.value === 'inactive_days' ? 'block' : 'none';
                document.getElementById('broadcast-segment-dates').style.display = segment.value === 'joined_between' ? 'block' : 'none';
                refreshSegmentCount();
            }
            type.addEventListener('change', syncFields);
            segment.addEventListener('change', syncFields);
            syncFields();

            let segmentCountRequest = null;
            function refreshSegmentCount() {
                const params = new URLSearchParams({
                    segment: segment.value,
                    days: form.elements.segment_days.value || '30',
                    from: form.elements.segment_from.value || '',
                    to: form.elements.segment_to.value || ''
                });
                if (segmentCountRequest) segmentCountRequest.abort();
                segmentCountRequest = new AbortController();
                fetch(@json(route('admin.broadcast.segment-count')) + '?' + params, {signal: segmentCountRequest.signal, headers: {'Accept': 'application/json'}})
                    .then(r => r.json())
                    .then(data => { document.getElementById('broadcast-segment-count').textContent = 'مخاطبان هدف: ' + new Intl.NumberFormat('fa-IR').format(data.count) + ' نفر'; })
                    .catch(() => {});
            }
            form.elements.segment_days.addEventListener('change', refreshSegmentCount);
            form.elements.segment_from.addEventListener('change', refreshSegmentCount);
            form.elements.segment_to.addEventListener('change', refreshSegmentCount);

            document.getElementById('broadcast-stop').addEventListener('click', function () {
                fetch(@json(route('admin.broadcast.stop')), {method: 'POST', headers: {'X-CSRF-TOKEN': @json(csrf_token()), 'Accept': 'application/json'}})
                    .then(r => r.json()).then(data => appendLog(data.success ? 'درخواست توقف ثبت شد.' : 'ارسال فعالی برای توقف وجود ندارد.', data.success ? 'done' : 'error'));
            });

            document.getElementById('broadcast-schedule-form').addEventListener('submit', function (event) {
                event.preventDefault();
                fetch(this.action, {method: 'POST', body: new FormData(this), headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}})
                    .then(r => r.json()).then(data => appendLog(data.success ? 'زمان‌بندی با شناسه #' + data.scheduled_id + ' ثبت شد.' : 'ثبت زمان‌بندی ناموفق بود.', data.success ? 'done' : 'error'));
            });

            function watchProgress(url) {
                const es = new EventSource(url);
                es.addEventListener('progress', function (event) {
                    const p = JSON.parse(event.data);
                    counter.textContent = 'ارسال شده: ' + p.done + ' از ' + p.total;
                });
                es.addEventListener('log', function (event) {
                    const item = JSON.parse(event.data);
                    appendLog(item.chat_id + ' | ' + item.message, item.status);
                });
                es.addEventListener('done', function () {
                    appendLog('پایان ارسال.', 'done');
                    es.close();
                    stopButton.disabled = true;
                    setTimeout(function () { window.location.reload(); }, 800);
                });
                es.onerror = function () {
                    es.close();
                    appendLog('اتصال گزارش قطع شد؛ صفحه را رفرش کنید تا وضعیت بازیابی شود.', 'error');
                    sendBtn.disabled = false;
                    sendBtn.textContent = 'شروع ارسال';
                };
            }

            @if (($progress['status'] ?? '') === 'RUNNING' && ! empty($progressUrl))
                logCard.style.display = 'block';
                sendBtn.disabled = true;
                sendBtn.textContent = 'ارسال در حال اجراست';
                stopButton.disabled = false;
                counter.textContent = 'ارسال شده: ' + @json($progress['current'] ?? 0) + ' از ' + @json($progress['total'] ?? 0);
                watchProgress(@json($progressUrl));
            @endif

            form.addEventListener('submit', function (evt) {
                evt.preventDefault();

                sendBtn.disabled = true;
                sendBtn.textContent = 'در حال شروع...';

                const fd = new FormData(form);
                const isTest = document.getElementById('broadcast-test').checked;
                fd.set('test', isTest ? '1' : '0');

                fetch(form.action, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        logCard.style.display = 'block';

                        // A test goes straight to the administrator's own chat,
                        // so the answer is the result - no progress stream.
                        if (isTest) {
                            appendLog(data.description || data.message, data.success ? 'success' : 'error');
                            sendBtn.disabled = false;
                            sendBtn.textContent = 'شروع ارسال';
                            return;
                        }

                        if (! data.ok) { appendLog('خطا در شروع ارسال', 'error'); sendBtn.disabled = false; sendBtn.textContent = 'شروع ارسال'; return; }
                        stopButton.disabled = false;
                        watchProgress(data.progress_url);
                    })
                    .catch(function () {
                        appendLog('خطا در شروع ارسال.', 'error');
                        sendBtn.disabled = false;
                        sendBtn.textContent = 'شروع ارسال';
                    });
            });

            function appendLog(text, status) {
                const el = document.createElement('div');
                el.style.padding = '2px 0';
                el.style.color = status === 'success' || status === 'done' ? '#146b38' : (status === 'error' ? '#9c2b25' : '#333');
                el.textContent = (status === 'success' ? '✓ ' : status === 'error' ? '✗ ' : '') + text;
                log.appendChild(el);
                log.scrollTop = log.scrollHeight;
            }
        })();
    </script>
@endsection
