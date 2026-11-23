# چک‌لیست همگام‌سازی با Connectix - feature (Airoxnet)

مرجع: `C:\xampp\htdocs\Bots\Connectix - feature` (فورک مرجع UI/قابلیت).
مستند تغییرات: `AIROXNET_CHANGES.md` — اسکیمای دیتابیس: `setup/migrations.php` + `database.sql`.
قاعده: هر آیتم فقط بعد از **سبز شدن تست‌های خودش** تیک می‌خورد؛ هیچ آیتمی بدون تست قبول نیست.

> ممیزی و انتقال قابلیت‌های بسته `admins-clean-v8-final (1).zip` در چک‌لیست مستقل [`admins-clean-v8-port-checklist.md`](admins-clean-v8-port-checklist.md) و ماتریس [`admins-clean-v8-feature-matrix.md`](admins-clean-v8-feature-matrix.md) پیگیری می‌شود؛ این چک‌لیست تاریخی Airoxnet برای آن بسته مرجع کامل محسوب نمی‌شود.
>
> **افزودهٔ وضعیت Connectix v8 (2026-11-23؛ صرفاً نمای مکمل):** این جدول وضعیت قابلیت‌های v8 را منعکس می‌کند؛ جزئیات source/target/acceptance در دو سند مستقل بالا مرجع نهایی است. هیچ موردی صرفاً به‌دلیل وجود class/route کامل تلقی نشده است.
>
> | حوزه | وضعیت Laravel | شواهد جاری | پذیرش باقی‌مانده |
> |---|---|---|---|
> | Setup/Upgrade | Partial | `SetupWizardController` قبل از migrate snapshot+manifest می‌سازد؛ preserve-empty، `SetupOperationLock` و `migrate --isolated`؛ cookie-only unlock مطابق v8؛ SetupTest 46/205 و SetupHardeningTest 6/18 | MySQL migration/lock concurrency و session/cookie در هاست |
> | Runtime compatibility | Complete for Laravel target | `composer.json` PHP `^8.3` و Laravel `^13.0`؛ محیط تست این شاخه PHP 8.5.9؛ `docs/deployment.md` حداقل PHP 8.3+ | ماتریس extensionها و پذیرش PHP-FPM/CLI روی هاست نهایی |
> | Legacy wallet/transaction import | Deliberately not imported | v8 `setup/setup.php` نیز import را به‌دلیل نبود endpoint در Seller External API skip می‌کند؛ Laravel هیچ ledger تاریخی را از Seller API حدس نمی‌زند | نگهداری backup دیتابیس قدیمی؛ در صورت نیاز، export مستقل + mapping + reconciliation و تأیید مالک محصول پیش از cutover |
> | Plan visibility | Partial | Admin Features + `PlanVisibilityService`; customer catalogue filters hidden plans while full lookup/settlement/AutoRenew retains existing-plan renewal; `PlanVisibilityTest` و `AdminFeaturesTest` | MySQL settings-write concurrency و live seller/local-panel catalogue |
> | Bundle owner slug change | Partial | Account detail button + `BundleSlugHandler` prompt/input/cancel, owner check, v8 grammar/reset, upstream `revokeSub` and DB-locked 120s cooldown; migration `2026_11_23_000017`; `BundleSlugHandlerTest`, `BundleLifecycleTest`, `AccountMenuTest` | MySQL row-lock race and real panel `revokeSub` support/semantics |
> | GlassButtons/custom emoji rendering | Partial | `EmojiService::renderText/renderHtml` + centralized Telegram send/edit text/photo/caption wrappers; PostConfig sample keeps trusted HTML; `EmojiRenderingTest` 41 tests in regression group | Real Telegram style/icon and Premium owner capability |
> | AutoTick/Cron/Monitoring | Partial | after-flush webhook و panel termination، reentrancy، 15s cadence، shared locks، job isolation؛ Broadcast/crypto/gateway/backup/bundle/renew/report/health jobs؛ Monitoring/CronWiring/AutoTick tests | FPM/LiteSpeed و schedule واقعی؛ MySQL multi-worker و Telegram زنده |
> | Broadcast | Partial | DB lifecycle + SSE/stop/recovery/schedule و Telegram admin composer برای content/preview/test/confirm/schedule؛ `AdminBroadcastTest`، migration و `TelegramBroadcastHandlerTest` | generic reply_markup، custom emoji کامل، MySQL و Telegram واقعی |
> | Winback | Partial | manual campaign و automatic former-payer discovery با payment-cycle idempotency و durable queue؛ `AdminWinbackTest` و `WinbackBotTest` | MySQL discovery concurrency و Telegram/cron واقعی |
> | Backup/Restore | Partial | DB/files backup، manifest/hash، retention، selected restore، pre-restore snapshots و rollback؛ `DbRestoreAdminServiceTest` و `FilesBackupAdminServiceTest` | MySQL واقعی؛ v8 executable objects و SQLite restore عمداً fail-closed/unsupported |
> | Emoji assignment/import | Partial | key/button/start/inbox، target picker، beginText/saveText، pack import و primary-admin guard؛ `EmojiAssignmentTest` | Premium owner/Fragment و Telegram واقعی |
> | Gateway report / cooldown | Partial | aggregate provider/wallet report، manual+scheduled send؛ open-order cooldown و timezone-normalized expiry؛ `GatewayReportServiceTest` و `GatewayPaymentFlowTest` | channel send/provider contracts و MySQL scheduling |
> | Ticket attachments / ChannelPost | Partial | private attachments/owner+staff download/relay و ChannelPost CRUD/send/preview/history؛ focused feature tests | Telegram واقعی، bot/channel rights و MySQL |
> | Reseller/FlashSale | Partial | admin+bot lifecycle و purchase/renewal pricing integration؛ `AdminResellerTest`, `ResellerBotFlowTest`, `AdminFlashSaleTest`, `FlashSaleBotTest`, `FlashSalePurchaseTest` | MySQL concurrent quota/sale-end و live payment/panel |
>
> **Verification این نشست:** Full PHPUnit suite نهایی: 1280 passed، 1 skipped (5892 assertions؛ 187.41s)؛ Guide/FAQ + Coupon regression: 71 passed/254 assertions؛ Purchase/Coupon callback regression: 11 passed/36 assertions. `vendor/bin/pint --test` و `git diff --check` موفق‌اند. Verificationهای قبلی Setup، PlanVisibility، Bundle، Emoji، Broadcast/AutoTick/Winback، Backup/Restore و Gateway در خطوط بعدی حفظ شده‌اند. SQLite و HTTP fake جایگزین MySQL concurrency، Telegram/Seller API واقعی یا staging acceptance نیستند.
>
> وضعیت موج P2.10 در مرجع v8: account pool چندفروشنده، اولویت، owner affinity، plan-ID translation، failover و circuit breaker در Laravel پیاده‌سازی شده‌اند. Full PHPUnit suite در آخرین اجرای 2026-11-22 پس از اصلاح seller pinning با `900 passed / 3838 assertions` سبز شد. تست هم‌زمانی MySQL و Seller API زنده همچنان شرط بستن کامل P2.10 هستند. جزئیات انتقال Custom Plan v8 در دو سند مرجع مستقل ثبت شده و فعلاً `partial` است: مسیر Connectix پویا/امن پیاده شده، اما driver ساخت اکانت روی پنل‌های محلی هنوز وجود ندارد و آن مسیر به تحویل دستی می‌رود.

