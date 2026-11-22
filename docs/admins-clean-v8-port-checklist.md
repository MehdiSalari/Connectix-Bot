# admins-clean-v8 → Laravel 13 Port Checklist

**مرجع قطعی:** فایل `admins-clean-v8-final (1).zip` و استخراج read-only آن در `.audit/admins-clean-v8-final/`. مقدار داخلی `version.txt` برابر `3.4.5` است؛ عنوان v8 شناسه بسته مرجع است، نه شماره نسخه داخلی. `AIROXNET_CHANGES.md` شامل تاریخچه‌های v98 تا v74 و نیز یادداشت‌های v8 تا v8.5 است؛ این برچسب‌های تاریخچه نباید با `version.txt` اشتباه شوند.

**مقصد:** شاخه `laravel-rewrite` از Connectix-Bot.

**قاعده پذیرش:** هیچ موردی صرفاً با وجود Controller، View یا Service تکمیل‌شده محسوب نمی‌شود. هر قابلیت باید از مسیر واقعی کاربر/ادمین تا ذخیره‌سازی، مجوزها، خطاها و تست‌های رگرسیون بررسی شود. رفتارهای مالی و امنیتی آرشیو PHP مرجع رفتار کسب‌وکارند، نه الگوی امنیتی؛ پیاده‌سازی باید با معماری Laravel و کنترل‌های امن‌تر بازنویسی شود.

**وضعیت شروع این بازبینی:** Commit پایه `d7f92c6` (`chore: checkpoint payment and admin hardening work`) روی شاخه `laravel-rewrite` ثبت شده و Working Tree پیش از ویرایش این اسناد پاک بود. چک‌لیست `feature-port-checklist.md` همچنان تاریخچه فورک Airoxnet را نگه می‌دارد؛ ممیزی مرجع v8 در این فایل و ماتریس همراه آن دنبال می‌شود.

## راهنمای وضعیت

- `[x]` تکمیل و با تست مرتبط تأیید شده است.
- `[~]` معادل اولیه در Laravel وجود دارد، اما بخشی از رفتار نسخه v8 هنوز غایب یا اثبات‌نشده است.
- `[ ]` نیازمند پیاده‌سازی یا بررسی است.
- `[!]` مورد امنیتی/مالی؛ تا رفع و تست منفی، قابلیت قابل انتشار نیست.

## Phase 0 — تثبیت مرجع v8 و نقشه تطبیق

- [x] **P0.1** ZIP و پوشه استخراج‌شده تطبیق byte-for-byte شدند: ۱۹۹ فایل و صفر اختلاف/فایل مفقود؛ SHA-256 آرشیو `8991a5c389a6f68fdbdcfca73bfae40fed1c6a9dc42b36104a9648696b70e8e0`.
- [x] **P0.2** موجودی کامل v8 ثبت شد: ۱۹۹ فایل شامل ۱۶۰ PHP، دو SQL، دو JS و ۳۵ فایل دیگر؛ ۶۳ فایل PHP در `services/`، شش cron script، سه API endpoint و دو صفحه `admins/` به‌علاوه صفحات حوزه‌ای پنل.
- [x] **P0.3** README، START_HERE، DEPLOY، `AIROXNET_CHANGES.md`، `database.sql`، `setup/migrations.php`، تمام مسیرها و سرویس‌های اصلی مرور شدند.
- [x] **P0.4** مقایسه SHA-256 با استخراج v6 انجام شد: v8 همه ۱۹۷ فایل v6 را حفظ کرده، دو فایل `services/ConnectixApi.php` و `services/LegacyKeyboardService.php` را اضافه می‌کند و ۱۷ فایل مشترک را تغییر داده است. فهرست دقیق در سربرگ `admins-clean-v8-feature-matrix.md` ثبت شده؛ تغییرات رفتاری مهم شامل Seller External API و account pool/failover/owner mapping، انتقال token قدیمی به جدول `panels`، حذف login ایمیل/رمز و remote bot-settings sync از installer، حذف import کیف‌پول قدیمی، تغییر endpoint/payloadهای provisioning و مهاجرت reply keyboard است.
- [~] **P0.5** نقشه تطبیق Laravel بر اساس کد و تست فعلی بازبینی شد؛ بررسی end-to-end هر ردیف و تصمیم‌های محصولی (واحد پول، مالکیت سرویس، سیاست تمدید، حدود مصرف و رفتار failover) همچنان در موج‌های مربوط لازم است.
- [ ] **P0.6** ثبت تفاوت‌های عمدی Legacy/Laravel و تصمیم‌های محصولی (از جمله واحد پول، مالکیت سرویس، سیاست تمدید و حدود مصرف).
- [!] **P0.7** مستندات بسته یکدست نیستند: `README.md` حداقل PHP 8.0 و `START_HERE.md` حداقل PHP 8.1+ را می‌گویند؛ کد installer در `setup/setup.php::checkRequirements()` فقط PHP 8.0 را enforce می‌کند. `DEPLOY.md` عنوان v87 دارد، درحالی‌که `AIROXNET_CHANGES.md` تا v98 و یادداشت‌های v8.5 پیش می‌رود. حداقل واقعی runtime و نسخهٔ راهنمای استقرار باید با محیط هدف/مالک محصول تعیین و مستندات بسته یکپارچه شوند؛ فعلاً ادعای PHP 8.1+ الزام کد نیست.
- [ ] **P0.8** تصمیم مهاجرت دادهٔ قدیمی Connectix: v8 installer دیگر Telegram wallet/transactionهای قدیمی را import نمی‌کند، چون Seller External API آن endpointها را ارائه نمی‌دهد. پیش از rollout باید مشخص شود داده‌های موجود از منبع مستقل export/import می‌شوند یا این قابلیت عمداً deprecated است؛ هیچ حذف/نادیده‌گرفتن خاموشی در مهاجرت Laravel مجاز نیست.

