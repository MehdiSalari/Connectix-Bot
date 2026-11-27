@extends('layouts.admin', ['title' => 'تراکنش‌های کیف پول', 'active' => 'wallet'])

@section('content')
    <div class="card">
        <form method="get" action="{{ route('admin.wallet-transactions.index') }}" class="row">
            <div>
                <label>جستجو بر اساس شناسه گفتگو</label>
                <input type="text" name="search" value="{{ $search }}" placeholder="مثال: 123456789">
            </div>
            <button type="submit">جستجو</button>
        </form>
    </div>

    <div class="card">
        <table>
            <thead>
                <tr>
                    <th>کاربر</th>
                    <th>مبلغ</th>
                    <th>عملیات</th>
                    <th>نوع</th>
                    <th>وضعیت</th>
                    <th>تاریخ</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($transactions as $tx)
                    <tr>
                        <td>
                            <strong>{{ $tx->user?->name ?: 'کاربر نامشخص' }}</strong>
                            <div class="muted ltr">{{ $tx->chat_id }}</div>
                        </td>
                        <td>
                            {{-- جهت پول با رنگ و فلش گفته می‌شود، نه فقط با کلمه‌ی
                                 «افزایش»/«کاهش». --}}
                            <span class="{{ $tx->operation === \App\Enums\WalletOperation::Increase ? 'money-up' : 'money-down' }}">
                                {{ number_format((int) $tx->amount) }}
                            </span>
                            <span class="muted">تومان</span>
                        </td>
                        <td><span class="{{ $tx->operation === \App\Enums\WalletOperation::Increase ? 'money-up' : 'money-down' }}">{{ $tx->operation->label() }}</span></td>
                        <td>{{ $tx->type->label() }}</td>
                        <td><span class="badge {{ $tx->status->isPending() ? 'wait' : ($tx->status->value === 'SUCCESS' ? 'ok' : 'no') }}">{{ $tx->status->labelForAdmin() }}</span></td>
                        <td>{{ \App\Support\JalaliDate::formatDateTime($tx->created_at) ?? '—' }}</td>
                        <td><button type="button" class="btn ghost" data-wallet-transaction-details="{{ $tx->id }}">جزئیات</button></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="muted">تراکنشی یافت نشد.</td></tr>
                @endforelse
            </tbody>
        </table>

        @if ($transactions->hasPages())
            <div class="pager">
                {{ $transactions->links() }}
            </div>
        @endif
    </div>
@endsection