> وضعیت P2.3/P2.4 در مرجع v8: mapping چندپنلی با Commit `ef9b757` ثبت شده است. Bundle bot-purchase، عملیات اصلی lifecycle، لینک اشتراک تجمیعی، setter/rotation آدرس، Admin member add/remove و sync دقیقه‌ای + hot-sync حدود ۲۰ثانیه‌ای در Laravel پیاده شده‌اند. prompt تغییر slug در AccountHandler/BundleSlugHandler با کنترل مالکیت، grammar و cooldown ۱۲۰ثانیه‌ای متصل شده است؛ force-remove عمداً ارائه نشده تا اکانت remote مبهم یتیم نشود. MySQL concurrency و semantics واقعی API پنل هنوز پذیرش می‌خواهند؛ نتیجهٔ تست HTTP fake به معنی تأیید API زنده نیست.
>
> وضعیت P3.3/P3.4 در مرجع v8: Extra Traffic برای اکانت‌های محلی `P{panel}_{remote}` و Bundle `BN{id}` پیاده شد؛ تنظیم حداکثر ۸ بسته، قیمت سمت سرور، Bot callback با ownership check و update-ID idempotency، debit/order/ledger اتمیک، افزایش limit پنل و pooled Bundle cap، refund فقط برای شکست قطعی قبل از mutation، و `manual_review` بدون retry/refund برای outcome مبهم/partial یا processing رهاشده (با scheduler بازیابی) پیاده شده‌اند. اگر افزایش limit موفق و re-enable رد شود، سفارش partial است و refund نمی‌شود. Migration `2026_11_22_000012` است. `ExtraTrafficTest` در 2026-11-23: `12 passed / 62 assertions`؛ آزمون‌های SQLite/fake جایگزین MySQL concurrency و API واقعی نیستند.
>
> وضعیت P3.1/P3.2 در مرجع v8: AutoRenew با opt-in هر اکانت، آخرین پلن موفق، قیمت روز با تخفیف نماینده/حراج، lead window، trigger انقضا/اتمام حجم، cooldown، lock، برداشت اتمیک، Payment + ClientProvisioner، refund یک‌باره برای شکست قطعی، و manual_review برای نتیجه مبهم پیاده شد. تنظیمات/وضعیت در Admin Features و دکمه روشن/خاموش در جزئیات اکانت است؛ scheduler هر ۱۰ دقیقه اجرا می‌شود. Migration `2026_11_23_000001` است. SQLite/fake جایگزین MySQL concurrency و API زنده نیست.
>
> وضعیت P3.5–P3.8: Gift Card با خرید کیف پولی اتمیک از Seller catalog (مطابق v8؛ بدون local-panel plans و بدون Free/custom/manual)، کد امن/expiry/پیام، deep link، claim یک‌باره، rate limit، provisioning، admin campaign/list/filter/cancel/refund و ledgerهای `GIFT`/`GIFT_REFUND` منتقل شد. Migration `2026_11_23_000002` است. POST مبهم یا claim stale به `manual_review` می‌رود؛ بدون retry و بدون refund خودکار. اپراتور می‌تواند پس از بررسی remote، complete/release/refund را بدون ارسال POST جدید ثبت کند. تست‌های focused Gift/PostConfig در 2026-11-23: `151 passed / 591 assertions`؛ MySQL concurrency و Seller API واقعی هنوز نیازمند acceptance هستند.
>
> وضعیت P5.5/P6.10/P6.17: PostConfig/GlassButtons برای پیام پس از خرید، تمدید، تست رایگان و Gift با placeholderهای escaped `{name}`/`{username}`، HTML، URL allowlist، colored inline buttons، custom emoji و fallback بعد از rejection قطعی Telegram اضافه شدند. خطای آماده‌سازی پیام اختیاری روی نتیجه provisioning اثر ندارد؛ fallback HTML دکمه‌های URL را نگه می‌دارد و URLهای malformed/دارای whitespace رد می‌شوند. تنظیمات و ارسال نمونه در Admin Features است؛ ارسال با transport ambiguity تکرار نمی‌شود. مسیر Admin local service نیز پس از lifecycle راه‌دورِ قطعی اعلان account/PostConfig را ارسال می‌کند. TicketButton فقط دو caller واقعی v8 یعنی Broadcast و Winback را دارد؛ ChannelPost/Guide/Ticket caller در source وجود ندارد.
>
> وضعیت P6.9/P6.14/P6.15: `WebAppAuthService` با HMAC/age/future validation، مالکیت `Client` و same-origin + permission برای Admin پیاده شد. ورودی `/app.php` و UI پروفایل `/users/profile.php` با داده‌گیری فقط از APIهای POST امضاشده منتقل شدند؛ شامل لیست اکانت‌ها، جزئیات/حذف، کیف پول/تاریخچه/ایجاد کیف پول و Loyalty. APIهای `/api/client_details.php`، `/api/delete_plan.php`، `/api/profile.php`، `/api/profile_wallet.php` و `/api/loyalty.php` اضافه شدند. Loyalty شامل summary، reward catalog/history/codes، تمام reward kindها، daily claim، voucher validation، FIFO ledger، payment/first/renewal earn hooks و manual/auto-plan lifecycle است؛ redeem/daily با lock ردیف User سریالی شده و pending auto-plan درون تراکنش دوباره بررسی می‌شود. ambiguous provisioning بدون retry/refund freeze می‌شود. Migration `2026_11_23_000003` ستون‌های `delivered_code` و `user_note` را اضافه می‌کند. WebApp/Loyalty/Purchase regression: `77 passed / 311 assertions`; WebApp profile/auth/Loyalty regression: `23 passed / 137 assertions`. SQLite/fake HTTP است؛ MySQL concurrency و Telegram/Seller API واقعی هنوز اثبات نشده‌اند.