## Phase 1 — سلامت مالی و امنیتی (مانع انتشار)

- [~] **P1.1** Claim اتمیک و یکتای واریز SMS؛ `claimAndLink()` با transaction، `lockForUpdate` و update شرطی پیاده‌سازی شد. ثبت webhook نیز اکنون از جدول `sms_payment_dedupes` با fingerprint یکتا و TTL پنج‌دقیقه‌ای در transaction استفاده می‌کند تا دو worker نتوانند یک SMS را هم‌زمان ثبت کنند. تست MySQL concurrency هنوز لازم است.
- [x] **P1.2** نتیجه مبهم Provision دیگر retry خودکار نمی‌شود. `ClientProvisioner` برای timeout/transport و پاسخ‌های 5xx در `createClient/addPlanToClient` وضعیت `manual_review` پایدار می‌سازد؛ worker منقضی‌شده در stage مبهم نیز به همین وضعیت می‌رود و create/add-plan را دوباره اجرا نمی‌کند. پاسخ قطعی رد یا خطای preflight بدون ارسال درخواست، `retryable_failed` می‌ماند. Admin panel و Bot از `Payment::canBeDecided()/needsProvisioningReview()` استفاده می‌کنند؛ سفارش processing/review قابل رد یا تأیید مجدد نیست. اعلان مشتری و همه مدیران فقط در transition جدید ارسال می‌شود و خطای notification موفقیت Provision را rollback نمی‌کند. GatewayOrder برای نتیجه مبهم به `REVIEW` و برای عملیات درحال اجرا به `PENDING` می‌رود. تست 5xx در create/add-plan، عدم POST مجدد، worker منقضی‌شده، کلیک تکراری، عدم اعلان تکراری، رد سفارش review و Gateway regression اضافه شد. Commit: `4859407`. محدودیت: تست SQLite اثبات هم‌زمانی واقعی MySQL یا نتیجه پنل زنده نیست؛ قرارداد idempotency سمت Seller API همچنان وجود ندارد، بنابراین reconciliation دستی لازم است.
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

