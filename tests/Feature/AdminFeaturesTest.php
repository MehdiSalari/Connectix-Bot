<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\User;
use App\Models\WelcomeCreditLog;
use App\Services\Features\AutoRenewService;
use App\Services\Features\DbBackupAdminService;
use App\Services\Features\ExtraTrafficService;
use App\Services\Features\PostConfigService;
use App\Services\Features\StartEmojiAdminService;
use App\Services\Features\WelcomeCreditAdminService;
use App\Services\Telegram\TicketButtonService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ویژگیهای ویژه — the special-features page: brand settings, the /start
 * emoji, the welcome-credit eligibility policy (exists, never bought, never
 * granted) and the database backup — both the schedule settings and the
 * send-now seam that must build the dump file even when no transport is
 * configured. The backup files the tests create are cleaned up afterwards.
 */
class AdminFeaturesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> Backup files to remove after each test. */
    private array $backupFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'connectix_bot.telegram.token' => 'test-token',
            'connectix_bot.connectix.token' => 'panel-token',
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
            'connectix_bot.connectix.panel_url' => 'https://seller.connectix.vip',
            'connectix_bot.app_name' => 'Acme VPN',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->backupFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
            if (is_file($path.'.manifest.json')) {
                @unlink($path.'.manifest.json');
            }
        }

        parent::tearDown();
    }

    private function makeAdmin(AdminRole $role = AdminRole::Admin): Admin
    {
        return Admin::query()->create([
            'email' => $role->value.'-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => $role,
            'permissions' => $role === AdminRole::Editor ? json_encode(['dashboard', 'features']) : null,
        ]);
    }

    private function postingAs(AdminRole $role = AdminRole::Admin)
    {
        return $this->actingAs($this->makeAdmin($role), 'admin');
    }

    private function makeUser(string $chatId = '888'): User
    {
        return User::query()->create([
            'chat_id' => $chatId,
            'telegram_id' => 'tg_'.$chatId,
            'name' => 'Ali',
            'created_at' => now(),
        ]);
    }

    private function makePayment(string $chatId, ?string $isPaid, string $method = 'card'): void
    {
        // Raw insert: `method` is cast to the PaymentMethod enum, which has
        // no 'loyalty' case the policy also cares about.
        DB::table('payments')->insert([
            'chat_id' => $chatId,
            'client_id' => 'new',
            'plan_id' => 'plan-x',
            'price' => '120,000',
            'is_paid' => $isPaid,
            'method' => $method,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    // -----------------------------------------------------------------
    // Brand
    // -----------------------------------------------------------------

    public function test_the_brand_settings_are_saved_and_shown(): void
    {
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'brand',
                'brand_name' => 'AcmeNet',
                'brand_channel_url' => 'https://t.me/acmenet',
            ])
            ->assertOk()
            ->assertSee('تنظیمات برند ذخیره شد.');

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'brand_name', 'setting_value' => 'AcmeNet']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'brand_channel_url', 'setting_value' => 'https://t.me/acmenet']);

        // The saved name comes back into the form value on the next render.
        $this->postingAs()
            ->get(route('admin.features.index'))
            ->assertOk()
            ->assertSee('value="AcmeNet"', false)
            ->assertSee('https://t.me/acmenet', false);
    }

    public function test_hidden_plan_settings_round_trip_and_keep_ids_missing_from_a_temporary_panel_response(): void
    {
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'hidden_plans',
                'listed' => ['plan-a', 'plan-b'],
                'hidden' => ['plan-b'],
            ])
            ->assertOk()
            ->assertSee('وضعیت نمایش پلن‌ها ذخیره شد.');

        $this->assertDatabaseHas('panel_settings', [
            'setting_key' => 'hidden_plan_ids',
            'setting_value' => json_encode(['plan-b']),
        ]);

        // The current provider response only includes plan-a. The old hidden
        // plan must keep its state until the panel returns it to the list.
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'hidden_plans',
                'listed' => ['plan-a'],
                'hidden' => [],
            ])
            ->assertOk();

        $this->assertDatabaseHas('panel_settings', [
            'setting_key' => 'hidden_plan_ids',
            'setting_value' => json_encode(['plan-b']),
        ]);
    }

    public function test_features_page_lists_paid_plans_for_visibility_management(): void
    {
        Cache::put('connectix_bot.seller_plans', [
            'groups' => [['name' => 'default']],
            'seller_plan_group' => [[
                'group_name' => 'default',
                'seller_plans' => [[
                    'id' => 'paid-plan',
                    'title' => '(1x) 30GB-1M Paid',
                    'type' => 'Premium',
                    'is_displayed_in_robot' => true,
                    'group_name' => 'default',
                    'count_of_devices' => 1,
                ]],
            ]],
        ], now()->addMinutes(5));

        $this->postingAs()
            ->get(route('admin.features.index'))
            ->assertOk()
            ->assertSee('مخفی کردن پلن‌ها')
            ->assertSee('(1x) 30GB-1M Paid');
    }

    // -----------------------------------------------------------------
    // Start emoji
    // -----------------------------------------------------------------

    public function test_the_start_emoji_settings_round_trip(): void
    {
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'start_emoji',
                'emoji_enabled' => '1',
                'emoji_char' => '🚀',
                'custom_emoji_id' => '5341234567890123',
            ])
            ->assertOk()
            ->assertSee('تنظیمات ایموجی استارت ذخیره شد.');

        $emoji = StartEmojiAdminService::get();
        $this->assertTrue($emoji['enabled']);
        $this->assertSame('🚀', $emoji['emoji_char']);
        // Non-digits are stripped out of the premium id.
        $this->assertSame('5341234567890123', $emoji['custom_emoji_id']);
        $this->assertStringContainsString('<tg-emoji emoji-id="5341234567890123">', StartEmojiAdminService::render());

        // Disabling it flips only the flag; the char falls back to 👋 when cleared.
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'start_emoji',
                'emoji_char' => '  ',
            ])
            ->assertOk();

        $emoji = StartEmojiAdminService::get();
        $this->assertFalse($emoji['enabled']);
        $this->assertSame('👋', $emoji['emoji_char']);
    }

    // -----------------------------------------------------------------
    // Welcome credit
    // -----------------------------------------------------------------

    public function test_welcome_credit_eligibility_never_pays_twice_or_ignores_a_buyer(): void
    {
        // A fresh user with no payments is eligible.
        $this->makeUser('888');
        $this->assertTrue(WelcomeCreditAdminService::eligible('888'));

        // A settled non-loyalty payment disqualifies them.
        $buyer = $this->makeUser('889');
        $this->makePayment($buyer->chat_id, '1');
        $this->assertFalse(WelcomeCreditAdminService::eligible('889'));

        // A pending receipt does not: nothing has been paid yet.
        $this->makeUser('890');
        $this->makePayment('890', null);
        $this->assertTrue(WelcomeCreditAdminService::eligible('890'));

        // After the grant is logged, the same user is never eligible again.
        WelcomeCreditLog::query()->create(['chat_id' => '888', 'amount' => 5000]);
        $this->assertFalse(WelcomeCreditAdminService::eligible('888'));

        // Unknown chats are not eligible at all.
        $this->assertFalse(WelcomeCreditAdminService::eligible('999'));
    }

    // -----------------------------------------------------------------
    // Database backup
    // -----------------------------------------------------------------

    public function test_send_now_builds_the_dump_file_even_without_a_transport(): void
    {
        $result = DbBackupAdminService::sendNow();

        // No sender is configured, so the send fails — but the file exists.
        $this->assertFalse($result['ok']);
        $this->assertNotNull($result['error']);
        $this->assertNotNull($result['path']);
        $this->assertFileExists($result['path']);
        $this->assertGreaterThan(0, filesize($result['path']));

        $dump = (string) file_get_contents($result['path']);
        $this->assertStringContainsString('Connectix database backup', $dump);
        $this->assertStringContainsString('Table: admins', $dump);

        // The failed attempt is remembered for the page's status card.
        $settings = DbBackupAdminService::get();
        $this->assertNotSame('', $settings['last_attempt_at']);
        $this->assertSame($result['error'], $settings['last_error']);
        $this->assertSame('', $settings['last_sent_at']);
        $this->assertFileExists($result['path'].'.manifest.json');
        $manifest = json_decode((string) file_get_contents($result['path'].'.manifest.json'), true);
        $this->assertSame(2, $manifest['format']);
        $this->assertArrayHasKey('admins', $manifest['tables']);
        $this->assertSame($manifest['tables']['admins']['expected_rows'], $manifest['tables']['admins']['rows']);
        $this->assertSame(filesize($result['path']), $manifest['dump']['size']);
        $this->assertSame(hash_file('sha256', $result['path']), $manifest['dump']['sha256']);

        $this->backupFiles[] = $result['path'];
    }

    public function test_dump_streams_large_tables_and_encodes_binary_values(): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->exec('CREATE TABLE backup_stream_fixture (id INTEGER PRIMARY KEY, payload BLOB, note TEXT)');
        $insert = $pdo->prepare('INSERT INTO backup_stream_fixture (id, payload, note) VALUES (?, ?, ?)');
        for ($id = 1; $id <= 1005; $id++) {
            $insert->bindValue(1, $id, \PDO::PARAM_INT);
            $insert->bindValue(2, "\x00\xff".$id, \PDO::PARAM_LOB);
            $insert->bindValue(3, "row-{$id}'-quoted");
            $insert->execute();
        }

        $path = DbBackupAdminService::buildDump();
        $this->backupFiles[] = $path;
        $dump = (string) file_get_contents($path);
        $manifest = json_decode((string) file_get_contents($path.'.manifest.json'), true);

        $this->assertSame(1005, $manifest['tables']['backup_stream_fixture']['rows']);
        $this->assertSame(1005, $manifest['tables']['backup_stream_fixture']['expected_rows']);
        $this->assertStringContainsString("X'00ff31'", $dump);
        $this->assertStringContainsString("row-1005''-quoted", $dump);
        $this->assertGreaterThan(1, substr_count($dump, 'INSERT INTO "backup_stream_fixture"'));
    }

    public function test_dump_manifest_and_sql_header_report_omitted_views_and_triggers(): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->exec('CREATE TABLE backup_object_source (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE VIEW backup_object_view AS SELECT id FROM backup_object_source');
        $pdo->exec('CREATE TRIGGER backup_object_trigger AFTER INSERT ON backup_object_source BEGIN SELECT 1; END');

        $path = DbBackupAdminService::buildDump();
        $this->backupFiles[] = $path;
        touch($path.'.manifest.json', time() + 2);
        $dump = (string) file_get_contents($path);
        $manifest = json_decode((string) file_get_contents($path.'.manifest.json'), true);

        $this->assertContains('backup_object_view', $manifest['omitted_objects']['views']);
        $this->assertContains('backup_object_trigger', $manifest['omitted_objects']['triggers']);
        $this->assertStringContainsString('views=1; triggers=1', $dump);
        $this->assertStringContainsString('only base tables are included', $dump);
        $this->assertNotEmpty($manifest['warnings']);

        $latest = DbBackupAdminService::latestManifest();
        $this->assertContains('backup_object_view', $latest['omitted_objects']['views']);
        $this->postingAs()->get(route('admin.features.index'))
            ->assertOk()
            ->assertSee('backup_object_view');
    }

    public function test_backup_retention_keeps_only_the_three_newest_dumps(): void
    {
        $directory = DbBackupAdminService::directory();
        $created = [];
        for ($index = 0; $index < 4; $index++) {
            $path = $directory.'/database-retention-'.$index.'.sql';
            file_put_contents($path, 'fixture '.$index);
            touch($path, time() - (100 - $index));
            file_put_contents($path.'.manifest.json', '{}');
            $created[] = $path;
        }

        $path = DbBackupAdminService::buildDump();
        $this->backupFiles[] = $path;
        $remaining = glob($directory.'/database-*.sql') ?: [];
        $this->assertCount(3, $remaining);
        $this->assertFileDoesNotExist($created[0]);
        $this->assertFileDoesNotExist($created[0].'.manifest.json');
        $this->assertFileDoesNotExist($created[1]);
        $this->assertFileDoesNotExist($created[1].'.manifest.json');
        foreach ($created as $old) {
            @unlink($old);
            @unlink($old.'.manifest.json');
        }
    }

    public function test_backup_lock_prevents_nested_manual_runs_and_backoff_grows_to_six_hours(): void
    {
        $nested = null;
        $result = DbBackupAdminService::sendNow(function (array $payload) use (&$nested): bool {
            $nested = DbBackupAdminService::sendNow(static fn (): bool => true);

            return is_file($payload['path']);
        });

        $this->assertTrue($result['ok']);
        $this->assertTrue($nested['skipped']);
        $this->assertSame(900, DbBackupAdminService::backoffSeconds(['fail_count' => 1]));
        $this->assertSame(14400, DbBackupAdminService::backoffSeconds(['fail_count' => 5]));
        $this->assertSame(21600, DbBackupAdminService::backoffSeconds(['fail_count' => 20]));
        $this->backupFiles[] = $result['path'];
    }

    public function test_scheduled_backup_records_failure_backoff_and_resets_it_after_success(): void
    {
        DbBackupAdminService::save(['enabled' => true, 'frequency' => 'daily', 'time' => '03:00', 'weekday' => 1]);
        DB::table('panel_settings')->updateOrInsert(
            ['setting_key' => 'db_backup_last_sent_at'],
            ['setting_value' => now('Asia/Tehran')->subDays(2)->format('Y-m-d H:i:s')],
        );

        $failed = DbBackupAdminService::runDue(static fn (): bool => false);
        $this->assertFalse($failed['ok']);
        $this->assertSame(1, DbBackupAdminService::get()['fail_count']);
        $this->backupFiles[] = $failed['path'];

        $backoff = DbBackupAdminService::runDue(static fn (): bool => true);
        $this->assertTrue($backoff['skipped']);

        DB::table('panel_settings')->updateOrInsert(
            ['setting_key' => 'db_backup_last_attempt_at'],
            ['setting_value' => now('Asia/Tehran')->subHours(7)->format('Y-m-d H:i:s')],
        );
        $sent = DbBackupAdminService::runDue(function (array $payload): bool {
            $this->backupFiles[] = $payload['path'];

            return true;
        });

        $this->assertTrue($sent['ok']);
        $this->assertSame(0, DbBackupAdminService::get()['fail_count']);
        $this->assertNotSame('', DbBackupAdminService::get()['last_sent_at']);
    }

    public function test_files_backup_download_route_returns_private_no_store_archive(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension is unavailable.');
        }

        $response = $this->postingAs()
            ->post(route('admin.features.files-backup.download'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        foreach (glob(storage_path('app/backups/tmp/files-*.zip')) ?: [] as $temporaryArchive) {
            @unlink($temporaryArchive);
        }
    }

    public function test_the_backup_schedule_round_trips(): void
    {
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'db_backup_schedule',
                'bk_enabled' => '1',
                'bk_frequency' => 'weekly',
                'bk_time' => '04:30',
                'bk_weekday' => '5',
                'bk_target' => 'custom',
                'bk_custom_chat_id' => '12345',
            ])
            ->assertOk()
            // The message joins زمان and بندی with a ZWNJ; assert on the
            // tail both spellings share.
            ->assertSee('ارسال خودکار بکاپ ذخیره شد.');

        $backup = DbBackupAdminService::get();
        $this->assertTrue($backup['enabled']);
        $this->assertSame('weekly', $backup['frequency']);
        $this->assertSame('04:30', $backup['time']);
        $this->assertSame(5, (int) $backup['weekday']);
        $this->assertSame('custom', $backup['target']);
        $this->assertSame('12345', $backup['custom_chat_id']);
        $this->assertSame('12345', DbBackupAdminService::targetChatId());

        // A junk time falls back to the shipped default instead of storing
        // something the cron could never parse.
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'db_backup_schedule',
                'bk_time' => 'banana',
            ])
            ->assertOk();

        $this->assertSame('03:00', DbBackupAdminService::get()['time']);
    }

    public function test_features_permission_does_not_grant_database_backup_permission(): void
    {
        $admin = Admin::query()->create([
            'email' => 'features-only-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => AdminRole::Admin,
            'permissions' => json_encode(['dashboard', 'features']),
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.features.index'))
            ->assertOk()
            ->assertDontSee('db_backup_schedule', false)
            ->assertDontSee('db_backup_send_now', false)
            ->assertDontSee('ساخت و ارسال بکاپ الان');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.features.store'), [
                'form' => 'db_backup_schedule',
                'bk_enabled' => '1',
            ])
            ->assertForbidden();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.features.store'), ['form' => 'db_backup_send_now'])
            ->assertForbidden();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.features.files-backup.download'))
            ->assertForbidden();

        $this->actingAs($admin, 'admin')->post(route('admin.features.db-restore.analyze'))->assertForbidden();
        $this->actingAs($admin, 'admin')->post(route('admin.features.db-restore.apply'))->assertForbidden();
        $this->actingAs($admin, 'admin')->post(route('admin.features.files-restore.analyze'))->assertForbidden();
        $this->actingAs($admin, 'admin')->post(route('admin.features.files-restore.apply'))->assertForbidden();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.features.store'), ['form' => 'files_backup_send_now'])
            ->assertForbidden();

        $this->assertDatabaseMissing('panel_settings', ['setting_key' => 'db_backup_enabled', 'setting_value' => '1']);
    }

    public function test_primary_admin_can_analyze_a_backup_and_review_the_selected_table_catalog(): void
    {
        $admin = Admin::query()->create([
            'email' => 'primary-restore-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => AdminRole::Admin,
            'is_primary' => true,
            'permissions' => null,
        ]);
        $sql = "-- Connectix database backup\nDROP TABLE IF EXISTS `restore_preview_fixture`;\nCREATE TABLE `restore_preview_fixture` (`id` int);\n";

        $this->actingAs($admin, 'admin')
            ->post(route('admin.features.db-restore.analyze'), [
                'backup' => UploadedFile::fake()->createWithContent('connectix.sql', $sql),
            ])
            ->assertRedirect(route('admin.features.index'))
            ->assertSessionHas('db_restore_token');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.features.index'))
            ->assertOk()
            ->assertSee('connectix.sql')
            ->assertSee('restore_preview_fixture');
    }

    public function test_non_primary_admin_with_db_backup_permission_cannot_restore_database(): void
    {
        $admin = Admin::query()->create([
            'email' => 'backup-operator-'.uniqid().'@acme.test',
            'password' => 'secret-pass',
            'token' => 'panel-token-a',
            'chat_id' => '10',
            'role' => AdminRole::Admin,
            'is_primary' => false,
            'permissions' => json_encode(['dashboard', 'features', 'db_backup']),
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.features.db-restore.analyze'))
            ->assertForbidden();
        $this->actingAs($admin, 'admin')
            ->post(route('admin.features.files-restore.analyze'))
            ->assertForbidden();
    }

    public function test_extra_traffic_settings_are_saved_and_shown_with_recent_orders(): void
    {
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'extra_traffic',
                'xtra_enabled' => '1',
                'xtra_packs' => [
                    ['gb' => '5', 'price' => '25000'],
                    ['gb' => '10', 'price' => '40000'],
                ],
            ])
            ->assertOk()
            ->assertSee('تنظیمات حجم اضافه ذخیره شد.');

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'xtra_on', 'setting_value' => '1']);
        $this->assertSame([
            ['gb' => 5.0, 'price' => 25000],
            ['gb' => 10.0, 'price' => 40000],
        ], app(ExtraTrafficService::class)->packs());

        $this->postingAs(AdminRole::Editor)
            ->post(route('admin.features.store'), [
                'form' => 'extra_traffic',
                'xtra_enabled' => '0',
                'xtra_packs' => [],
            ])
            ->assertForbidden();

        $this->assertSame('1', DB::table('panel_settings')->where('setting_key', 'xtra_on')->value('setting_value'));
    }

    public function test_auto_renew_settings_are_saved_and_editor_cannot_change_them(): void
    {
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'auto_renew',
                'autorenew_enabled' => '1',
                'autorenew_lead_hours' => '36',
            ])
            ->assertOk()
            ->assertSee('تنظیمات تمدید خودکار ذخیره شد.');

        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'autorenew_on', 'setting_value' => '1']);
        $this->assertDatabaseHas('panel_settings', ['setting_key' => 'autorenew_lead_hours', 'setting_value' => '36']);
        $this->assertTrue(app(AutoRenewService::class)->available());
        $this->assertSame(36, app(AutoRenewService::class)->leadHours());

        $this->postingAs(AdminRole::Editor)
            ->post(route('admin.features.store'), [
                'form' => 'auto_renew',
                'autorenew_enabled' => '0',
                'autorenew_lead_hours' => '48',
            ])
            ->assertForbidden();

        $this->assertSame('1', DB::table('panel_settings')->where('setting_key', 'autorenew_on')->value('setting_value'));
    }

    public function test_post_config_and_glass_button_settings_are_saved_for_purchase_and_renewal_contexts(): void
    {
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'post_config',
                'post_enabled' => '1',
                'post_text' => 'سلام {name}؛ {username}',
                'post_on_buy' => '1',
                'post_on_renew' => '1',
                'post_on_test' => '0',
                'post_buttons' => [
                    [['text' => 'راهنما', 'url' => 'https://example.test/help', 'color' => 'success', 'icon' => '123456']],
                ],
            ])
            ->assertOk()
            ->assertSee('تنظیمات پیام پس از خرید ذخیره شد.');

        $settings = app(PostConfigService::class)->settings();
        $this->assertTrue($settings['enabled']);
        $this->assertTrue($settings['on_buy']);
        $this->assertTrue($settings['on_renew']);
        $this->assertFalse($settings['on_test']);
        $this->assertSame('https://example.test/help', $settings['buttons'][0][0]['url']);
    }

    public function test_ticket_button_settings_are_saved_and_editor_cannot_change_them(): void
    {
        $this->postingAs()
            ->post(route('admin.features.store'), [
                'form' => 'ticket_button',
                'ticket_button_enabled' => '1',
                'ticket_button_label' => '🎫 پشتیبانی',
            ])
            ->assertOk()
            ->assertSee('تنظیمات دکمه ارسال تیکت ذخیره شد.');

        $settings = app(TicketButtonService::class)->settings();
        $this->assertTrue($settings['enabled']);
        $this->assertSame('🎫 پشتیبانی', $settings['label']);

        $this->postingAs(AdminRole::Editor)
            ->post(route('admin.features.store'), [
                'form' => 'ticket_button',
                'ticket_button_enabled' => '0',
                'ticket_button_label' => 'Changed',
            ])
            ->assertForbidden();

        $this->assertSame('🎫 پشتیبانی', app(TicketButtonService::class)->settings()['label']);
    }

    // -----------------------------------------------------------------
    // Role gating
    // -----------------------------------------------------------------

    public function test_an_editor_can_read_the_page_but_not_mutate(): void
    {
        $this->postingAs(AdminRole::Editor)
            ->get(route('admin.features.index'))
            ->assertOk();

        $this->postingAs(AdminRole::Editor)
            ->post(route('admin.features.store'), [
                'form' => 'brand',
                'brand_name' => 'Hacked',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('panel_settings', ['setting_key' => 'brand_name']);
    }
}