> Backup permission و lifecycle: actionهای `db_backup_schedule`، `db_backup_send_now` و ارسال فایل در `AdminFeaturesController` مجوز مستقل `db_backup` را کنترل می‌کنند؛ داشتن `features` به‌تنهایی کافی نیست. DB/files backup، manifest/hash، retention، selected restore، pre-restore snapshot و rollback در `DbBackupAdminService`، `FilesBackupAdminService` و `DbRestoreAdminService` پیاده شده‌اند؛ restore فقط برای primary admin با password و در صورت فعال بودن TOTP انجام می‌شود. `AdminFeaturesTest` و تست‌های مستقل restore/backup سبز هستند. MySQL واقعی و executable objects در v8 عمداً fail-closed باقی مانده‌اند.

---

## موج ۱ — زیرساخت مشترک (قبل از بقیه)

- [x] **W1.1** مایگریشن جدول‌های فروش/مالی: `resellers`, `reseller_requests`, `reseller_referrals`, `reseller_commissions`, `reseller_payouts`, `payment_cards`, `flash_sales`, `transactions_audit_log`
- [x] **W1.2** مایگریشن جدول‌های پشتیبانی/مدیریت: `tickets`, `ticket_messages`, `admins` + `is_primary`/`is_active`/`permissions`/`2fa`, `login_attempts`, `admin_activity`
- [x] **W1.3** مایگریشن جدول‌های ربات: `bot_buttons`, `bot_emojis`, `emoji_packs_imported`, `broadcast_logs`, `broadcast_recipients`, `scheduled_broadcasts`
- [x] **W1.4** مایگریشن جدول‌های درگاه/کریپتو: `payment_gateways`, `gateway_orders`, `crypto_payments`, `crypto_hashes`
- [x] **W1.5** مایگریشن جدول‌های فروشگاه/چرخه حیات: `loyalty_points`, `loyalty_rewards`, `loyalty_redemptions`, `loyalty_codes`, `panels`, `local_plans`, `custom_plan_settings`
- [x] **W1.6** مایگریشن جدول‌های اعلان/بازگشت/اعتبار: `notification_settings`, `plan_notifications_sent`, `winback_settings`, `winback_logs`, `winback_sent`, `welcome_credit_log`, `coupon_restrictions`
- [x] **W1.7** ستون‌های جدید روی جداول موجود: `payments.src_card`, `payments.receipt_image/transaction_id/approved_by/approved_at/delivered_service_info/currency/gateway_data`, `wallet_transactions.src_card/description`, `users.referred_by/is_blocked`, `clients.count_of_devices/is_deleted/expire_date/plan_status`

