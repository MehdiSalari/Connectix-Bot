<!doctype html>
@php $webappGlass = (app(\App\Services\Panel\PanelSettingsService::class)->freshOverrides()['glass_ui'] ?? '1') === '1'; @endphp
<html lang="fa" dir="rtl" data-theme="light" data-mode="light" data-glass="{{ $webappGlass ? 'on' : 'off' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="light dark">
    <title>پروفایل کاربری</title>
    <link rel="stylesheet" href="{{ asset('css/connectix.css') }}">
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <style>
        :root{font-family:Tahoma,"Vazirmatn",sans-serif}body{margin:0;background:var(--pl-bg);color:var(--pl-text);min-height:100vh}
        .wrap{max-width:1100px;margin:auto;padding:22px 14px 50px}.card{background:var(--pl-card);border:1px solid var(--pl-line);border-radius:18px;padding:20px;margin-bottom:16px;box-shadow:var(--pl-shadow)}
        .muted{color:var(--pl-muted)}.row{display:flex;align-items:center;gap:14px;flex-wrap:wrap}.grow{flex:1}.avatar{width:82px;height:82px;border-radius:50%;object-fit:cover;background:var(--pl-hover)}
        .btn{border:0;border-radius:11px;padding:10px 15px;background:linear-gradient(135deg,var(--pl-primary),var(--pl-primary2));color:white;font-weight:700;cursor:pointer}.btn:disabled{opacity:.55;cursor:wait}.btn.ghost{background:var(--pl-hover);color:var(--pl-text)}.btn.danger{background:#dc2626}
        .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:14px}.client{border:1px solid var(--pl-line);border-radius:15px;overflow:hidden;background:var(--pl-hover)}
        .client-body{padding:17px}.line{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:9px 0;border-top:1px solid var(--pl-line);font-size:13px}.line code{direction:ltr;overflow-wrap:anywhere;text-align:left}
        .modal{position:fixed;inset:0;background:#0009;z-index:1000;display:none;align-items:center;justify-content:center;padding:14px}.modal.open{display:flex}.modal-panel{background:var(--pl-card);color:var(--pl-text);border:1px solid var(--pl-line);border-radius:18px;padding:20px;width:min(680px,100%);max-height:88vh;overflow:auto}
        .tx{display:flex;justify-content:space-between;gap:12px;padding:12px 0;border-bottom:1px solid var(--pl-line)}.positive{color:#16a34a}.negative{color:#dc2626}.hidden{display:none!important}
        .theme-select{background:var(--pl-hover);color:var(--pl-text);border:1px solid var(--pl-line);border-radius:10px;padding:8px}
        .toast{position:fixed;bottom:22px;left:50%;transform:translateX(-50%);background:#111827;color:#fff;padding:10px 16px;border-radius:12px;z-index:1200;display:none;max-width:90vw}
        .loading{opacity:.55}.code{font-family:ui-monospace,monospace;direction:ltr;overflow-wrap:anywhere}
        @if($webappGlass)
            .card,.client,.modal-panel{background:color-mix(in srgb,var(--pl-card) 82%,transparent);backdrop-filter:blur(14px) saturate(140%);-webkit-backdrop-filter:blur(14px) saturate(140%)}
        @endif
    </style>
    <script>
        (function(){
            var allowed=['dark','light','ocean','forest','sunset','rose','midnight','graphite'];
            var selected='{{ in_array($theme ?? 'auto', ['dark','light','ocean','forest','sunset','rose','midnight','graphite'], true) ? $theme : 'auto' }}';
            var canSwitch={{ ($themeSwitch ?? true) ? 'true' : 'false' }};
            try{var saved=localStorage.getItem('wa-theme');if(canSwitch&&allowed.includes(saved))selected=saved;}catch(e){}
            if(selected==='auto'){var dark=window.Telegram&&Telegram.WebApp&&Telegram.WebApp.colorScheme==='dark';selected=dark?'dark':'light';}
            if(!allowed.includes(selected))selected='light';
            var darkMode=['dark','midnight','graphite'].includes(selected);
            document.documentElement.dataset.theme=selected;document.documentElement.dataset.mode=darkMode?'dark':'light';
        })();
    </script>
</head>
<body>
<main class="wrap">
    <header class="card row">
        <div class="grow"><h1 style="font-size:24px;font-weight:900;margin:0 0 6px">پروفایل من</h1><p class="muted" id="profileSubtitle" style="margin:0">در حال دریافت اطلاعات حساب…</p></div>
        @if(($themeSwitch ?? true))
            <label class="muted" style="font-size:12px">تم <select class="theme-select" id="themePicker" aria-label="انتخاب تم">
                @foreach(['dark'=>'تیره بنفش','light'=>'روشن بنفش','ocean'=>'اقیانوس','forest'=>'جنگل','sunset'=>'غروب','rose'=>'رز','midnight'=>'نیمه‌شب','graphite'=>'گرافیت'] as $id=>$label)
                    <option value="{{ $id }}">{{ $label }}</option>
                @endforeach
            </select></label>
        @endif
    </header>

    <section class="card row" id="profileHeader">
        <div class="avatar loading"></div><div class="grow"><strong>در حال بارگذاری پروفایل…</strong></div>
    </section>

    <section class="card row" id="walletSummary">
        <div class="grow"><div class="muted">موجودی کیف پول</div><div style="font-size:30px;font-weight:900" id="walletBalance">—</div><small class="muted">تومان</small></div>
        <div id="walletActions"><span class="muted">در حال بارگذاری…</span></div>
    </section>

    <section class="card hidden" id="loyaltySection">
        <div class="row" style="justify-content:space-between"><div><div class="muted">⭐ امتیازهای من</div><div id="lyBalance" style="font-size:36px;font-weight:900">0</div></div><div id="lyDaily"></div></div>
        <div id="lyGoal" class="hidden" style="margin:12px 0"><div class="row" style="justify-content:space-between;font-size:12px"><span id="lyGoalText"></span><span id="lyGoalPct"></span></div><div style="height:9px;background:var(--pl-hover);border-radius:20px;overflow:hidden"><div id="lyGoalBar" style="height:100%;width:0;background:var(--pl-primary);transition:width .4s"></div></div></div>
        <div class="muted" id="lyExpiry" style="font-size:12px;margin:8px 0"></div>
        <h2 style="font-size:18px;font-weight:900;margin:20px 0 10px">🎁 جایزه‌ها</h2><div id="lyRewards" class="grid"></div>
        <div id="lyCodesBox" class="hidden"><h2 style="font-size:18px;font-weight:900;margin:20px 0 10px">🎟 کدهای من</h2><div id="lyCodes"></div></div>
        <h2 style="font-size:18px;font-weight:900;margin:20px 0 10px">🧾 تاریخچه امتیاز</h2><div id="lyHistory"></div>
        <details style="margin-top:18px"><summary style="cursor:pointer;font-weight:800">❓ امتیاز چطور کار می‌کند؟</summary><ul id="lyRules" class="muted" style="line-height:2"></ul></details>
    </section>

    <section class="card"><div class="row" style="justify-content:space-between"><h2 style="font-size:19px;font-weight:900;margin:0">اکانت‌های متصل</h2><span id="clientCount" class="muted">—</span></div><div id="clients" class="grid" style="margin-top:14px"><p class="muted">در حال بارگذاری…</p></div></section>
</main>

<div class="modal" id="walletModal"><div class="modal-panel"><div class="row" style="justify-content:space-between"><h2 style="font-size:20px;font-weight:900">تاریخچه کیف پول</h2><button class="btn ghost" data-close="walletModal">بستن</button></div><div id="walletTransactions"></div><div class="row" style="justify-content:space-between;margin-top:12px"><button class="btn ghost" id="walletPrev">قبلی</button><span id="walletPage" class="muted"></span><button class="btn ghost" id="walletNext">بعدی</button></div></div></div>
<div class="modal" id="profileLightbox"><div class="modal-panel" style="width:auto;padding:8px"><img id="lightboxImage" alt="تصویر پروفایل" style="max-width:85vw;max-height:80vh;object-fit:contain"></div></div>
<div class="modal" id="lyModal"><div class="modal-panel" style="width:min(420px,100%);text-align:center"><div id="lyModalBody"></div></div></div>
<div class="toast" id="toast"></div>

<script>
(function(){
    'use strict';
    if(window.Telegram&&Telegram.WebApp){Telegram.WebApp.ready();Telegram.WebApp.expand();}
    const $=id=>document.getElementById(id);
    const initData=()=>{try{return window.Telegram&&Telegram.WebApp?Telegram.WebApp.initData:'';}catch(e){return '';}};
    const esc=value=>String(value==null?'':value).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const num=value=>Number(value||0).toLocaleString('fa-IR');
    let walletPage=1,walletPages=1,profile=null;
    function toast(message){$('toast').textContent=message;$('toast').style.display='block';clearTimeout(toast.timer);toast.timer=setTimeout(()=>$('toast').style.display='none',2600);}
    function modal(id,open=true){$(id).classList.toggle('open',open);}
    async function post(url,body={}){const response=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify({...body,initData:initData()})});let data={};try{data=await response.json();}catch(e){}if(!response.ok&&!data.error)data.error='خطا در دریافت اطلاعات (HTTP '+response.status+')';return data;}
    function applyTheme(theme){const dark=['dark','midnight','graphite'].includes(theme);document.documentElement.dataset.theme=theme;document.documentElement.dataset.mode=dark?'dark':'light';try{localStorage.setItem('wa-theme',theme);}catch(e){}}
    const themePicker=$('themePicker');if(themePicker){themePicker.value=document.documentElement.dataset.theme;themePicker.addEventListener('change',()=>applyTheme(themePicker.value));}

    async function loadProfile(){
        const data=await post('/api/profile.php');
        if(!data.ok){$('profileSubtitle').textContent=data.error||'برای مشاهده پروفایل، وب‌اپ را از داخل ربات تلگرام باز کنید.';$('profileHeader').innerHTML='<p class="muted">'+esc(data.error||'نشست معتبر نیست؛ وب‌اپ را دوباره از ربات باز کنید.')+'</p>';$('clients').innerHTML='';$('walletActions').textContent='';return;}
        profile=data;const u=data.user;
        $('profileSubtitle').textContent=data.app_name+' · حساب کاربری';
        $('profileHeader').innerHTML='<img class="avatar" id="profileAvatar" src="'+esc(u.avatar)+'" alt="" onerror="this.style.display=\'none\'"><div class="grow"><h2 style="font-size:22px;font-weight:900;margin:0 0 7px">'+esc(u.name||'کاربر')+'</h2><div class="muted" style="font-size:13px">شناسه تلگرام: <code>'+esc(u.chat_id)+'</code></div>'+(u.telegram_id?'<div style="margin-top:5px"><a class="muted" href="https://t.me/'+encodeURIComponent(u.telegram_id.replace(/^@/,''))+'" target="_blank" rel="noopener">@'+esc(u.telegram_id.replace(/^@/,''))+'</a></div>':'')+'<div class="muted" style="font-size:12px;margin-top:5px">عضویت: '+esc(u.created_at||'—')+'</div></div>';
        if(u.avatar){$('profileAvatar').addEventListener('click',()=>{$('lightboxImage').src=u.avatar;modal('profileLightbox');});}
        $('walletBalance').textContent=num(data.wallet.balance);
        $('walletActions').innerHTML=data.wallet.exists?'<button class="btn" id="openWallet">مشاهده تراکنش‌ها</button>':'<button class="btn" id="createWallet">ایجاد کیف پول</button>';
        if($('openWallet'))$('openWallet').onclick=()=>{modal('walletModal');loadWalletHistory(1);};
        if($('createWallet'))$('createWallet').onclick=createWallet;
        renderClients(data.clients||[]);
        if(data.loyalty_enabled){$('loyaltySection').classList.remove('hidden');loadLoyalty();}
    }
    async function createWallet(){const button=$('createWallet');if(button)button.disabled=true;const result=await post('/api/profile_wallet.php');if(!result.ok){toast(result.error||'ساخت کیف پول انجام نشد');if(button)button.disabled=false;return;}toast('کیف پول ایجاد شد');loadProfile();}
    async function loadWalletHistory(page){walletPage=page;const data=await post('/api/profile.php',{action:'wallet_history',page});if(!data.ok){$('walletTransactions').textContent=data.error||'تراکنشی وجود ندارد.';return;}walletPages=data.pages||1;$('walletPage').textContent='صفحه '+num(walletPage)+' از '+num(walletPages);$('walletPrev').disabled=walletPage<=1;$('walletNext').disabled=walletPage>=walletPages;$('walletTransactions').innerHTML=(data.transactions||[]).length?data.transactions.map(tx=>'<div class="tx"><div><strong class="'+(tx.operation==='INCREASE'?'positive':'negative')+'">'+(tx.operation==='INCREASE'?'+':'−')+num(tx.amount)+' تومان</strong><div class="muted" style="font-size:12px">'+esc(tx.created_at||'')+' · '+esc(tx.type)+'</div></div><div class="muted" style="font-size:12px">'+esc(tx.status)+'</div></div>').join(''):'<p class="muted">هیچ تراکنشی ثبت نشده است.</p>';}
    $('walletPrev').onclick=()=>loadWalletHistory(Math.max(1,walletPage-1));$('walletNext').onclick=()=>loadWalletHistory(Math.min(walletPages,walletPage+1));

    async function renderClients(clients){$('clientCount').textContent=num(clients.length)+' اکانت';if(!clients.length){$('clients').innerHTML='<p class="muted">هنوز هیچ اکانتی متصل نشده است.</p>';return;}$('clients').innerHTML=clients.map(c=>'<article class="client" id="client-'+esc(c.id)+'"><div class="client-body"><div class="muted">در حال دریافت اطلاعات پنل…</div><strong>'+esc(c.username||c.id)+'</strong><div class="muted code">'+esc(c.id)+'</div></div></article>').join('');clients.forEach(c=>loadClient(c));}
    async function loadClient(c){const element=$('client-'+c.id);if(!element)return;const data=await post('/api/client_details.php',{client_id:c.id});if(!data.client){element.innerHTML='<div class="client-body"><strong>'+esc(c.username||c.id)+'</strong><p class="muted">'+esc(data.error||'اطلاعات دریافت نشد')+'</p></div>';return;}const client=data.client,plans=Array.isArray(client.plans)?client.plans:[],active=plans.find(p=>p.is_active==1)||plans[0]||null,traffic=active&&active.total_used_traffic!=null?active.total_used_traffic:'—';element.innerHTML=(client.offline?'<div class="muted" style="padding:8px;background:var(--pl-hover);font-size:12px">اطلاعات لحظه‌ای پنل در دسترس نیست؛ مشخصات ذخیره‌شده نمایش داده می‌شود.</div>':'')+'<div class="client-body"><div class="row" style="justify-content:space-between"><strong>'+esc(client.name||client.username||'اکانت')+'</strong><span style="font-size:12px;color:'+(active&&active.is_active==1?'#16a34a':'#dc2626')+'">'+(active&&active.is_active==1?'فعال':'منقضی/نامشخص')+'</span></div><div class="muted code" style="font-size:11px;margin:5px 0 12px">'+esc(client.id)+'</div><div class="line"><span>پلن فعلی</span><strong>'+esc(active?active.name:'—')+'</strong></div><div class="line"><span>ترافیک مصرفی</span><strong>'+esc(traffic)+'</strong></div><div class="line"><span>انقضا</span><strong>'+esc(active?active.expire_date:(client.expire_date||'—'))+'</strong></div><div class="line"><span>دستگاه</span><strong>'+num(client.count_of_devices||1)+'</strong></div><div class="line"><span>تعداد پلن</span><strong>'+num(plans.length)+'</strong></div><div class="line"><span>نام کاربری</span><span><code>'+esc(client.username||'—')+'</code> '+(client.username?'<button class="btn ghost" data-copy="'+esc(client.username)+'">کپی</button>':'')+'</span></div><div class="line"><span>رمز عبور</span><span><code class="password">••••••</code> <button class="btn ghost" data-reveal="'+esc(client.password||'')+'">نمایش</button></span></div>'+(client.subscription_link?'<div class="line"><span>لینک اشتراک</span><span><code>'+esc(client.subscription_link)+'</code> <button class="btn ghost" data-copy="'+esc(client.subscription_link)+'">کپی</button></span></div>':'')+'<div style="text-align:left;margin-top:12px"><button class="btn danger" data-delete="'+esc(client.id)+'">حذف اکانت</button></div></div>';}
    document.addEventListener('click',async event=>{const copy=event.target.closest('[data-copy]');if(copy){const text=copy.dataset.copy;try{await navigator.clipboard.writeText(text);toast('کپی شد');}catch(e){toast(text);}return;}const reveal=event.target.closest('[data-reveal]');if(reveal){const field=reveal.parentElement.querySelector('.password');const visible=field.textContent!=='••••••';field.textContent=visible?'••••••':(reveal.dataset.reveal||'—');reveal.textContent=visible?'نمایش':'مخفی';return;}const del=event.target.closest('[data-delete]');if(del){if(!confirm('آیا از حذف این اکانت از پنل و فهرست خود اطمینان دارید؟'))return;del.disabled=true;const result=await post('/api/delete_plan.php',{client_id:del.dataset.delete});if(result.success){$('client-'+del.dataset.delete)?.remove();toast(result.message||'اکانت حذف شد');}else{toast(result.message||'حذف اکانت انجام نشد');del.disabled=false;}}});
    document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>modal(button.dataset.close,false)));document.querySelectorAll('.modal').forEach(el=>el.addEventListener('click',e=>{if(e.target===el)modal(el.id,false);}));document.addEventListener('keydown',e=>{if(e.key==='Escape')document.querySelectorAll('.modal.open').forEach(el=>modal(el.id,false));});

    async function loadLoyalty(){const d=await post('/api/loyalty.php',{action:'summary'});if(!d.ok){$('loyaltySection').classList.add('hidden');return;}$('lyBalance').textContent=num(d.balance);if(d.goal){$('lyGoal').classList.remove('hidden');$('lyGoalText').textContent=num(d.goal.missing)+' امتیاز تا '+d.goal.title;$('lyGoalPct').textContent=Math.min(100,Math.round(d.balance/d.goal.cost*100))+'٪';$('lyGoalBar').style.width=Math.min(100,d.balance/d.goal.cost*100)+'%';}if(d.next_expiry)$('lyExpiry').textContent='⏳ '+num(d.next_expiry.points)+' امتیاز تا '+d.next_expiry.date+' منقضی می‌شود';const daily=d.daily||{};$('lyDaily').innerHTML=daily.enabled?(daily.claimed?'<span class="muted">✅ امتیاز امروز گرفته شد</span>':daily.points>0?'<button class="btn" id="dailyClaim">🎯 دریافت '+num(daily.points)+' امتیاز امروز</button>':'<span class="muted">سقف این ماه پر شد</span>'):'';if($('dailyClaim'))$('dailyClaim').onclick=async()=>{const b=$('dailyClaim');b.disabled=true;const r=await post('/api/loyalty.php',{action:'daily'});toast(r.ok?'+'+num(r.points)+' امتیاز':(r.error||'انجام نشد'));loadLoyalty();};
        $('lyRewards').innerHTML=(d.rewards||[]).map(r=>'<article class="client client-body"><strong>'+esc(r.title)+'</strong><p class="muted" style="font-size:12px">'+esc(r.description||r.kind)+'</p><div class="row" style="justify-content:space-between"><b>⭐ '+num(r.cost)+'</b><small class="muted">'+(r.stock_left===null?'':num(r.stock_left)+' عدد مانده')+'</small></div>'+(r.available?'<button class="btn" data-redeem="'+r.id+'" style="width:100%;margin-top:12px">دریافت جایزه</button>':'<p class="muted" style="font-size:12px">'+esc(r.reason||'در دسترس نیست')+'</p>')+'</article>').join('')||'<p class="muted">فعلاً جایزه‌ای تعریف نشده است.</p>';
        $('lyCodes').innerHTML=(d.codes||[]).map(c=>'<div class="tx"><div><strong>'+esc(c.title)+'</strong><div class="muted" style="font-size:12px">'+esc(c.expires||'')+'</div></div><div><code>'+esc(c.code||'')+'</code> <small>'+esc(c.status)+'</small></div></div>').join('');$('lyCodesBox').classList.toggle('hidden',!(d.codes||[]).length);
        $('lyHistory').innerHTML=(d.history||[]).map(x=>'<div class="tx"><div><strong>'+esc(x.label)+'</strong><div class="muted" style="font-size:12px">'+esc(x.date)+' '+esc(x.note||'')+'</div></div><b class="'+(x.amount>=0?'positive':'negative')+'">'+(x.amount>=0?'+':'')+num(x.amount)+'</b></div>').join('')||'<p class="muted">هنوز امتیازی ثبت نشده است.</p>';
        const rules=d.rules||{};const items=['هر '+num(rules.rate)+' تومان خرید تأییدشده = ۱ امتیاز.'];if(rules.first_bonus>0)items.push('اولین خرید '+num(rules.first_bonus)+' امتیاز هدیه دارد.');if(rules.renew_bonus>0)items.push('هر تمدید '+num(rules.renew_bonus)+' امتیاز هدیه دارد.');if(daily.enabled)items.push('هر روز '+num(daily.points)+' امتیاز تا سقف ماهانه '+num(daily.month_cap)+'.');items.push('کدهای جایزه را هنگام خرید در مرحله کد تخفیف وارد کنید.');items.push(rules.expiry_months>0?'امتیازها '+num(rules.expiry_months)+' ماه اعتبار دارند و قدیمی‌ترین‌ها زودتر مصرف می‌شوند.':'امتیازها منقضی نمی‌شوند.');$('lyRules').innerHTML=items.map(x=>'<li>'+esc(x)+'</li>').join('');
    }
    document.addEventListener('click',async event=>{const button=event.target.closest('[data-redeem]');if(!button)return;if(!confirm('امتیاز جایزه از موجودی شما کم می‌شود. ادامه می‌دهید؟'))return;button.disabled=true;const r=await post('/api/loyalty.php',{action:'redeem',reward_id:Number(button.dataset.redeem)});if(!r.ok){toast(r.error||'دریافت جایزه انجام نشد');button.disabled=false;loadLoyalty();return;}if(r.code)toast('کد جایزه: '+r.code);else if(r.auto)toast('پلن برای شما ارسال شد');loadLoyalty();});
    loadProfile();
})();
</script>
</body>
</html>
