# admins-clean-v6 → Laravel 13 Port Checklist

**مرجع:** آرشیو همکار با نام `admins-clean-v6.zip`، نسخه `v98`، فایل تغییرات `AIROXNET_CHANGES.md` و کد اجرایی همان آرشیو در مسیر موقت `.audit/admins-clean-v6/`.

**مقصد:** شاخه `laravel-rewrite` از Connectix-Bot.

**قاعده پذیرش:** هیچ موردی صرفاً با وجود Controller، View یا Service تکمیل‌شده محسوب نمی‌شود. هر قابلیت باید از مسیر واقعی کاربر/ادمین تا ذخیره‌سازی، مجوزها، خطاها و تست‌های رگرسیون بررسی شود. رفتارهای مالی و امنیتی آرشیو PHP مرجع رفتار کسب‌وکارند، نه الگوی امنیتی؛ پیاده‌سازی باید با معماری Laravel و کنترل‌های امن‌تر بازنویسی شود.

**وضعیت شروع:** HEAD در `6b52c37e8e64222bbb913c89df30ea8dcbaa7f76` و هم‌تراز با `origin/laravel-rewrite` است. در شروع اجرای فعلی، تغییرات محلی Phase 1 از قبل در Working Tree وجود داشتند و حفظ شدند. چک‌لیست قدیمی `feature-port-checklist.md` مربوط به فورک Airoxnet قبلی است و حفظ می‌شود؛ این فایل، ممیزی و پورت اختصاصی `admins-clean-v6` را دنبال می‌کند.

## راهنمای وضعیت

- `[x]` تکمیل و با تست مرتبط تأیید شده است.
- `[~]` معادل اولیه در Laravel وجود دارد، اما بخشی از رفتار v98 هنوز غایب یا اثبات‌نشده است.
- `[ ]` نیازمند پیاده‌سازی یا بررسی است.
- `[!]` مورد امنیتی/مالی؛ تا رفع و تست منفی، قابلیت قابل انتشار نیست.

## Phase 0 — تثبیت مرجع و نقشه تطبیق

- [~] **P0.1** سورس استخراج‌شده‌ی read-only در `.audit/admins-clean-v6/` موجود است؛ ZIP اصلی با نام v6 در مسیر آپلود فعلی پیدا نشد. آرشیو موجود فعلی نام `admins-clean-v8-final (1).zip` دارد و به‌عنوان منبع v6 استفاده نشد. SHA-256 ثبت‌شده در بررسی قبلی نیازمند تطبیق مجدد با ZIP اصلی است.
- [x] **P0.2** خواندن README، DEPLOY، `AIROXNET_CHANGES.md` تا v98، فهرست فایل‌ها و چک‌لیست‌های Laravel.
- [x] **P0.3** تطبیق قابلیت‌های موجود Laravel با نمونه؛ گزارش حوزه‌ای ادمین و پرداخت/ربات دریافت و با کد تطبیق داده شد.
- [ ] **P0.4** ثبت تفاوت‌های عمدی Legacy/Laravel و تصمیم‌های محصولی (از جمله واحد پول، مالکیت سرویس، سیاست تمدید و حدود مصرف).

## Phase 1 — سلامت مالی و امنیتی (مانع انتشار)