## موج ۲ — کروم پنل و اسکین‌ها (UI فقط)

- [x] **W2.1** ۸ تم ThemeService (airox-gold، airox-violet، اقیانوس، جنگل، غروب، رز، نیمه‌شب، گرافیت) در `connectix.css` + صفحه «ظاهر و تم» (admin/appearance) با پیش‌نمایش زنده و ذخیره تم پیش‌فرض پنل
- [x] **W2.2** منوی گروهی کامل Airoxnet در sidebar: گروه‌های عمومی/فروشگاه/ربات/حساب با badge تیکت باز، کارت نسخه، لینک کانال، فیلتر بر اساس نقش/دسترسی ادمین
- [x] **W2.3** topbar کامل: pill وضعیت سیستم، سلام روز/شب + ساعت تهران زنده، تاریخ شمسی، zنگارش swatch پوسته، دکمه تم
- [x] **W2.4** رفرش داشبورد به سبک Airoxnet: KPI های کامل (کاربران، مشتریان، درآمد امروز/ماه/کل، تیکت باز، نمایندگان فعال) + sparkline + نمودار وضعیت تراکنش‌ها (doughnut) + پراستفاده‌ترین کدهای تخفیف + بازه نمودار (۷/۳۰/۹۰ روز) — بدون شکستن قواعد v22-v24 (تاریخ شمسی، حذف کارت سرویس‌های فعال، «—» برای دوره صفر)
- [x] **W2.5** صفحه «ایمیل و رمز عبور» (حساب) + «امنیت حساب» + «فعالیت‌ها» (admin_activity)

