@extends('layouts.admin')

@section('content')
<div class="admin-page">
    <div class="page-header">
        <h1>{{ $title }}</h1>
        <p class="page-desc">وضعیت Bundleها و اعضای هر پنل. همگام‌سازی دستی فقط برای وضعیت‌های قابل پردازش است؛ سرویس‌های manual_review تا بررسی انسانی قفل هستند.</p>
    </div>

    @if (session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if (session('warning'))
        <div class="alert alert-warning">{{ session('warning') }}</div>
    @endif
    @if ($errors->has('bundle'))
        <div class="alert alert-danger">{{ $errors->first('bundle') }}</div>
    @endif

    <div class="card">
        <div class="card-body">
            <form method="GET" action="{{ route('admin.bundles.index') }}" class="form-inline">
                <div class="form-group">
                    <label>جستجو (شناسه Bundle، پرداخت، کاربر یا Chat ID)</label>
                    <input type="text" name="q" class="form-input" value="{{ $queryText }}" placeholder="BN12 / 123 / username / chat id" style="width:320px">
                </div>
                <button type="submit" class="btn btn-primary">جستجو</button>
                <a href="{{ route('admin.bundles.index') }}" class="btn btn-secondary">پاک کردن</a>
            </form>
        </div>
    </div>

    <div class="card mt-4">
        <div class="card-header">
            <h3>Bundleها ({{ $bundles->total() }} مورد)</h3>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>شناسه</th>
                            <th>کاربر</th>
                            <th>پرداخت</th>
                            <th>پلن</th>
                            <th>وضعیت</th>
                            <th>مصرف / سقف</th>
                            <th>انقضا</th>
                            <th>اعضای پنل</th>
                            <th>خطای آخر</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($bundles as $bundle)
                            <tr>
                                <td><code>BN{{ $bundle->id }}</code></td>
                                <td>{{ $bundle->username }}<br><small>{{ $bundle->chat_id }}</small></td>
                                <td>{{ $bundle->payment_id ?? '—' }}</td>
                                <td>{{ $bundle->plan_title }}</td>
                                <td><span class="status-badge {{ $bundle->status === 'manual_review' ? 'off' : 'on' }}">{{ $bundle->status }}</span></td>
                                <td>{{ number_format($bundle->used_bytes / 1073741824, 2) }} / {{ $bundle->total_bytes > 0 ? number_format($bundle->total_bytes / 1073741824, 2).' GB' : 'نامحدود' }}</td>
                                <td>{{ $bundle->expire_ts > 0 ? date('Y-m-d H:i', $bundle->expire_ts) : 'نامحدود' }}</td>
                                <td>
                                    @foreach ($bundle->members as $member)
                                        <div>{{ $panelNames[$member->panel_id] ?? ('#'.$member->panel_id) }}: {{ $member->state }} ({{ $member->remote_key ?: 'بدون شناسه' }})</div>
                                        @if ($member->last_error)
                                            <small>{{ $member->last_error }}</small>
                                        @endif
                                    @endforeach
                                </td>
                                <td>{{ $bundle->members->firstWhere('state', 'manual_review')?->operation_error ?? '—' }}</td>
                            </tr>
                            <tr>
                                <td colspan="9">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($bundle->status !== 'manual_review')
                                            <form method="POST" action="{{ route('admin.bundles.sync', $bundle->id) }}">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-secondary">همگام‌سازی اکنون</button>
                                            </form>
                                            @if ($bundle->members->count() > 1)
                                                @foreach ($bundle->members as $member)
                                                    <form method="POST" action="{{ route('admin.bundles.members.remove', $bundle->id) }}" onsubmit="return confirm('ابتدا اکانت این پنل حذف و سپس عضو از Bundle خارج شود؟');">
                                                        @csrf
                                                        @method('DELETE')
                                                        <input type="hidden" name="panel_id" value="{{ $member->panel_id }}">
                                                        <button type="submit" class="btn btn-sm btn-danger">حذف {{ $panelNames[$member->panel_id] ?? ('#'.$member->panel_id) }}</button>
                                                    </form>
                                                @endforeach
                                            @endif
                                            @php($memberPanelIds = $bundle->members->pluck('panel_id')->map(fn ($id) => (int) $id)->all())
                                            @php($freePanels = $availablePanels->reject(fn ($panel) => in_array((int) $panel->id, $memberPanelIds, true)))
                                            @if ($freePanels->isNotEmpty())
                                                <form method="POST" action="{{ route('admin.bundles.members.add', $bundle->id) }}" class="form-inline">
                                                    @csrf
                                                    <select name="panel_id" class="form-select" required>
                                                        @foreach ($freePanels as $panel)
                                                            <option value="{{ $panel->id }}">{{ $panel->name }}</option>
                                                        @endforeach
                                                    </select>
                                                    <button type="submit" class="btn btn-sm btn-primary">افزودن پنل</button>
                                                </form>
                                            @endif
                                        @else
                                            <span class="text-danger">عملیات خودکار قفل است؛ ابتدا وضعیت remote و عملیات نامشخص را دستی reconcile کنید.</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="text-center">سرویسی ثبت نشده است.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if ($bundles->hasPages())
            <div class="card-body">{{ $bundles->links() }}</div>
        @endif
    </div>
</div>
@endsection
