<div class="modal" id="wallet-transaction-details-modal" hidden role="dialog" aria-modal="true" aria-labelledby="wallet-transaction-details-title">
    <div class="modal-layer" data-wallet-transaction-close></div>
    <div class="modal-card">
        <header class="modal-head">
            <div class="identity">
                <span class="avatar" aria-hidden="true">₮</span>
                <div>
                    <h3 id="wallet-transaction-details-title">جزئیات تراکنش کیف پول</h3>
                    <p class="sub" id="wallet-transaction-details-sub">در حال دریافت اطلاعات…</p>
                </div>
            </div>
            <button type="button" class="icon-btn" data-wallet-transaction-close aria-label="بستن">✕</button>
        </header>
        <div class="modal-body" id="wallet-transaction-details-body"></div>
        <footer class="modal-foot">
            <button type="button" class="btn ghost grow" id="wallet-transaction-user" hidden>مشاهده کاربر</button>
            <button type="button" class="btn ghost" data-wallet-transaction-close>بستن</button>
        </footer>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('wallet-transaction-details-modal');
    if (!modal) return;
    var endpoint = @json(route('admin.wallet-transactions.details', ':id'));
    var body = document.getElementById('wallet-transaction-details-body');
    var title = document.getElementById('wallet-transaction-details-title');
    var sub = document.getElementById('wallet-transaction-details-sub');
    var userLink = document.getElementById('wallet-transaction-user');
    var token = 0;
    var lastFocus = null;

    function el(tag, className, value) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (value !== undefined && value !== null) node.textContent = String(value);
        return node;
    }

    function section(heading, fields) {
        var node = el('section', 'modal-section');
        node.appendChild(el('h4', null, heading));
        var grid = el('div', 'kv');
        Object.keys(fields).forEach(function (key) {
            if (fields[key] === null || fields[key] === undefined || fields[key] === '') return;
            var cell = el('div', 'cell');
            cell.appendChild(el('div', 'k', key));
            cell.appendChild(el('div', 'v', fields[key]));
            grid.appendChild(cell);
        });
        node.appendChild(grid);
        return node;
    }

    function render(data) {
        body.replaceChildren();
        var tx = data.transaction || {};
        var source = data.source || {};
        title.textContent = source.title || 'جزئیات تراکنش کیف پول';
        sub.textContent = data.user && data.user.name ? data.user.name : 'کاربر نامشخص';
        body.appendChild(section('تراکنش کیف پول', {
            'مبلغ': tx.amount ? tx.amount + ' تومان' : null,
            'عملیات': tx.operation,
            'نوع': tx.type,
            'وضعیت': tx.status,
            'تاریخ': tx.date
        }));
        var details = {
            'شرح': source.description,
            'مبلغ مرتبط': source.amount,
            'بانک': source.bank,
            'شناسه پیگیری': source.reference,
            'وضعیت سفارش': source.payment_status,
            'وضعیت عملیات': source.status,
            'کد تخفیف': source.coupon,
            'تاریخ': source.date
        };
        body.appendChild(section(source.kind === 'admin' ? 'ثبت توسط ادمین' : 'منبع تراکنش', details));
        userLink.hidden = !(data.user && data.user.chat_id);
        if (!userLink.hidden) userLink.dataset.userDetails = data.user.chat_id;
    }

    function open(id, trigger) {
        var mine = ++token;
        lastFocus = trigger;
        modal.hidden = false;
        window.cxLayerOpen(modal);
        body.replaceChildren(el('div', 'skeleton', 'در حال دریافت اطلاعات…'));
        title.textContent = 'جزئیات تراکنش کیف پول';
        sub.textContent = 'در حال دریافت اطلاعات…';
        userLink.hidden = true;
        fetch(endpoint.replace(':id', encodeURIComponent(id)), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok || data.error) throw new Error(data.error || 'دریافت اطلاعات ممکن نشد.');
                return data;
            });
        }).then(function (data) {
            if (mine === token) render(data);
        }).catch(function (error) {
            if (mine !== token) return;
            body.replaceChildren(el('div', 'state bad', error.message || 'ارتباط با سرور برقرار نشد.'));
        });
    }

    function close() {
        token++;
        modal.hidden = true;
        window.cxLayerClose(modal);
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }

    document.addEventListener('click', function (event) {
        var trigger = event.target.closest('[data-wallet-transaction-details]');
        if (trigger) {
            event.preventDefault();
            open(trigger.dataset.walletTransactionDetails, trigger);
        } else if (event.target.closest('[data-wallet-transaction-close]')) {
            close();
        }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !modal.hidden && window.cxIsTopLayer(modal)) close();
    });
})();
</script>