## موج ۳ — صفحات پنل (هر صفحه: کنترلر + ویو + تست)

- [x] **W3.1** کاربران مستقل و سرویس‌ها (`localservices`) — افزودن کاربر با چت‌آیدی، ساخت سرویس روی پنل محلی، جستجو، بلاک/رفرش/حذف
- [x] **W3.2** نمایندگی‌ها (`reseller`) — لیست، درصد کمیسیون، سهمیه تست رایگان (ماهانه/کلی + صفر کردن مصرف)، درخواست‌ها، تنظیمات
- [x] **W3.3** تیکت‌ها (`tickets`) — لیست با badge باز، پاسخ ادمین، تغییر وضعیت، رتبه‌دهی، تاریخچه
- [x] **W3.4** ادمین‌ها (`admins`) — ساخت/ویرایش/فعال‌غیرفعال، دسترسی جداگانه هر ادمین، 2FA، قفل ادمین اصلی
- [x] **W3.5** درگاه‌های پرداخت (`gateways`) — زرین‌پال/نکست‌پی/NOWPayments + صف فعال‌سازی و نرخ
- [x] **W3.6** پنل‌های VPN و پلن‌ها (`panels`) — Marzban/3x-ui/Remnawave/Hiddify + پلن‌های محلی + تست اتصال + رمز AES-256-GCM
- [x] **W3.7** پرداخت کریپتو (`crypto`) — تنظیم شبکه/آدرس/تایید خودکار + صف بررسی هش‌ها
- [~] **W3.8** کد تخفیف (`coupons`) — جدول محلی مطابق v8، local-first، plan/date restrictions، usage cap از پرداخت موفق، reseller gate و جلوگیری از صفرشدن فاکتور عادی؛ `AdminCouponsTest`, `CouponServiceTest`, `PurchaseFlowTest`. MySQL concurrent cap و Seller API/payment واقعی هنوز پذیرش می‌خواهند.
- [x] **W3.9** پلن سفارشی (`custom-plan`) — قیمت/GB/روز + متن‌ها
- [x] **W3.10** حراج زمان‌دار (`flash-sales`) — تعریف/فعال‌سازی/حذف + بنر و تایمر ربات
- [x] **W3.11** سیستم امتیازدهی (`loyalty`) — تنظیم امتیاز، جوایز، لیست کدها، کسر/افزودن دستی با دلیل
- [x] **W3.12** کارت‌های مشکوک (`cards`) — آستانه + لیست کارت‌های تکراری
- [x] **W3.13** دکمه‌های صفحه اصلی (`buttons`) — ۳ صفحه (main_menu / buy_screen / os_screen)، برچسب، ایموجی، رنگ، ردیف/ستون
- [x] **W3.14** ایموجی‌های پرمیوم (`emojis`) — ثبت/ویرایش/پک/پیش‌نمایش
- [x] **W3.15** یادآور و هشدار (`notifications`) — روز قبل انقضا، درصد مصرف، تست ارسال
- [x] **W3.16** بازگشت مشتری (`winback`) — تنظیم روز نخرید، پیام، کد تخفیف، اجرا/توقف کمپین
- [x] **W3.17** ویژگی‌های ویژه (`features`) — برند، ایموجی استارت، اعتبار خوش‌آمدگویی، بکاپ دیتابیس خودکار، قفل نصب
- [~] **W3.18** Guide/FAQ دیتابیس‌محور — CRUD پنل، seed یک‌باره v8، دسته‌بندی سیستم‌عامل، FAQ، HTML امن، GlassButtons، دانلود خودکار و premium icon؛ `AdminGuideTest`, `GuideAndDownloadMenuTest`, `SupportFaqMenuTest`. Telegram واقعی و Premium icon ownership هنوز پذیرش می‌خواهند.