- [~] **P1.1** Claim اتمیک و یکتای واریز SMS؛ `claimAndLink()` با transaction، `lockForUpdate` و update شرطی پیاده‌سازی شد. ثبت webhook نیز اکنون از جدول `sms_payment_dedupes` با fingerprint یکتا و TTL پنج‌دقیقه‌ای در transaction استفاده می‌کند تا دو worker نتوانند یک SMS را هم‌زمان ثبت کنند. تست MySQL concurrency هنوز لازم است.
- [!] **P1.2** هنوز مانع انتشار است: رزرو SMS در تراکنش DB انجام می‌شود و Wallet credit با lock/ledger اتمیک است، اما Provision در Connectix یک درخواست خارجی جداگانه است. `ClientProvisioner` پیش از `markPaid()` عملیات create/add-plan را اجرا می‌کند و API فعلی Connectix قرارداد idempotency key یا lookup قطعی برای نتیجه مبهم ندارد؛ در crash/timeout پس از موفقیت سمت پنل، retry خودکار می‌تواند اکانت/پلن تکراری بسازد. قبل از تکمیل باید saga/outbox و مسیر manual-review برای نتیجه مبهم طراحی شود؛ صرفاً طولانی‌کردن تراکنش SQL راه‌حل امنی نیست.
- [x] **P1.3** مسیر واقعی درگاه اکنون قبل از فراخوانی Provider، Payment یا WalletTransaction در وضعیت Pending می‌سازد و شناسه آن را به GatewayOrder متصل می‌کند.
- [~] **P1.4** Callback با انتقال اتمیک WAITING/PENDING → PROCESSING و کنترل وضعیت Ledger idempotent شده؛ تست Callback تکراری سبز است. تست هم‌زمانی روی MySQL هنوز لازم است.
- [x] **P1.5** سفارش درگاه فقط بعد از Credit موفق کیف پول یا Provision موفق خرید Completed می‌شود؛ نبود Wallet دیگر تراکنش Success نمی‌سازد.
- [x] **P1.6** شناسه واقعی پلن، مشتری، مبلغ، روش Gateway و ارتباط Payment↔GatewayOrder ذخیره می‌شود؛ تست خرید کامل تا Provision سبز است.
- [x] **P1.7** `BANK_SMS_SECRET` در همه محیط‌ها اجباری و fail-closed؛ `hash_equals`، throttle موجود Route، Deduplication پیامک و محدودیت ۶۴KB/۲۰۰۰ کاراکتر با تست.
- [x] **P1.8** جداسازی Telegram User ID از Chat ID؛ `TelegramUpdate` فرستنده را جداگانه می‌خواند و Webhook پیش از اجرای Handler پیام‌های گروهی/غیرخصوصی را رد می‌کند. تست عدم ساخت کاربر و عدم اجرای Handler برای گروه سبز است.
- [x] **P1.9** چرخه Update با وضعیت‌های Processing/Processed/Failed و Retry/Replay پیاده‌سازی شد؛ خطاها پیش از ذخیره در دیتابیس و لاگ با `LogRedaction` پاک‌سازی می‌شوند. تست retry، deduplication و بازیابی PROCESSING قدیمی پس از crash سبز است.
- [~] **P1.10** تست نبود Wallet، رزرو SMS، SMS تکراری و انقضای fingerprint، برداشت ناموفق بدون ledger، رسید قبل/بعد پیامک، ابهام چند سفارش، خرید درگاه تا Provision، Callback تکراری، خطای ایجاد درگاه، NOWPayments mismatch/partial payment و بازیابی PROCESSING قدیمی در Gateway و Telegram اضافه شد؛ PROCESSING تازه reclaim نمی‌شود. تست هم‌زمانی واقعی MySQL همچنان باقی است.
- [~] **P1.11** نگاشت مجوز هر Route و تست مجوز اختصاصی ادمین برقرار است؛ پس از Login عادی، 2FA و remembered-token، Session regenerate می‌شود. `composer audit --locked` هشت advisory در پنج package گزارش می‌کند. `composer update --dry-run` مسیر ارتقا به Laravel 13.43.0 و Symfony 8.1.11 را با 48 update و یک install نشان داد، اما Packagist timeout داد؛ هیچ dependency یا lockfile به‌روزرسانی نشد. npm audit و بررسی کامل authorization باقی است.
- [x] **P1.12** تطبیق SMS با سفارش کارت‌به‌کارت یا شارژ کیف پولی که در ۱۵ دقیقه قبل رسیدش ثبت شده؛ انتخاب فقط در صورت وجود دقیقاً یک نامزد و رزرو اتمیک انجام می‌شود.
- [x] **P1.13** NOWPayments IPN دیگر به body اعتماد نمی‌کند؛ `payment_id` از API خوانده و `order_id`، currency، amount و partial/late payment بررسی می‌شوند. پرداخت ناقص/مغایر به REVIEW می‌رود.
- [x] **P1.14** کف موجودی Wallet اکنون داخل `WalletService::adjust()` و زیر همان `lockForUpdate` enforce می‌شود؛ برداشت دستی ادمین دیگر با commit و refund جبرانی انجام نمی‌شود. تست service و route عدم overdraft و عدم ثبت ledger ناموفق سبز است.

## Phase 2 — پنل‌ها و سرویس‌های چندپنلی

