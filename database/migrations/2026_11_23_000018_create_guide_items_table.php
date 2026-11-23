<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('guide_items')) {
            Schema::create('guide_items', function (Blueprint $table): void {
                $table->id();
                $table->string('kind', 10)->default('guide');
                $table->string('category', 20)->nullable();
                $table->string('title', 120);
                $table->text('body')->nullable();
                $table->text('buttons_json')->nullable();
                $table->string('dl_os', 20)->nullable();
                $table->string('icon_id', 32)->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamp('created_at')->useCurrent();
                $table->index(['kind', 'category', 'is_active', 'sort_order'], 'guide_items_menu_idx');
            });
        } elseif (! Schema::hasColumn('guide_items', 'icon_id')) {
            // The v8 runtime added this field to older guide_items tables lazily.
            Schema::table('guide_items', function (Blueprint $table): void {
                $table->string('icon_id', 32)->nullable();
            });
        }

        $guides = [
            ['guide', 'android', 'آموزش اتصال در اندروید', "🤖 <b>آموزش اتصال در اندروید</b>\n\n۱) از دکمهٔ «دانلود نرم‌افزار» پایین همین پیام، برنامه را نصب کنید.\n۲) برنامه را باز کنید و نام کاربری و رمز عبوری که بعد از خرید برایتان ارسال شده را وارد کنید.\n۳) روی دکمهٔ اتصال بزنید و اجازهٔ ساخت اتصال VPN را تأیید کنید.\n\n💡 اگر سرویس شما از نوع «ساب‌لینک» است، لینک سابسکریپشن را در برنامه‌هایی مثل V2RayNG اضافه کنید.\nاگر وصل نشد، سرور یا پروتکل دیگری را امتحان کنید یا از بخش «پشتیبانی و تیکت» به ما پیام بدهید.", 'android', 1],
            ['guide', 'ios', 'آموزش اتصال در آیفون', "🍎 <b>آموزش اتصال در آیفون (iOS)</b>\n\n۱) از دکمهٔ «دانلود نرم‌افزار» پایین همین پیام، برنامه را نصب کنید.\n۲) برنامه را باز کنید و نام کاربری و رمز عبوری که بعد از خرید برایتان ارسال شده را وارد کنید.\n۳) روی دکمهٔ اتصال بزنید و در پنجرهٔ سیستم، «Allow» را بزنید تا اتصال VPN اضافه شود.\n\n💡 اگر سرویس شما از نوع «ساب‌لینک» است، لینک سابسکریپشن را در برنامه‌هایی مثل V2Box اضافه کنید.\nاگر وصل نشد، سرور یا پروتکل دیگری را امتحان کنید یا از بخش «پشتیبانی و تیکت» به ما پیام بدهید.", 'ios', 2],
            ['guide', 'windows', 'آموزش اتصال در ویندوز', "🖥 <b>آموزش اتصال در ویندوز</b>\n\n۱) از دکمهٔ «دانلود نرم‌افزار» پایین همین پیام، فایل نصب را دانلود و نصب کنید.\n۲) برنامه را باز کنید و نام کاربری و رمز عبوری که بعد از خرید برایتان ارسال شده را وارد کنید.\n۳) روی دکمهٔ اتصال بزنید.\n\n💡 اگر برنامه با آنتی‌ویروس یا فایروال مشکل داشت، آن را در لیست مجاز (Allow) قرار دهید.\nاگر وصل نشد، سرور یا پروتکل دیگری را امتحان کنید یا از بخش «پشتیبانی و تیکت» به ما پیام بدهید.", 'windows', 3],
            ['guide', 'mac', 'آموزش اتصال در مک', "💻 <b>آموزش اتصال در مک</b>\n\n۱) از دکمهٔ «دانلود نرم‌افزار» پایین همین پیام، برنامه را دانلود و نصب کنید.\n۲) برنامه را باز کنید و نام کاربری و رمز عبوری که بعد از خرید برایتان ارسال شده را وارد کنید.\n۳) روی دکمهٔ اتصال بزنید و اگر سیستم اجازه خواست، تأیید کنید.\n\nاگر وصل نشد، سرور یا پروتکل دیگری را امتحان کنید یا از بخش «پشتیبانی و تیکت» به ما پیام بدهید.", 'mac', 4],
            ['faq', null, 'اطلاعات اکانتم را بعد از خرید کجا می‌بینم؟', "بعد از تأیید پرداخت، نام کاربری و رمز عبور برایتان ارسال می‌شود.\nبعداً هم همیشه از بخش «سرویس‌های من» یا «پروفایل» در ربات قابل مشاهده است.", '', 1],
            ['faq', null, 'چطور اشتراکم را تمدید کنم؟', 'از منوی ربات «خرید اشتراک» ← «تمدید اکانت فعلی» را بزنید، اکانت موردنظر و پلن را انتخاب کنید و پرداخت را انجام دهید.', '', 2],
            ['faq', null, 'وصل نمی‌شوم، چه کنم؟', "۱) اینترنت خودتان را بررسی کنید.\n۲) برنامه را به آخرین نسخه به‌روز کنید.\n۳) سرور یا پروتکل دیگری را امتحان کنید.\n۴) اگر حل نشد، از «پشتیبانی و تیکت» پیام بدهید تا بررسی کنیم.", '', 3],
            ['faq', null, 'حجم یا زمان اکانتم تمام شده، چه کنم؟', 'همان اکانت را از «خرید اشتراک» ← «تمدید اکانت فعلی» تمدید کنید. نیازی به ساخت اکانت جدید نیست.', '', 4],
        ];

        DB::transaction(function () use ($guides): void {
            // Respect v8's one-time marker. In particular, do not recreate
            // starter rows if an administrator deliberately deleted them.
            if (Schema::hasTable('panel_settings')) {
                $seeded = DB::table('panel_settings')->where('setting_key', 'guide_seeded')->value('setting_value');
                if ((string) $seeded === '1') {
                    return;
                }
                DB::table('panel_settings')->updateOrInsert(
                    ['setting_key' => 'guide_seeded'],
                    ['setting_value' => '1', 'updated_at' => now()],
                );
            }

            // Existing v8 content is always authoritative; defaults are only
            // inserted once when no guide/FAQ rows exist at all.
            if (DB::table('guide_items')->exists()) {
                return;
            }

            foreach ($guides as [$kind, $category, $title, $body, $download, $sort]) {
                DB::table('guide_items')->insert([
                    'kind' => $kind,
                    'category' => $category,
                    'title' => $title,
                    'body' => $body,
                    'buttons_json' => '[]',
                    'dl_os' => $download,
                    'sort_order' => $sort,
                    'is_active' => true,
                ]);
            }
        });
    }

    public function down(): void
    {
        // Preserve this data table on rollback: it may have existed in the v8
        // database before Laravel adopted it. Deleting it would destroy content.
    }
};