## موج ۴ — سمت ربات (هندلرها + سرویس‌های سخت‌افزاری)

- [x] **W4.1** `CryptoPayService` — سفارش TRX/TON، نرخ نوبیتکس، استخراج هش، تایید خودکار، دکمه‌های ادمین؛ callback data `crypto_*`
- [x] **W4.2** `OnlineGatewayService` — زرین‌پال/نکست‌پی/NOWPayments، callback `gw_*`، callback URL
- [x] **W4.3** `CustomPlanService` — فروش GB/روز دلخواه، callback `customplan_*`
- [x] **W4.4** `TicketService` — تیکت در ربات، callback های `tickets*`/`myticket`/`reply`/`close`/`user`/`uclose`/`tkhist` + rateTicket
- [x] **W4.5** `ResellerService` — درخواست/تایید نمایندگی، کمیسیون، callback های `repreqok/no` + سهمیه تست
- [x] **W4.6** `LoyaltyService` — امتیاز از پرداخت، تبدیل به کد، اعمال در پرداخت، پیام ربات
- [x] **W4.7** دکمه‌های داینامیک + رنگ خودکار (`autoButtonColor`) در `KeyboardFactory` — خواندن `bot_buttons` + `default_button_color`
- [x] **W4.8** حراج زمان‌دار در خرید — قیمت خط‌خورده، تایمر، اعمال در همه روش‌های پرداخت
- [x] **W4.9** `FlashSaleService`/`CardTrackService`/`WelcomeCreditService`/`NotificationService`/`WinbackService` + کرانها — سیمکشی `routes/console.php` + `CronWiringTest` (8 تست)
- [x] **W4.10** شماره کارت پرداخت‌کننده در رسیدها (`payments.src_card`) + نمایش در لیست‌ها

## موج ۵ — همگرایی و تست نهایی

- [x] **W5.1** `HandlerRegistry` + مسیرهای وب همه صفحات جدید + منوی کناری با لینکهای فعال — ۲۴ مرجع سایدبار، صفر روت کمبودی (`admin.security.show` + `pay.gateway.callback` افزوده شد)
- [x] **W5.2** `docs/feature-port.md` — جدول نگاشت هر قابلیت Airoxnet به فایل Laravel (۳۸ ارجاع تست + ۹ مرجع فایل، همه راستیآزماییشده)
- [x] **W5.3** suite کامل سبز — **821 تست / 3375 assertion** + `pint --test` passed + `composer validate` valid + `git diff --check` OK
- [x] **W5.4** commit های تفکیکشده per-wave + push (`8de701c` کرونها، `480af22` 2FA/روتها، `bd1f725` مستندات/pint) + آپدیت همین چکلیست

---

### قرارداد‌های ثابت (همه موج‌ها)

- callback_data های legacy **دست نمی‌خورند** — همان رشته‌ها.
- `payments.is_paid` سه‌حالته (NULL = در انتظار)؛ قیمت VARCHAR با جداکننده هزارگان (پاک‌سازی با REPLACE قبل از CAST).
- درآمد داشبورد بر اساس `approved_at` (fallback `created_at` با `Schema::hasColumn`)، ماه‌شمسی تهران.
- قرمزی/سبزی دکمه‌ها: ✅/«تایید/پرداخت» → سبز، ❌/«انصراف/لغو/حذف» → قرمز (توابعی که همه کیبوردها را می‌پوشانند).
- هر ادمین فقط به بخش‌هایش دسترسی دارد؛ callback های ادمین با `AdminGuard`؛ هر کوئری اکانت ownership-check (anti-IDOR).
- CSP فقط self — هیچ CDN؛ Chart.js/Font Awesome از `public/vendor/`.