- [~] **P2.1** Laravel فقط CRUD تنظیمات پنل، رمزنگاری Secret، تست اتصال و فهرست inbound را دارد؛ قرارداد Driver به `testConnection/listInbounds` محدود است و create/get/renew/delete/enable/reset/limit/revoke واقعی هنوز port نشده. guard حذف پنل اکنون علاوه بر `local_plans`، مشتریان `P{panel}_...` را نیز حفظ می‌کند (AdminPanelNodesTest: 11 passed)؛ حفاظت `plan_panels/bundle_members` تا زمان انتقال Bundle باقی است.
- [~] **P2.2** Driver پایه PasarGuard به `PanelNodeService::TYPES` و factory افزوده شد؛ احراز هویت admin/password و API-key، بررسی اتصال و کشف گروه‌ها با HTTP fake تست شده‌اند. تنظیم `group_ids` نیز قابل ذخیره است. هنوز lifecycle کامل remote (create/get/renew/delete/enable/reset/limit/revoke) به قرارداد Driver و provisioning وصل نشده؛ HWID/device-limit پشتیبانی‌نشده باید صریح بماند.
- [ ] **P2.3** مدل چندپنلی Plan: Legacy `plan_panels` و ترتیب/برچسب پنل‌های عضو؛ Laravel فقط `local_plans.panel_id` تک‌پنلی دارد و `plan_panels` وجود ندارد.
- [ ] **P2.4** ایجاد Bundle: Legacy `BundleService`، جدول‌های `bundles/bundle_members` و شناسه `BN{id}`؛ مدل/جدول/Service/route/handler لاراول غایب است.
- [ ] **P2.5** ساخت/تمدید/فعال‌سازی/غیرفعال‌سازی/حذف/ریست همه اعضای Bundle با جبران خطا و Retry؛ هیچ orchestration متناظری در Laravel وجود ندارد.
- [ ] **P2.6** لینک اشتراک تجمیعی با Token تصادفی و قابل چرخش؛ ساخت/resolve/rotation و endpoint امن Legacy در Laravel وجود ندارد.
- [ ] **P2.7** تجمیع مصرف ترافیک و سقف مشترک؛ Legacy `BundleService` مصرف/remaining همه اعضا و sync/retry پنل Down را مدیریت می‌کند؛ در Laravel غایب است.
- [ ] **P2.8** افزودن/حذف پنل از سرویس موجود و چرخش Subscription URL؛ عملیات چندعضوی و remote lifecycle غایب است.
- [ ] **P2.9** تست‌های Feature/Integration با Driverهای Fake برای خرید، تمدید، قطعی یک پنل، بازیابی، سقف تجمیعی و مالکیت.

## Phase 3 — قابلیت‌های Wallet و چرخه عمر سرویس

- [ ] **P3.1** تمدید خودکار: Legacy `AutoRenewService` وضعیت opt-in، آخرین پلن، زمان‌بندی، lock، برداشت Wallet و تمدید را مدیریت می‌کند؛ Laravel Service/setting/handler/cron متناظر ندارد.
- [ ] **P3.2** تمدید خودکار هنگام نزدیک‌شدن انقضا یا اتمام حجم؛ عدم تمدید حسابی که چند روز منقضی است و جلوگیری از چرخه برداشت مکرر.
- [ ] **P3.3** بسته‌های ترافیک اضافه: Legacy `ExtraTrafficService` و `extras/index.php` تنظیم `xtra_on/xtra_packs`، حداکثر ۸ بسته، Wallet debit و ledger را دارد؛ Laravel صفحه/تنظیم/سفارش/handler متناظر ندارد.
- [ ] **P3.4** پشتیبانی خرید ترافیک اضافه برای سرویس تک‌پنلی و Bundle با محاسبه صحیح سقف/مصرف.
- [ ] **P3.5** گیفت‌کارت سرویس: Legacy `GiftService` خرید از Wallet، کد امن، Deep Link، پیام شخصی و انقضا دارد؛ مدل/جدول/Service/route Laravel وجود ندارد. `WelcomeGiftService` فقط اعتبار شروع است و معادل Gift Card نیست.
- [ ] **P3.6** Redeem هدیه: مصرف یک‌باره اتمیک، کنترل مالکیت/محدودیت، ساخت اکانت، آزادسازی کد در شکست Provision و Rate Limit کد اشتباه؛ کل جریان غایب است.
- [ ] **P3.7** لغو کد استفاده‌نشده و Refund دقیقاً یک‌بار؛ Legacy منطق cancel/refund دارد، Laravel ندارد.
- [ ] **P3.8** پنل مدیریت هدایا: صدور رایگان کمپینی، لیست/فیلتر/لغو، متن‌ها، تنظیمات و Permission مستقل؛ UI `gifts/index.php` به Laravel منتقل نشده.
- [ ] **P3.9** تست‌های هم‌زمانی خرید/مصرف/لغو هدیه، تمدید خودکار، برداشت Wallet و سفارش ترافیک.

