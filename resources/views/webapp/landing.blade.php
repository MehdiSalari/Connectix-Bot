<!doctype html>
<html lang="fa" dir="rtl" data-theme="light" data-mode="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $appName }} | WebApp</title>
    <link rel="stylesheet" href="{{ asset('css/connectix.css') }}">
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <style>
        body{margin:0;min-height:100vh;background:var(--pl-bg);color:var(--pl-text);font-family:Tahoma,sans-serif}.wrap{max-width:650px;margin:auto;padding:28px 16px}.card{background:var(--pl-card);border:1px solid var(--pl-line);border-radius:20px;padding:26px;box-shadow:var(--pl-shadow)}
        .btn{display:block;width:100%;border:0;border-radius:13px;padding:16px;margin-top:14px;background:linear-gradient(135deg,var(--pl-primary),var(--pl-primary2));color:white;font-weight:800;font-size:16px;cursor:pointer}.muted{color:var(--pl-muted)}
    </style>
    <script>
        (function(){var dark=window.Telegram&&Telegram.WebApp&&Telegram.WebApp.colorScheme==='dark';document.documentElement.dataset.theme=dark?'dark':'light';document.documentElement.dataset.mode=dark?'dark':'light';})();
    </script>
</head>
<body>
<main class="wrap" id="appRoot" style="display:none">
    <section class="card">
        <h1 style="font-size:25px;font-weight:900;margin:0 0 8px">{{ $appName }}</h1>
        <p class="muted" style="margin:0 0 20px">خوش آمدید، <strong id="adminName"></strong></p>
        <button class="btn" id="profileBtn">👤 پروفایل من</button>
        <button class="btn" id="adminBtn" style="display:none;background:var(--pl-hover);color:var(--pl-text)">⚙️ مدیریت پنل</button>
    </section>
</main>
<script>
(function(){
    if(!window.Telegram||!Telegram.WebApp){document.body.innerHTML='<div style="padding:50px;text-align:center">لطفاً این صفحه را از داخل ربات تلگرام باز کنید.</div>';return;}
    Telegram.WebApp.ready();Telegram.WebApp.expand();
    var user=Telegram.WebApp.initDataUnsafe&&Telegram.WebApp.initDataUnsafe.user;
    if(!user){document.body.innerHTML='<div style="padding:50px;text-align:center">دسترسی مستقیم مجاز نیست. لطفاً از طریق ربات تلگرام باز کنید.</div>';return;}
    document.getElementById('appRoot').style.display='block';
    document.getElementById('adminName').textContent=[user.first_name||'',user.last_name||''].join(' ').trim();
    var primaryAdminId=@json((string)$primaryAdminId);
    var isPrimaryAdmin=primaryAdminId!==''&&String(user.id)===String(primaryAdminId);
    document.getElementById('adminBtn').style.display=isPrimaryAdmin?'block':'none';
    document.getElementById('profileBtn').addEventListener('click',function(){window.location.href='{{ route('webapp.profile') }}';});
    document.getElementById('adminBtn').addEventListener('click',function(){window.location.href='{{ route('admin.dashboard') }}';});
    if(!isPrimaryAdmin){window.location.replace('{{ route('webapp.profile') }}');}
    if(Telegram.WebApp.BackButton){Telegram.WebApp.BackButton.onClick(function(){Telegram.WebApp.close();});}
})();
</script>
</body>
</html>