- [~] **P2.1** CRUD/رمزنگاری/تست اتصال/inbound حفظ شد؛ `PanelLifecycleDriverInterface` و lifecycleهای create/get/renew/delete/enable/reset/limit/revoke برای پنج driver (Marzban، XUI، Remnawave، Hiddify، PasarGuard) اضافه شد. `LocalPanelAccountService` پلن‌های فعال `L{id}` را به کاتالوگ Bot اضافه می‌کند و `P{panel}_{remote}` را در `ConnectixService` dispatch می‌کند. خرید و تمدید single-panel به `ClientProvisioner` و state machine پرداخت متصل شد؛ HTTP 408/5xx/transport ambiguity به `manual_review` می‌رود و retry نمی‌شود. تست `LocalPanelProvisioningTest` پنج سناریو از جمله خرید واقعی در سطح fake و عدم retry POST مبهم را پوشش می‌دهد. هنوز live API/vendor-version، MySQL concurrency، عملیات Admin `LocalUserService` و bundle/member lifecycle تأیید/متصل نیستند؛ guard حذف پنل مشتریان فروخته‌شده را حفظ می‌کند.
- [~] **P2.2** PasarGuard علاوه بر password/API-key، group discovery، lifecycle کامل Driver را پیاده کرده و در خرید/تمدید پلن محلی تک‌پنلی قابل استفاده است. HWID/device-limit پشتیبانی‌نشده باقی است. قرارداد API زنده و نسخه نصب‌شده هنوز بررسی نشده است.
- [~] **P2.10** چندحساب Seller پیاده‌سازی شد: `ConnectixAccountService` و `Panel` با توکن رمز‌شده و priority، جدول `connectix_owner`، import یک‌باره توکن legacy و مالکیت مشتریان قبلی، CRUD/test admin-only، جداسازی حساب Seller از پنل‌های VPN، owner pin برای عملیات client-scoped، ترجمه plan ID با عنوان دقیق، failover endpoint-specific و breaker پایدار ۲۰ثانیه‌ای با file lock برای یک half-open probe. pool خالی/غیرفعال به legacy token fallback نمی‌کند؛ fallback فقط هنگام غیرقابل‌خواندن بودن pool است. POST مبهم retry/failover نمی‌شود؛ فقط خطای اثبات‌شده قبل از ارسال یا پاسخ قطعی مجاز می‌تواند به حساب بعدی برود. برخورد شناسه یکسان بین دو seller در sync با 409 fail-closed می‌شود. تست‌های `ConnectixApiFailoverTest` (17)، `AdminConnectixAccountsTest` (13)، `ConnectixApiRetryTest`، `ConnectixApiV8ContractTest` و رگرسیون‌های Provisioning/Sync سبز هستند. باقی‌مانده: تست هم‌زمانی و قفل half-open روی MySQL ایزوله و بررسی قرارداد status/timeout روی Seller API واقعی؛ تا آن زمان status کامل نیست.
- [x] **P2.11** قرارداد پایه Seller External API نسخه ۸ به `ConnectixService` منتقل شد: مسیر `/externel/v1`، token validation با `seller/balance`، فهرست/جزئیات/ایجاد multipart/تمدید/ویرایش/حذف مشتری، plan catalogue/options، coupon normalizer و endpointهای price/store/delete پلن. Setup از email/password login خارج شد و token مستقیم/اختیاری می‌پذیرد؛ bot settings محلی شد و wallet import/sync زمان‌بندی‌شده حذف شد. `ConnectixApiV8ContractTest` و رگرسیون‌های مصرف‌کننده موفق‌اند. این مورد جایگزین P2.10 چندحسابی یا P1.2 idempotency/saga نیست.
- [x] **P2.3** migration `2026_11_22_000009_create_bundle_tables.php` جدول `plan_panels` را اضافه کرد؛ `PlanPanelService` ترتیب پنل اصلی/اضافی و label هر پنل را ذخیره و resolve می‌کند؛ UI مدیریت، اعتبارسنجی پنل فعال، جلوگیری از duplicate و guard حذف پنل پیاده و با `PlanPanelMappingTest`/`AdminPanelNodesTest` پوشش داده شد. Commit مستقل `ef9b757`.
- [~] **P2.4** مدل و جدول‌های `Bundle`/`BundleMember`، شناسه `BN{id}`، ساخت اکانت روی تمام پنل‌های mapشده، ذخیره remote ID و اتصال `payment_id` یکتا برای بازیابی سفارش پیاده شده‌اند. ایجاد تکراری برای یک پرداخت active همان BN را برمی‌گرداند و برای وضعیت `manual_review` هیچ POST مجددی انجام نمی‌دهد. Admin inventory، جستجو و نمایش خطای عملیات نیز اضافه شده‌اند. migration `000010` طول status را برای manual_review افزایش و `000011` لینک پرداخت را اضافه می‌کند.
- [~] **P2.5** تمدید، حذف، فعال/غیرفعال و reset ترافیک برای همه اعضا اضافه شد؛ وضعیت عملیات و خطا در member ذخیره می‌شود و شکست/نتیجه مبهم کل Bundle را برای بررسی دستی freeze می‌کند. تست‌های fake ساخت، retry idempotent، partial ambiguous create و guard بررسی دستی را پوشش می‌دهند؛ تست live API و تمام failure branchها باقی است.
- [~] **P2.6** لینک اشتراک با token تصادفی ۱۲۸بیتی، endpoint عمومی محدودشده با throttle، تجمیع خطوط معتبر، label هر پنل، allowlist میزبان پنل/ساب، cache آخرین پاسخ سالم و headerهای `subscription-userinfo`/`profile-title` پیاده شد. setter آدرس دلخواه و چرخش credential بالادستی در service موجود است؛ اتصال prompt/مالکیت به Bot هنوز باقی است.
- [~] **P2.7** خواندن و جمع‌زدن مصرف همه اعضا، محاسبه remaining، اعمال سقف مستقل هر پنل و خاموش/روشن‌کردن اعضا در sync پیاده شد. scheduler همگام‌سازی عمومی هر دقیقه و sync داغ سرویس‌های نزدیک سقف هر ۲۰ ثانیه را ثبت می‌کند؛ cadence واقعی به اجرای پیوسته `schedule:run` در طول دقیقه وابسته است. تأیید MySQL concurrency باقی است.
- [~] **P2.8** setter slug و چرخش credential اشتراک بالادستی در `BundleService::setSlug()` اضافه شد؛ route عمومی slug+secret suffix را resolve می‌کند. Admin اکنون می‌تواند عضو را اضافه/حذف کند و sync دستی را برای Bundle غیر `manual_review` اجرا کند. حذف عضو فقط پس از تأیید remote absence یا موفقیت DELETE مجاز است؛ گزینه force-remove نسخه v8 عمداً منتقل نشده، چون می‌تواند اکانت خارجی یتیم بسازد. اتصال prompt مالک در Bot هنوز باقی است.
- [~] **P2.9** `BundleLifecycleTest` ساخت چندپنلی، idempotency پرداخت، partial ambiguous create/delete, renewal، delete/enable/reset، تجمیع subscription، allowlist/عدم SSRF، pooled limit، hot-sync و manual_review را با driver/HTTP fake پوشش می‌دهد؛ `AdminBundlesTest` inventory/recovery و `CronWiringTest` هر دو cadence scheduler را می‌آزمایند. MySQL concurrency و live panel API باقی است.

## Phase 3 — قابلیت‌های Wallet و چرخه عمر سرویس