## Phase 4 — درگاه‌ها و گزارش مالی

- [~] **P4.1** هر پنج Provider زرین‌پال، نکست‌پی، NOWPayments، TetraMinator و TetraPay در Laravel پیاده شده‌اند؛ قرارداد live، timeout/retry و callback دیرهنگام هنوز فقط با Fake/SQLite اثبات شده‌اند.
- [ ] **P4.2** Tetraminator با Create/Verify/Callback و پیکربندی/نمایش در پنل.
- [ ] **P4.3** TetraPay با Verify سمت سرور، تطبیق token/order/amount، امضای webhook و رد پرداخت جزئی.
- [ ] **P4.4** یکسان‌سازی درگاه‌ها برای خرید، تمدید، Wallet، Custom Plan، تخفیف و گزارش.
- [ ] **P4.5** سفارش‌های درگاه: فیلتر، جستجو، صفحه‌بندی، آمار موفقیت و گزارش سفارش‌های موفق.
- [ ] **P4.6** انقضای خودکار سفارش و پیام کاربر؛ استعلام از Provider پیش از بستن سفارش.
- [ ] **P4.7** پرداخت دیرهنگام: صف بررسی ادمین، تأیید/صرف‌نظر یک‌بارمصرف و شارژ خودکار اختیاری با سقف مبلغ.
- [ ] **P4.8** محدودیت تعداد فاکتور باز، فاصله ایجاد سفارش و مسیر لغو/بازگشت.
- [ ] **P4.9** گزارش روزانه فروش: Legacy `GatewayReportService` آمار Provider/Wallet، ارسال دستی و اجرای زمان‌بندی‌شده دارد؛ Laravel aggregate report/service/settings/scheduler/test متناظر ندارد.
- [ ] **P4.10** تست Contract هر Provider با HTTP fake، امضای نامعتبر، مبلغ نادرست، Callback تکراری و پرداخت پس از انقضا.

## Phase 5 — تجربه خرید و قابلیت‌های ربات

- [~] **P5.1** پلن سفارشی؛ صفحه و جریان اولیه موجود است، اما انتخاب ویژه/اقتصادی، قیمت مستقل، سیاست Provision دستی/خودکار برای هر پنل و سقف اضافه‌تحویلی باید تطبیق داده شود.
- [ ] **P5.2** `ConnectixPlanBuilder` در Legacy پلن فروشنده را بر اساس period/traffic می‌سازد یا reuse می‌کند و پلن‌های خودساخته را از کاتالوگ عمومی پنهان می‌کند؛ Laravel فقط CustomPlan config و کاتالوگ خواندنی دارد و builder خودکار غایب است.
- [ ] **P5.3** ارسال دستی امن اطلاعات اکانت با escape صحیح و تأیید اتمیک؛ fallback کنترل‌شده در شکست Provision خودکار.
- [ ] **P5.4** QR کانفیگ/اشتراک برای اکانت و نمایش آن در حساب کاربر؛ Legacy `QrCodeService` و `sendSubscriptionQr/sendClientQr` دارد؛ Laravel service/handler/route/test متناظر ندارد.
- [ ] **P5.5** PostConfig: Legacy `PostConfigService` متن/دکمه بعد از ارسال کانفیگ را پیکربندی می‌کند؛ Laravel settings/renderer متناظر ندارد.
- [ ] **P5.6** مخفی‌کردن پلن از فهرست خرید بدون مختل‌کردن تمدید همان پلن برای مالک فعلی.
- [~] **P5.7** آموزش و FAQ؛ قابلیت فایل/لینک موجود است، اما آیتم‌های پویا، FAQ و دانلود خودکار باید تطبیق شود؛ Legacy `GlassButtons` editor/renderer دارد که در Laravel غایب است.
- [ ] **P5.8** دکمه تیکت زیر پیام خصوصی و پیام‌های Broadcast/Winback.
- [~] **P5.9** چرخه متن تیکت موجود است؛ Legacy `TicketService` و `tickets/attachment.php` پیوست و stream امن دارند، اما Laravel فقط رشته attachment را ذخیره می‌کند و route/controller دانلود/stream ندارد.
- [~] **P5.10** Emoji Premium و دکمه‌های پویا؛ CRUD/ورود دستی موجود است، اما Legacy `EmojiAssignService` و `EmojiPackImportService` جریان Telegram assignment/import و APIهای begin/poll/preview/clear/pack_send دارند که در Laravel غایب‌اند.
- [ ] **P5.11** دکمه‌های شیشه‌ای رنگی و کنترل رفتار موبایل/دسکتاپ.
- [ ] **P5.12** تنظیم متن‌های کامل از طریق Telegram برای پیام‌های پشتیبانی‌شده، با اعتبارسنجی Entity/HTML و مجوز ادمین.
- [ ] **P5.13** تخفیف نماینده: حالت کلی و تنظیم مستقل هر نماینده؛ عدم نمایش/پذیرش کد در حالت خاموش.
- [ ] **P5.14** تست‌های ربات برای callback قدیمی، state چندمرحله‌ای، مالکیت، ورودی نامعتبر و ارسال ناموفق Telegram.
- [~] **P5.15** Local Services: CRUD و پنل محلی موجود است؛ Provision/Sync واقعی و parity با صفحه Legacy باید تکمیل شود.
- [~] **P5.16** Features: مدیریت و نمایش پایه وجود دارد؛ رفتارهای متصل به پنل/کاربر و همه گزینه‌های v98 باید تطبیق داده شوند.
- [~] **P5.17** Loyalty: امتیاز پایه خرید وجود دارد؛ پاداش خرید اول/تمدید، انواع Reward، FIFO expiry و Daily Check-in نمونه کامل نیست.

## Phase 6 — ابزارهای ادمین، انتشار و پایش

- [ ] **P6.1** پست به کانال: Legacy `ChannelPostService` و `channelpost/index.php` متن/رسانه، دکمه، pin/silent/preview را دارد؛ Laravel service/controller/view/route/test متناظر ندارد.
- [ ] **P6.2** Cron Monitor: Legacy `CronMonitor` و `cronstatus/index.php` begin/note/fail/ok/heartbeat/status و صفحه آخرین اجرا دارد؛ Laravel monitor/dashboard/heartbeat ندارد. Scheduler فعلی فقط notifications/winback/db-backup را زمان‌بندی می‌کند و broadcast/crypto/bundles cron غایب‌اند.
- [ ] **P6.3** Health Monitor: Legacy `HealthMonitorService` وضعیت وابستگی‌ها و پنل‌ها را پایش می‌کند؛ endpoint health لاراول صرفاً liveness است و monitor/cache/test متناظر ندارد.
- [ ] **P6.4** Public Sales Channel: Legacy `PublicSalesChannelService` و صفحه مدیریت کانال عمومی دارد؛ Laravel service/controller/view/route/test متناظر ندارد.
- [~] **P6.5** Backup دیتابیس و زمان‌بندی موجود است؛ تولید فعلی جدول را یک‌جا در حافظه می‌خواند، شکست ارسال می‌تواند dump تکراری بسازد و Retention/Restore round-trip کامل نیست.
- [ ] **P6.6** Backup فایل‌ها: Legacy `FilesBackupService` فایل‌ها/config/assets را با allowlist بسته‌بندی می‌کند؛ Laravel معادل ندارد.
- [ ] **P6.7** Restore دیتابیس/فایل‌ها: Legacy `DbRestoreService` تحلیل SQL، snapshot قبل از restore و rollback امن دارد؛ Laravel restore/preview/rollback/route/test ندارد.
- [ ] **P6.8** FloodGuard: Legacy `FloodGuard` rate/flood control ورودی و عملیات را پیاده می‌کند؛ middleware/service متناظر در Laravel پیدا نشد؛ rate limit فعلی Login/Webhook جایگزین کامل نیست.
- [ ] **P6.9** WebApp Auth: Legacy `WebAppAuth` HMAC Telegram `initData`، انقضا، same-origin، admin permission و مالکیت Client را بررسی می‌کند؛ Laravel فقط URL/theme WebApp را می‌سازد و auth endpoint/validator ندارد.
- [ ] **P6.10** مدیریت کانفیگ پس از ارسال (PostConfig) و ذخیره متن/دکمه‌ها؛ Legacy service دارد و Laravel غایب است.
- [ ] **P6.11** بررسی Setup/Upgrade: Backup قبل از تغییر، حفظ مقدارهای خالی، Migration idempotent و قفل نصب.
- [ ] **P6.12** تست مجوزها، SSRF/Path Traversal, CSRF, XSS, IDOR, archive traversal, restore failure و rate limits.
- [ ] **P6.13** AutoTick: Legacy `AutoTick` کارهای due را در مسیرهای bot/panel اجرا می‌کند؛ Laravel معادل trigger/worker ندارد.