- [~] **P3.1** opt-in بر اساس مالکیت اکانت و آخرین پرداخت موفق، خاموش/روشن‌کردن از جزئیات اکانت، تنظیمات سراسری و lead time در Admin، جدول `auto_renew_rules` و scheduler ده‌دقیقه‌ای پیاده شد. Migration: `2026_11_23_000001_create_auto_renew_rules_table.php`.
- [~] **P3.2** شرط نزدیک‌شدن انقضا/وضعیت `limited|expired`، جلوگیری از تمدید اکانت با بیش از سه روز انقضا، cooldown شش‌ساعته، قیمت روز با کمترین تخفیف نماینده/حراج، برداشت اتمیک و استفاده از `ClientProvisioner` پیاده شد. شکست قطعی قبل از write یک‌بار refund می‌شود؛ write مبهم یا توقف وسط POST به manual_review می‌رود و بدون retry/refund می‌ماند. موجودی ناکافی هر سه ساعت بررسی و روزی یک‌بار اطلاع‌رسانی می‌شود. اثبات MySQL و قرارداد API واقعی پنل‌ها باقی است.
- [~] **P3.3** تنظیمات `xtra_on/xtra_packs` با حداکثر ۸ بسته، UI ادمین، سفارش مستقل، handler ربات و گزارش سفارش‌ها منتقل شد. Migration: `2026_11_22_000012_create_extra_traffic_orders_table.php`. قیمت فقط از تنظیمات سرور خوانده می‌شود؛ request key از شناسه یکتای update تلگرام ساخته می‌شود؛ debit کیف پول، ledger و سفارش در یک transaction ثبت می‌شوند. scheduler سفارش‌های processing رهاشده را پس از ۱۰ دقیقه به بررسی دستی می‌برد و هرگز mutation را تکرار نمی‌کند.
- [~] **P3.4** خرید حجم برای `P{panel}_{remote}` و `BN{id}` پیاده شد. پنل تکی فقط finite limit را می‌پذیرد؛ در حالت limited ابتدا سقف افزایش و سپس فعال‌سازی انجام می‌شود. اگر افزایش سقف موفق ولی فعال‌سازی رد شود، عملیات partial و `manual_review` است (بدون refund خودکار). Bundle ابتدا snapshot کامل GET می‌گیرد، سهمیه pool را افزایش می‌دهد و سقف همه اعضا را sync و verify می‌کند. شکست قطعی قبل از mutation بازپرداخت اتمیک/یک‌باره دارد؛ نتیجه مبهم یا partial به `manual_review` می‌رود و نه retry و نه refund خودکار دارد. اپراتور باید remote state را بررسی و سپس applied/refund را ثبت کند.
- [~] **P3.5** خرید Gift Card از Wallet با debit + code + ledger در یک transaction، انتخاب فقط از Seller catalog مطابق v8 (نه local-panel)، حذف پلن‌های Free/custom/manual و حفظ پلن مخفی برای صدور ادمین، قیمت سمت سرور با تخفیف نماینده/حراج، کد تصادفی `AIRO-XXXX-XXXX`، expiry، متن شخصی و لینک `start=gift-*` پیاده شد. Migration: `2026_11_23_000002_create_gift_codes_tables.php`.
- [~] **P3.6** claim یک‌باره با `lockForUpdate` و redeem token، مالکیت گیرنده، شش تلاش ناموفق در ساعت، ساخت اکانت و ثبت local client پیاده شد. شکست قطعی پیش از write کد را آزاد می‌کند؛ timeout/POST مبهم یا claim رهاشده به `manual_review` می‌رود و بدون retry می‌ماند؛ شکست GET/ذخیره local بعد از create به `manual_delivery` تبدیل می‌شود. مدیر پس از بررسی remote می‌تواند اکانت موجود را complete، کد بدون اکانت را release یا مبلغ را refund کند؛ همه resolutionها قفل‌دار و بدون POST provisioning هستند. MySQL concurrency و Seller API واقعی باقی است.
- [~] **P3.7** لغو کد active توسط خریدار/مدیر و refund اتمیک با `GiftRefund` و `refunded_at` پیاده شد؛ وضعیت کد و Wallet ledger در transaction و تنها یک بار تغییر می‌کنند. کد processing/manual_review/redeemed قابل لغو و refund نیست.
- [~] **P3.8** پنل `/admin/gifts` برای تنظیمات، حذف پلن از فروش عمومی، صدور ۱ تا ۱۰۰ کد کمپینی، جستجو/فیلتر، آمار، لغو/بازپرداخت و تعیین تکلیف `manual_review` (complete/release/refund) با permission مستقل `gifts` پیاده شد. هر تصمیم دستی نیازمند بررسی واقعی remote توسط اپراتور است.
- [~] **P3.9** تست‌های focused Gift شامل خرید تکراری، قیمت stale، موجودی ناکافی، catalog filtering، anti-IDOR، stale-processing recovery، definite failure، ambiguous no-retry، manual-review resolution و refund دقیقاً یک‌باره اضافه شدند. تست‌های مرتبط Gift/PostConfig و regression فعلی: 151 passed / 591 assertions (SQLite/HTTP fake). اثبات هم‌زمانی روی MySQL ایزوله و Seller API زنده باقی است؛ تست SQLite/HTTP fake جایگزین این شواهد نیست.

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