## Phase 7 — برابری رفتاری، مستندات و انتشار

- [ ] **P7.1** ماتریس نهایی تمام صفحات و مسیرهای ZIP در برابر Laravel؛ هیچ قابلیت بدون تصمیم (ported/deferred/not-applicable) باقی نماند.
- [ ] **P7.2** تست Feature برای تمام قابلیت‌های افزوده و تست Integration با Provider/Panel fake.
- [ ] **P7.3** اجرای کامل `composer test`، Pint، Composer Validate/Audit و npm audit.
- [ ] **P7.4** نصب وابستگی‌های فرانت‌اند از lockfile و تأیید `npm run build` در محیط مجاز.
- [ ] **P7.5** تکمیل `docs/feature-port.md` و راهنمای استقرار/تنظیم Cron/Backup/Restore.
- [ ] **P7.6** بازبینی نهایی Git، diff، مجوز فایل‌ها، عدم ورود ZIP مرجع/Secret/فایل‌های محیطی به Commit.
- [ ] **P7.7** تست Smoke روی محیط staging و تأیید دستی مسیرهای حساس قبل از Production.

## قواعد اجرای موج‌ها

1. ابتدا وضعیت واقعی کد و تست‌ها را بخوان؛ تیک‌های چک‌لیست قدیمی را به‌عنوان مدرک اجرای قابلیت‌های این ZIP فرض نکن.
2. هر قابلیت را با Controller/Route، Service، Model/Migration، View/Keyboard، Permission و تست کامل کن.
3. در قابلیت مالی، ابتدا invariantها و idempotency را تثبیت کن؛ هیچ سفارش Completed بدون اثبات پرداخت و Provision/Wallet موفق ثبت نشود.
4. برای عملیات خارجی از Interface و Fake تست‌پذیر استفاده کن؛ تست‌ها نباید به تلگرام، درگاه یا پنل واقعی وابسته باشند.
5. Migrationها additive، قابل rollback تا حد امکان و سازگار با MySQL و SQLite تستی باشند.
6. فایل‌های Legacy داخل `.audit/admins-clean-v6/` فقط مرجع خواندن‌اند؛ مستقیم در Runtime لاراول include نشوند.
7. پس از هر موج: تست هدفمند، تست رگرسیون مرتبط، Pint، `git diff --check` و بازبینی `git status`.
8. تا زمانی که تست هر ردیف سبز نشده، آن را `[x]` نکن.

## وضعیت جاری

**Current Phase:** `Phase 1 — سلامت مالی و امنیتی`

**Status:** `IN PROGRESS`

**Checklist:** Phase 0: `2/4` کامل و `1` مورد نیازمند ZIP اصلی؛ Phase 1: `P1.3`, `P1.5`–`P1.9`, `P1.12`, `P1.13` تأییدشده؛ `P1.1`, `P1.4`, `P1.10`, `P1.11` ناقص/نیازمند اثبات بیشتر و `P1.2` مانع باز است. آخرین اجرای کامل: `849 passed` و `3614 assertions`؛ Pint و `git diff --check` سبز. اجرای تست‌ها با SQLite حافظه‌ای بوده است.

**Verification (2026-11-22):** `composer test` → `852 passed (3627 assertions, 194.50s)`؛ تست‌های هدفمند پرداخت/Wallet/Gateway/Telegram/Bank SMS → `98 passed`؛ `AdminAuthTest` → `18 passed`؛ `AdminPanelNodesTest` → `11 passed`؛ `FeatureSchemaTest` → `15 passed (93 assertions)`؛ `vendor/bin/pint --test` passed؛ `git diff --check` passed؛ `composer validate --no-check-publish` valid؛ `composer audit --locked` reports 8 advisories. `composer update --dry-run` resolved Laravel 13.43.0/Symfony 8.1.11 but Packagist timed out, so no dependency update was applied. `phpunit.xml` explicitly uses in-memory SQLite; real MySQL concurrency and live Provider/Panel tests were not run.

**Next Step:** حل P1.2 با saga/outbox و تصمیم روشن برای timeout مبهم در API Connectix؛ سپس تست هم‌زمانی MySQL و تکمیل dependency/authorization audit. تا بسته‌شدن مانع مالی P1.2، Phase 1 باز می‌ماند.