- [~] **P5.1** تنظیمات، Bot flow tier→GB→روز→خلاصه→روش پرداخت، ثبت metadata در سفارش‌های کارت/کیف پول/درگاه/کریپتو و اتصال `plan_id=custom` به `ClientProvisioner` پیاده شده‌اند. قیمت v8 دقیقاً `round((GB×price_per_GB + days×price_per_day)/1000)×1000` است. سفارش‌های فاقد مسیر خودکار به `manual_delivery` می‌روند؛ پنل محلی با ID مثبت تا زمان وجود driver واقعی عمداً دستی می‌ماند. تست‌های settlement/approval/reject برای همه providerها، callback دیرهنگام و MySQL concurrency هنوز لازم‌اند.
- [~] **P5.2** Laravel `ConnectixPlanBuilder` و registry یکتای durable دارد: کوتاه‌ترین period، max traffic، ceil حجم تا دو رقم اعشار، matching/reuse پلن Premium، seller pinning برای options/price/store/reconciliation، پنهان‌سازی created IDs از shop و reuse درخواست آماده. v8 پلن‌های ساخته‌شده را حذف نمی‌کند؛ آن‌ها را نگه می‌دارد و reuse می‌کند. POST مبهم به `manual_review` می‌رود و هیچ POST مجددی انجام نمی‌شود. تست‌های Fake برای create و ambiguous single-send سبز هستند؛ MySQL race/worker concurrency و Seller API زنده هنوز اثبات نشده‌اند.
- [~] **P5.3** manual delivery به state مستقل `manual_delivery`، اعلان مشتری/ادمین و callback اختصاصی ادمین برای تحویل اطلاعات متصل شد؛ فقط همین state اجازه تحویل می‌دهد. اگر نتیجه ارسال Telegram مبهم باشد، سفارش به `manual_review` منتقل می‌شود تا از ارسال تکراری جلوگیری شود. تست retry/ارسال ناموفق و مسیر reconciliation انسانی هنوز لازم است.
- [~] **P5.4** QR محلی v8 (byte mode، ECL-L، نسخه ۱ تا ۱۰ و سقف ۲۷۱ بایت) به `QrCodeService` منتقل شد؛ `SubscriptionQrDeliveryService` فایل PNG را multipart به Telegram می‌فرستد و در شکست به لینک خصوصی fallback می‌کند. callback `showqr_{clientId}` در صفحه حساب با کنترل مالکیت اضافه شد؛ QR پس از خرید اکانت جدید و ساخت تست رایگان نیز ارسال می‌شود. تست‌های `QrCodeServiceTest`، `SubscriptionQrDeliveryServiceTest` و `AccountMenuTest` سبز هستند؛ decoder round-trip مستقل برای نسخه‌های مختلف/UTF-8 هنوز لازم است.
- [~] **P5.5** `PostConfigService` و `GlassButtonsService` با Admin Features settings/sample، placeholderهای escaped `{name}/{username}`، contextهای buy/renew/test و ارسال پس از Gift provision اضافه شدند. URL allowlist اکنون URLهای malformed/دارای whitespace را رد می‌کند؛ رنگ/custom emoji و fallback فقط پس از rejection صریح Telegram پیاده شد و fallback خطای HTML دکمه‌های URL را نگه می‌دارد. خطای تنظیمات/آماده‌سازی/transport در پیام اختیاری هرگز provisioning موفق را خراب نمی‌کند و transport ambiguity retry نمی‌شود. v8 `LocalUserService::createService(notify=true)` تا تکمیل remote lifecycle سرویس محلی Laravel پوشش داده نشده؛ TicketButton integration نیز جداست.
- [ ] **P5.6** مخفی‌کردن پلن از فهرست خرید بدون مختل‌کردن تمدید همان پلن برای مالک فعلی.
- [~] **P5.7** آموزش/FAQ و دکمه‌های پویای راهنما همچنان نیازمند تطبیق‌اند. `GlassButtonsService` اکنون URL-rowهای امن، رنگ، custom emoji و fallback صریح Telegram را برای PostConfig render می‌کند؛ injection مشترک در Guide/ChannelPost/Broadcast و TicketButton باقی است.
- [ ] **P5.8** دکمه تیکت زیر پیام خصوصی و پیام‌های Broadcast/Winback.
- [~] **P5.9** چرخه متن تیکت موجود است؛ Legacy `TicketService` و `tickets/attachment.php` پیوست و stream امن دارند، اما Laravel فقط رشته attachment را ذخیره می‌کند و route/controller دانلود/stream ندارد.
- [~] **P5.10** Emoji Premium و دکمه‌های پویا؛ CRUD/ورود دستی موجود است، اما Legacy `EmojiAssignService` و `EmojiPackImportService` جریان Telegram assignment/import و APIهای begin/poll/preview/clear/pack_send دارند که در Laravel غایب‌اند.
- [ ] **P5.11** دکمه‌های شیشه‌ای رنگی و کنترل رفتار موبایل/دسکتاپ.
- [ ] **P5.12** تنظیم متن‌های کامل از طریق Telegram برای پیام‌های پشتیبانی‌شده، با اعتبارسنجی Entity/HTML و مجوز ادمین.
- [ ] **P5.13** تخفیف نماینده: حالت کلی و تنظیم مستقل هر نماینده؛ عدم نمایش/پذیرش کد در حالت خاموش.
- [ ] **P5.14** تست‌های ربات برای callback قدیمی، state چندمرحله‌ای، مالکیت، ورودی نامعتبر و ارسال ناموفق Telegram.
- [~] **P5.15** Local Services: CRUD و پنل محلی موجود است؛ Provision/Sync واقعی و parity با صفحه Legacy باید تکمیل شود.
- [~] **P5.16** Features: مدیریت و نمایش پایه وجود دارد؛ رفتارهای متصل به پنل/کاربر و همه گزینه‌های نسخه v8 باید تطبیق داده شوند.
- [~] **P5.17** Loyalty: تنظیمات، امتیاز خرید/اولین خرید/تمدید، ledger با انقضا و مصرف FIFO، Daily Check-in با سقف ماه شمسی، تمام انواع Reward (`percent`/`fixed`/`free_plan`/`auto_plan`/`code_list`/`manual`)، voucher مالک‌محور و محدودیت ماهانه/موجودی، تنظیم دستی ادمین با دلیل خصوصی/قابل‌نمایش و تحویل دستی منتقل و تست شده‌اند. API وب‌اپ در P6.14 ثبت است. قفل ردیف User برای serialize کردن عملیات همان کاربر اضافه شده؛ پذیرش واقعی MySQL چند worker هنوز لازم است.
- [ ] **P5.18** مهاجرت Reply Keyboard قدیمی: Legacy `LegacyKeyboardService` دکمهٔ persistent سبز «شروع مجدد»، تشخیص متن با emoji، ثبت یک‌باره در `reply_kb_state` و ارسال مجدد در ورودی ناشناخته را دارد؛ Laravel `KeyboardFactory` فعلی inline keyboard می‌سازد و مهاجرت reply keyboard/state را ندارد. تست یک‌بار نصب، retry ارسال ناموفق، تشخیص متن با emoji، force install و عدم spam لازم است.

## Phase 6 — ابزارهای ادمین، انتشار و پایش

- [ ] **P6.1** پست به کانال: Legacy `ChannelPostService` و `channelpost/index.php` متن/رسانه، دکمه، pin/silent/preview را دارد؛ Laravel service/controller/view/route/test متناظر ندارد.
- [ ] **P6.2** Cron Monitor: Legacy `CronMonitor` و `cronstatus/index.php` begin/note/fail/ok/heartbeat/status و صفحه آخرین اجرا دارد؛ Laravel monitor/dashboard/heartbeat ندارد. Scheduler فعلی فقط notifications/winback/db-backup را زمان‌بندی می‌کند و broadcast/crypto/bundles cron غایب‌اند.
- [ ] **P6.3** Health Monitor: Legacy `HealthMonitorService` وضعیت وابستگی‌ها و پنل‌ها را پایش می‌کند؛ endpoint health لاراول صرفاً liveness است و monitor/cache/test متناظر ندارد.
- [ ] **P6.4** Public Sales Channel: Legacy `PublicSalesChannelService` و صفحه مدیریت کانال عمومی دارد؛ Laravel service/controller/view/route/test متناظر ندارد.
- [~] **P6.5** Backup دیتابیس و زمان‌بندی موجود است؛ فرم و actionهای دستی اکنون علاوه بر `features` مجوز مستقل `db_backup` را بررسی می‌کنند و کنترل‌ها برای کاربر فاقد آن نمایش داده نمی‌شوند. تولید فعلی جدول را یک‌جا در حافظه می‌خواند، شکست ارسال می‌تواند dump تکراری بسازد و Retention/Restore round-trip کامل نیست.
- [ ] **P6.6** Backup فایل‌ها: Legacy `FilesBackupService` فایل‌ها/config/assets را با allowlist بسته‌بندی می‌کند؛ Laravel معادل ندارد.
- [ ] **P6.7** Restore دیتابیس/فایل‌ها: Legacy `DbRestoreService` تحلیل SQL، snapshot قبل از restore و rollback امن دارد؛ Laravel restore/preview/rollback/route/test ندارد.
- [ ] **P6.8** FloodGuard: Legacy `FloodGuard` rate/flood control ورودی و عملیات را پیاده می‌کند؛ middleware/service متناظر در Laravel پیدا نشد؛ rate limit فعلی Login/Webhook جایگزین کامل نیست.
- [~] **P6.9** `Telegram/WebAppAuthService` اعتبارسنجی HMAC `initData`، حداکثر عمر ۲۴ ساعت، رد تاریخ آینده، permission ادمین و same-origin را پیاده می‌کند؛ مالکیت Client هم از `chat_id` یا `users.chat_id` بررسی می‌شود. ورودی WebApp در `/app.php` و UI پروفایل در `/users/profile.php` منتقل شده‌اند؛ اطلاعات خصوصی فقط بعد از POST امضاشده به `/api/profile.php` تحویل می‌شود. نمایش جزئیات/حذف اکانت از endpointهای مالک‌محور، کیف پول/تاریخچه صفحه‌بندی‌شده و تم وب‌اپ متصل است. تست `WebAppAuthTest` و `WebAppProfileTest` سبز هستند؛ پذیرش Telegram واقعی باقی است.
- [~] **P6.10** PostConfig settings/renderer و callerهای خرید، تمدید، تست رایگان و Gift پیاده شد؛ تست‌های HTTP fake شامل context gating، placeholder، test/sample switches، button style fallback، HTML fallback همراه حفظ URL buttons و عدم retry در transport failure هستند. مسیر Admin local service هنوز remote lifecycle/notify ندارد؛ تست live Telegram نیز باقی است.
- [ ] **P6.11** بررسی Setup/Upgrade: Backup قبل از تغییر، حفظ مقدارهای خالی، Migration idempotent و قفل نصب.
- [ ] **P6.12** تست مجوزها، SSRF/Path Traversal, CSRF, XSS, IDOR, archive traversal, restore failure و rate limits.
- [ ] **P6.13** AutoTick: Legacy `AutoTick` کارهای due را در مسیرهای bot/panel اجرا می‌کند؛ Laravel معادل trigger/worker ندارد.
- [~] **P6.14** endpointهای سازگار `/api/client_details.php`، `/api/delete_plan.php` و `/api/loyalty.php` اضافه شدند. جزئیات زنده فقط پس از HMAC/ownership ارائه می‌شود و در خطای provider فقط snapshot محلی همان مالک برمی‌گردد؛ حذف ابتدا روی remote انجام می‌شود و در شکست، رکورد محلی حفظ می‌شود. Loyalty summary/redeem/daily، reward catalog/history/codes، code-list/manual/auto-plan و voucher/payment earn hooks متصل‌اند. عملیات روزانه و redeem با قفل ردیف User serialize می‌شوند تا سقف ماهانه و redemptionهای همان کاربر روی MySQL رعایت شوند؛ SQLite تستی اثبات MySQL نیست. دسترسی Admin فقط با permission `users` و same-origin مجاز است. UI کامل WebApp نیز به `/app.php` و `/users/profile.php` منتقل شده؛ تست‌های صفحه و API در `WebAppProfileTest` هستند.
- [ ] **P6.15** تخصیص/ورود ایموجی: `EmojiAssignService`، `EmojiPackImportService` و `emojis/api.php` علاوه بر CRUD، مسیر begin/poll/cancel/preview/apply/clear و دریافت پک از Telegram دارند؛ CRUD و import-pack لاراول معادل کامل این workflow نیست.
- [ ] **P6.16** پیوست تیکت: عکس/ویس/فایل از Bot و پنل، ذخیره امن و stream با احراز دسترسی از `tickets/attachment.php`؛ تست MIME، سقف حجم، ownership و عدم افشای Bot token لازم است.
- [~] **P6.17** PostConfig و GlassButtons برای پیام پس از provision پیاده شدند؛ TicketButtonService و تزریق دکمه به Ticket/ChannelPost/Guide/Broadcast و parity کامل GlassButtons هنوز ناقص است.
- [ ] **P6.18** گزارش مالی: `GatewayReportService` گزارش روزانه Provider و Wallet، ارسال دستی/زمان‌بندی‌شده و اعلان کانال خصوصی را دارد؛ صفحه سفارش درگاه به‌تنهایی معادل گزارش تجمیعی نیست.
- [ ] **P6.19** QR: `QrCodeService` برای تولید QR از subscription/client و ارسال در مسیرهای خرید/تمدید/حساب؛ تست decode round-trip، حد طول payload و شکست ارسال Telegram لازم است.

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
6. فایل‌های Legacy داخل `.audit/admins-clean-v8-final/` فقط مرجع خواندن‌اند؛ مستقیم در Runtime لاراول include نشوند.
7. پس از هر موج: تست هدفمند، تست رگرسیون مرتبط، Pint، `git diff --check` و بازبینی `git status`.
8. تا زمانی که تست هر ردیف سبز نشده، آن را `[x]` نکن.

## وضعیت جاری

**Current Phase:** `Phase 4/5 — WebApp/Loyalty و بستن gapهای v8`

**Status:** `IN PROGRESS`

**Checklist:** commitهای Safe Provisioning، Seller account pool، Custom Plan، Bundle/Panel، Extra Traffic و AutoRenew در Git تأیید شده‌اند. Gift Cards و PostConfig/GlassButtons اکنون از نظر پیاده‌سازی و تست‌های SQLite/HTTP fake تکمیل اولیه‌اند؛ هنوز MySQL concurrency، Seller API/Telegram زنده و پوشش همه callerهای Legacy باقی است. Gift plan filtering با رفتار v8 (عدم ارائه Free/custom/manual؛ حفظ hidden paid برای صدور ادمین) تطبیق داده شد.

**Verification (2026-11-22):** Full PHPUnit suite: `893 passed (3795 assertions)`؛ `vendor/bin/pint --test` و `git diff --check` موفق. رگرسیون‌های مستقل Seller API، Admin accounts، Sync، Setup، Provisioning، Payment، Gateway، FreeTest و UI نیز سبز هستند. اجرای موفق روی SQLite تستی است؛ اثبات هم‌زمانی MySQL/قفل half-open و سازگاری زنده Seller API هنوز انجام نشده و P2.10 به همین علت Partial می‌ماند. Commit Provisioning: `4859407`; branch پیش از ثبت P2.10 پنج commit جلوتر از remote بود. `composer audit --locked` قبلاً ۸ advisory در ۵ package گزارش کرده بود.

**Focused verification (2026-11-23):** Gift/PostConfig و regressionهای مرتبط: `151 passed (591 assertions)`؛ `vendor/bin/pint --test` و `git diff --check` موفق؛ routeهای `/admin/gifts` و schedulerهای `gift-redemption-reconcile`، `extra-traffic-reconcile` و `auto-renew-due` در خروجی Artisan دیده شدند. این اجرا روی SQLite و HTTP fake است، نه اثبات MySQL concurrency یا API زنده.

**Extra Traffic verification (2026-11-23):** `ExtraTrafficTest`: `12 passed (62 assertions)`؛ regression ترکیبی Extra Traffic/Bundle/Panel/Admin/Cron: `59 passed (368 assertions)`؛ Pint و diff-check موفق. مسیر partial mutation (موفقیت `setLimit` و rejection در `setEnabled`) به manual review می‌رود و بازپرداخت خودکار نمی‌شود.

**WebApp/Loyalty verification (2026-11-23):** regression ترکیبی WebApp/Loyalty/Purchase: `76 passed (307 assertions)`؛ Pint و diff-check موفق. Migration `2026_11_23_000003_add_loyalty_redemption_delivery_columns.php` برای `delivered_code` و `user_note` ساخته شد؛ روی دیتابیس واقعی اجرا نشده است. WebApp profile UI، MySQL concurrency و live Telegram/Seller API باقی است.

**Loyalty concurrency hardening (2026-11-23):** قفل ردیف `users.chat_id` در تراکنش redeem و daily claim اضافه شد تا مانند `dbLockRun` نسخه v8، درخواست‌های همان کاربر سریالی شوند؛ pending auto-plan نیز داخل تراکنش دوباره بررسی می‌شود. رگرسیون WebApp/Loyalty/Purchase اکنون `77 passed (311 assertions)` است؛ Pint و diff-check موفق. این تست‌ها SQLite هستند و صحت قفل MySQL چند worker را اثبات نمی‌کنند.

**WebApp profile UI (2026-11-23):** ورودی سازگار `/app.php` و صفحه `/users/profile.php` اضافه شدند. صفحه هیچ داده خصوصی را در HTML اولیه قرار نمی‌دهد؛ پروفایل، اکانت‌های متعلق به کاربر، موجودی/تاریخچه کیف پول و ایجاد کیف پول فقط از APIهای POST با `initData` امضاشده دریافت می‌شوند. جزئیات اکانت و حذف remote-first از endpointهای محافظت‌شده موجود استفاده می‌کنند؛ Loyalty UI نیز به `/api/loyalty.php` وصل است. `WebAppProfileTest` به‌همراه `WebAppAuthTest` و `LoyaltyWebAppTest`: `23 passed (137 assertions)`؛ Pint، diff-check و syntax check جاوااسکریپت موفق. این تست‌ها SQLite/HTTP fake هستند؛ Telegram واقعی، MySQL concurrency و Seller API واقعی هنوز اثبات نشده‌اند.

**Gift/PostConfig hardening (2026-11-23):** `PostConfigService::send()` و `sendSample()` در برابر exceptionهای settings/user lookup/render نیز fail-safe شدند تا پیام اختیاری نتیجه provision موفق را تغییر ندهد؛ fallback صریح خطای HTML دکمه‌های URL را حفظ می‌کند. `GlassButtonsService` برای URLهای HTTP(S) از `FILTER_VALIDATE_URL` استفاده می‌کند و whitespace/control characters را رد می‌کند. focused regression Gift/AdminGift/PostConfig/Start/AdminFeatures: `48 passed (254 assertions)` پس از افزودن تست‌های test/sample؛ Pint و diff-check موفق. Source v8 caller `LocalUserService::createService(notify=true)` هنوز به‌دلیل local-only بودن سرویس Laravel و نبود remote lifecycle در این مسیر منتقل نشده است.

**Backup permission hardening (2026-11-23):** permission مستقل `db_backup` روی هر دو action زمان‌بندی و ارسال دستی اعمال شد؛ صفحه برای کاربر دارای `features` ولی فاقد `db_backup` هیچ کنترل/فرمی برای بکاپ نمایش نمی‌دهد. `AdminFeaturesTest`: `10 passed (73 assertions)`؛ Pint و diff-check موفق. ساختار dump/retention/restore هنوز gapهای P6.5–P6.7 هستند.

**Next Step:** ادامه gapهای P6 (ChannelPost/PublicSalesChannel، Backup/Restore، monitoring، GatewayReport، Emoji import، Ticket attachments، LegacyKeyboard و remote lifecycle سرویس‌های Admin local) به ترتیب ریسک و وابستگی. قابلیت‌های وابسته به MySQL و API زنده تا پذیرش واقعی Partial می‌مانند.
