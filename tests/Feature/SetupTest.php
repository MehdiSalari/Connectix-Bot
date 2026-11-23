<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\SetupState;
use App\Models\Admin;
use App\Models\Client;
use App\Models\ConnectixOwner;
use App\Models\Panel;
use App\Services\Setup\ApplicationKey;
use App\Services\Setup\ImportProgress;
use App\Services\Setup\ImportSpawner;
use App\Services\Setup\InstallationService;
use App\Services\Setup\SetupStateStore;
use App\Services\Setup\SetupUnlockService;
use App\Support\EnvWriter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The installation wizard: the Laravel replacement for legacy `setup/index.php`,
 * `setup/setup.php` and `setup/setup_progress.php`.
 *
 * The scenario names come from the specification's own list - fresh install,
 * missing or invalid configuration, an existing database, a failed step, a retry,
 * and access after installation - because those are the cases that decide whether
 * a deployment can recover without a developer.
 *
 * The first-run guard is off for the rest of the suite (see phpunit.xml) and
 * switched on per test here, so these tests never have to guess whether the
 * application they are exercising is "installed".
 *
 * DatabaseMigrations rather than RefreshDatabase: the whole point of these tests
 * is that the installer creates the schema, and a wrapping transaction makes
 * SQLite refuse the DDL the migrations need.
 */
class SetupTest extends TestCase
{
    use DatabaseMigrations;

    private string $stateFile;

    private string $envFile;

    private string $keyFile;

    private string $envBackupDirectory;

    private string $databaseBackupDirectory;

    private string $unlockFile;

    /**
     * The sqlite file this test class runs against. A real file rather than the
     * suite's `:memory:` default, because the database step is allowed to change
     * the connection and purge it: on an in memory database that hands the next
     * statement an empty one and the schema disappears mid-test. DatabaseMigrations
     * runs `migrate:fresh` for every test, so one file is enough for isolation.
     */
    private static string $databaseFile;

    /**
     * The environment before this test, so a step that calls EnvWriter::apply()
     * cannot leak a database path or a token into the next test's application.
     *
     * @var array<string, string|false>
     */
    private array $environment = [];

    /**
     * The connection settings before this test, so a step that pointed the
     * application at a new database does not leave the harness pointing at it too.
     *
     * @var array<string, mixed>
     */
    private array $databaseConfig = [];

    public static function setUpBeforeClass(): void
    {
        // A stable filename let concurrent PHPUnit workers corrupt each other's
        // installer database. Keep each PHP process/run on its own SQLite file.
        self::$databaseFile = self::scratchPath('setup-suite-'.getmypid().'-'.bin2hex(random_bytes(6)).'.sqlite');
    }

    public static function tearDownAfterClass(): void
    {
        // Windows keeps the file locked while the last connection is closing, so
        // this is best effort: the directory is a scratch one and is gitignored.
        foreach ([self::$databaseFile, self::$databaseFile.'-journal', self::$databaseFile.'-wal', self::$databaseFile.'-shm'] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    protected function setUp(): void
    {
        // Captured before the application exists, so the suite's own default is
        // what gets restored rather than this class's file.
        $this->environment = ['DB_DATABASE' => getenv('DB_DATABASE')];

        if (! is_file(self::$databaseFile)) {
            touch(self::$databaseFile);
        }

        // Set before the application boots, so config/database.php reads it.
        putenv('DB_DATABASE='.self::$databaseFile);
        $_ENV['DB_DATABASE'] = self::$databaseFile;
        $_SERVER['DB_DATABASE'] = self::$databaseFile;

        parent::setUp();

        Cache::flush();

        $this->stateFile = storage_path('framework/testing/'.uniqid('setup', true).'.json');
        $this->envFile = storage_path('framework/testing/'.uniqid('setup', true).'.env');
        $this->keyFile = storage_path('framework/testing/'.uniqid('setup', true).'.key');
        $this->envBackupDirectory = storage_path('framework/testing/'.uniqid('setup-env-backups', true));
        $this->databaseBackupDirectory = storage_path('framework/testing/'.uniqid('setup-db-backups', true));
        $this->unlockFile = storage_path('framework/testing/'.uniqid('setup-unlock', true).'.json');

        foreach (array_keys((array) config('setup.config_map')) as $key) {
            if ($key !== 'DB_DATABASE') {
                $this->environment[$key] = getenv((string) $key);
            }
        }

        $this->databaseConfig = config('database');

        config([
            'setup.enforce' => true,
            'setup.state_file' => $this->stateFile,
            'setup.env_file' => $this->envFile,
            'connectix_bot.app_name' => null,
            'connectix_bot.telegram.token' => null,
            'connectix_bot.telegram.webhook_secret' => null,
            'connectix_bot.telegram.webhook_url' => null,
            'connectix_bot.connectix.token' => null,
            'connectix_bot.admin_ids' => [],
            'setup.key_file' => $this->keyFile,
            'setup.env_backup_directory' => $this->envBackupDirectory,
            'setup.database_backup_directory' => $this->databaseBackupDirectory,
            'setup.unlock_file' => $this->unlockFile,
        ]);
    }

    protected function tearDown(): void
    {
        // The account pool migration deliberately refuses to roll back while
        // administrator-managed seller rows or owner mappings remain. These
        // rows are test fixtures in this isolated installer database only.
        if (Schema::hasTable('connectix_owner')) {
            ConnectixOwner::query()->delete();
        }

        if (Schema::hasTable('panels')) {
            Panel::query()->where('type', 'connectix')->delete();
        }

        // The database step points the application at a different database, and
        // the harness is put back before parent::tearDown(): the DatabaseMigrations
        // trait rolls the schema back there, and it must not roll back a database
        // the wizard just created instead of the test one.
        if (config('database') !== $this->databaseConfig) {
            config(['database' => $this->databaseConfig]);
            DB::purge();
        }

        parent::tearDown();

        foreach ($this->environment as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);

                continue;
            }

            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        foreach ([$this->stateFile, $this->envFile, $this->keyFile, $this->unlockFile] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        foreach ([$this->envBackupDirectory, $this->databaseBackupDirectory] as $directory) {
            if (is_dir($directory)) {
                File::deleteDirectory($directory);
            }
        }
    }

    /**
     * A path under storage/framework/testing that can be built before the
     * application exists, since the database has to be pointed at a real file
     * before config/database.php is read.
     */
    private static function scratchPath(string $name): string
    {
        $directory = dirname(__DIR__, 2).'/storage/framework/testing';

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        return $directory.'/'.$name;
    }

    // -----------------------------------------------------------------
    // First run detection
    // -----------------------------------------------------------------

    #[Test]
    public function a_fresh_application_is_sent_to_the_installer(): void
    {
        // No tables at all: this is a deployment where nothing has been run yet.
        foreach (config('setup.tables') as $table) {
            Schema::dropIfExists($table);
        }

        $this->assertFalse(app(InstallationService::class)->isInstalled());

        $this->get('/')->assertRedirect('/setup');

        // The environment is healthy here, so the wizard lands on the first step
        // that still has work to do rather than on the environment report.
        $this->get('/setup')->assertRedirect('/setup/migrations');
    }

    #[Test]
    public function the_installer_and_the_health_check_answer_before_anything_is_configured(): void
    {
        foreach (config('setup.tables') as $table) {
            Schema::dropIfExists($table);
        }

        $this->get('/setup/requirements')->assertOk()->assertSee('افزونه‌های PHP');
        $this->get('/up')->assertOk();
    }

    #[Test]
    public function a_machine_endpoint_answers_json_instead_of_a_redirect(): void
    {
        foreach (config('setup.tables') as $table) {
            Schema::dropIfExists($table);
        }

        $response = $this->postJson('/bank/sms', ['message' => 'hello']);

        $response->assertStatus(503)
            ->assertJsonPath('setup_url', route('setup.index'));
    }

    #[Test]
    public function a_configured_application_serves_its_normal_routes(): void
    {
        $this->configureApplication();

        $this->get('/')->assertRedirect(route('admin.dashboard'));
        $this->assertTrue(app(InstallationService::class)->isInstalled());
    }

    // -----------------------------------------------------------------
    // The state abstraction
    // -----------------------------------------------------------------

    #[Test]
    public function the_state_comes_from_live_checks_and_not_from_the_state_file(): void
    {
        $service = app(InstallationService::class);

        $this->assertSame(SetupState::NotInstalled, $service->state());

        app(SetupStateStore::class)->markCompleted();

        // The marker alone must not make an unconfigured application look
        // installed: a deleted or forged state file cannot unlock the runtime.
        $this->assertSame(SetupState::NotInstalled, $service->state());
        $this->assertFalse($service->isInstalled());

        $this->configureApplication();

        $this->assertSame(SetupState::Configured, $service->state());
    }

    #[Test]
    public function a_missing_admin_means_the_application_is_not_installed(): void
    {
        $this->configureApplication();

        Admin::query()->delete();

        $service = app(InstallationService::class);

        $this->assertFalse($service->isInstalled());
        $this->assertContains('admin.account', $service->failures());
    }

    #[Test]
    public function the_environment_file_alone_does_not_install_the_application(): void
    {
        // A hand-configured deployment: every secret is present in .env but no
        // admin exists yet. This is the state between writing credentials and
        // creating the first admin, and it must still be "not installed".
        (new EnvWriter)->set([
            'TELEGRAM_BOT_TOKEN' => '123456:token',
            'TELEGRAM_WEBHOOK_URL' => 'https://example.com/telegram/webhook',
            'TELEGRAM_WEBHOOK_SECRET' => str_repeat('a', 64),
            'CONNECTIX_PANEL_TOKEN' => 'panel-token',
        ])->apply();

        $this->assertContains('admin.account', app(InstallationService::class)->failures());
    }

    // -----------------------------------------------------------------
    // Steps
    // -----------------------------------------------------------------

    #[Test]
    public function the_database_step_rejects_a_connection_it_cannot_make(): void
    {
        // SQLite with a path inside a directory that does not exist.
        config(['database.default' => 'sqlite']);

        $this->post('/setup/database', [
            'name' => storage_path('framework/testing/missing-dir-'.uniqid().'/db.sqlite'),
        ])->assertSessionHasErrors('database');

        $this->assertFileDoesNotExist($this->envFile);
    }

    #[Test]
    public function the_database_step_stores_the_connection(): void
    {
        $database = storage_path('framework/testing/setup-'.uniqid().'.sqlite');
        touch($database);

        config(['database.default' => 'sqlite']);

        $this->post('/setup/database', ['name' => $database])
            ->assertRedirect('/setup/migrations');

        $this->assertSame($database, config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertStringContainsString('DB_CONNECTION="sqlite"', (string) file_get_contents($this->envFile));

        // The wizard connects to what it just saved, so the schema step of the
        // next request has to see this database and not the one from .env.
        $this->assertSame($database, DB::connection()->getDatabaseName());
    }

    #[Test]
    public function a_missing_encryption_key_is_created_before_the_wizard_is_reachable(): void
    {
        // A release that was unpacked without an APP_KEY still has to render the
        // installer: EncryptCookies and the session refuse to boot without one.
        config(['app.key' => '']);

        $key = (new ApplicationKey)->ensure() ?? $this->fail('No key was generated.');

        $this->assertStringStartsWith('base64:', $key);
        $this->assertSame($key, config('app.key'));
        $this->assertSame($key, (new EnvWriter)->get('APP_KEY'));

        // Stable across requests, or the wizard's session dies after each click.
        $this->assertNull((new ApplicationKey)->ensure());
        $this->assertSame($key, config('app.key'));
    }

    #[Test]
    public function the_migration_step_creates_a_fresh_schema(): void
    {
        // Nothing has ever been migrated on this database: the state a first
        // install starts from, and the one the legacy installer handled with
        // CREATE TABLE IF NOT EXISTS. Every table, not just the ones the checks
        // know about - a deployment can carry extra tables from a previous life.
        Schema::dropAllTables();

        $this->post('/setup/migrations')->assertRedirect('/setup/connectix');

        foreach (config('setup.tables') as $table) {
            $this->assertTrue(Schema::hasTable($table), $table.' was not created.');
        }
        $this->assertSame([], app(InstallationService::class)->pendingMigrations());
    }

    #[Test]
    public function the_migration_step_never_removes_existing_data(): void
    {
        // An upgrade in place: the schema is already there and populated. The
        // migrations have to be a no-op, never a rebuild.
        DB::table('users')->insert(['chat_id' => 'keep-me', 'created_at' => now()]);

        $this->post('/setup/migrations')->assertRedirect('/setup/connectix');

        $this->assertSame(1, DB::table('users')->where('chat_id', 'keep-me')->count());
        $backup = (string) session('backup');
        $this->assertNotSame('', $backup);
        $this->assertFileExists($this->databaseBackupDirectory.'/'.$backup);
        $this->assertFileExists($this->databaseBackupDirectory.'/'.$backup.'.manifest.json');
        $this->assertStringContainsString("'keep-me'", (string) file_get_contents($this->databaseBackupDirectory.'/'.$backup));

        // Re-running the wizard is a no-op for schema/data and must not duplicate
        // already recorded migrations or erase the row again.
        $this->post('/setup/migrations')->assertRedirect('/setup/connectix');
        $this->assertSame(1, DB::table('users')->where('chat_id', 'keep-me')->count());
        $this->assertSame([], app(InstallationService::class)->pendingMigrations());
    }

    #[Test]
    public function create_table_migrations_can_resume_after_a_partial_schema_write(): void
    {
        $recoveryCases = [
            '0001_01_01_000001_create_cache_table.php' => 'cache_locks',
            '0001_01_01_000002_create_jobs_table.php' => 'failed_jobs',
            '2026_01_01_000003_create_panel_settings_table.php' => 'panel_settings',
            '2026_10_13_000001_create_reseller_tables.php' => 'reseller_commissions',
            '2026_10_13_000004_create_gateway_crypto_tables.php' => 'crypto_hashes',
            '2026_10_13_000005_create_loyalty_panel_tables.php' => 'loyalty_codes',
            '2026_10_13_000006_create_notification_lifecycle_tables.php' => 'coupon_restrictions',
            '2026_11_22_000004_create_sms_payment_dedupes_table.php' => 'sms_payment_dedupes',
        ];

        foreach ($recoveryCases as $file => $missingTable) {
            Schema::dropIfExists($missingTable);
            $migration = require database_path('migrations/'.$file);
            $migration->up();
            $this->assertTrue(Schema::hasTable($missingTable), $file.' did not recreate '.$missingTable.'.');
        }
    }

    #[Test]
    public function the_connectix_step_accepts_a_direct_v8_token_and_stores_it(): void
    {
        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/seller/balance' => Http::response(['balance' => 50000], 200),
        ]);

        $this->post('/setup/connectix', [
            'token' => 'panel-token',
        ])->assertRedirect('/setup/telegram');

        $this->assertSame('panel-token', config('connectix_bot.connectix.token'));
        $this->assertStringContainsString('CONNECTIX_PANEL_TOKEN="panel-token"', (string) file_get_contents($this->envFile));
    }

    #[Test]
    public function an_invalid_v8_seller_api_token_is_not_stored(): void
    {
        Http::fake([
            'https://seller-api.connectix.vip/externel/v1/seller/balance' => Http::response(['message' => 'unauthorized'], 401),
        ]);

        $this->post('/setup/connectix', [
            'token' => 'invalid-token',
        ])->assertSessionHasErrors('connectix');

        $this->assertNull(config('connectix_bot.connectix.token'));
    }

    #[Test]
    public function an_invalid_telegram_token_does_not_complete_the_setup(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response([
                'ok' => false,
                'description' => 'Unauthorized',
            ], 401),
        ]);

        $this->post('/setup/telegram', ['token' => '123456:not-a-real-token'])
            ->assertSessionHasErrors('telegram');

        $this->assertNull(config('connectix_bot.telegram.token'));
    }

    #[Test]
    public function a_valid_telegram_token_stores_the_token_a_secret_and_the_webhook_url(): void
    {
        $this->fakeTelegram();

        $this->post('/setup/telegram', [
            'token' => '123456:valid-telegram-token',
            'webhook_url' => 'https://example.com/telegram/webhook',
        ])->assertRedirect('/setup/webhook');

        $this->assertSame('123456:valid-telegram-token', config('connectix_bot.telegram.token'));
        $this->assertSame('https://example.com/telegram/webhook', config('connectix_bot.telegram.webhook_url'));
        $this->assertSame(64, strlen((string) config('connectix_bot.telegram.webhook_secret')));
    }

    #[Test]
    public function an_existing_webhook_secret_is_kept(): void
    {
        config(['connectix_bot.telegram.webhook_secret' => str_repeat('b', 64)]);
        $this->fakeTelegram();

        $this->post('/setup/telegram', ['token' => '123456:valid-telegram-token']);

        $this->assertSame(str_repeat('b', 64), config('connectix_bot.telegram.webhook_secret'));
    }

    #[Test]
    public function the_webhook_step_registers_the_url_and_reports_the_status(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();
        $this->fakeTelegram();

        $this->post('/setup/webhook', ['action' => 'register'])
            ->assertRedirect('/setup/admin')
            ->assertSessionHas('status');

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'setWebhook')
                && $request['url'] === 'https://example.com/telegram/webhook';
        });
    }

    #[Test]
    public function a_mismatched_webhook_url_is_reported_instead_of_being_silently_accepted(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();
        Http::fake([
            'https://api.telegram.org/*/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => ['url' => 'https://elsewhere.example/bot.php', 'status' => 'registered'],
            ], 200),
        ]);

        $this->post('/setup/webhook', ['action' => 'check'])
            ->assertSessionHasErrors('webhook');
    }

    #[Test]
    public function the_admin_step_creates_the_first_admin_with_a_hashed_password(): void
    {
        $this->configureApplication(withoutAdmin: true);

        $adminResponse = $this->post('/setup/admin', [
            'email' => 'owner@example.com',
            'password' => 'a-strong-password',
            'password_confirmation' => 'a-strong-password',
            'chat_id' => '123456789',
            'role' => 'admin',
        ])->assertRedirect('/setup/bot-config');

        $unlockCookie = $adminResponse->getCookie(SetupUnlockService::COOKIE);
        $this->assertNotNull($unlockCookie, 'fresh setup must issue a browser-bound continuation cookie');
        $unlockRecord = json_decode((string) file_get_contents($this->unlockFile), true);
        $this->assertSame('fresh', $unlockRecord['mode'] ?? null);
        $this->assertSame(hash('sha256', $unlockCookie->getValue()), $unlockRecord['hash'] ?? null);
        $this->withCookie(SetupUnlockService::COOKIE, $unlockCookie->getValue())
            ->withHeader('Origin', (string) config('app.url'));

        $admin = Admin::query()->where('email', 'owner@example.com')->firstOrFail();

        $this->assertNotSame('a-strong-password', $admin->password);
        $this->assertTrue(password_verify('a-strong-password', $admin->password));
        $this->assertSame('123456789', $admin->chat_id);
        $this->assertSame(AdminRole::Admin, $admin->role);
        $this->assertTrue((bool) $admin->is_primary);
        $this->assertSame(['123456789'], config('connectix_bot.admin_ids'));
    }

    #[Test]
    public function the_admin_step_signs_the_operator_in_so_the_rest_of_the_wizard_stays_open(): void
    {
        // The very request that creates the first admin is what makes the
        // application count as installed, and an installed installer answers
        // 404 to anyone who is not signed in as an admin. Without this, the
        // step immediately after the admin form - /setup/bot-config - was a
        // 404 for the person who had just installed the product.
        $this->configureApplication(withoutAdmin: true);
        Http::fake();

        $response = $this->post('/setup/admin', [
            'email' => 'owner@example.com',
            'password' => 'a-strong-password',
            'password_confirmation' => 'a-strong-password',
            'chat_id' => '123456789',
            'role' => 'admin',
        ])->assertRedirect('/setup/bot-config');

        $unlockCookie = $response->getCookie(SetupUnlockService::COOKIE);
        $this->assertNotNull($unlockCookie, 'the first admin step must preserve the v8 browser unlock cookie');
        $unlockRecord = json_decode((string) file_get_contents($this->unlockFile), true);
        $this->assertSame(hash('sha256', $unlockCookie->getValue()), $unlockRecord['hash'] ?? null);
        $this->withCookie(SetupUnlockService::COOKIE, $unlockCookie->getValue());

        $this->assertTrue(app(InstallationService::class)->isInstalled());

        $admin = Admin::query()->where('email', 'owner@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->assertTrue((bool) $admin->is_primary);

        $this->get('/setup/bot-config')->assertOk();
        $this->get('/setup/import')->assertOk();
    }

    #[Test]
    public function re_running_the_admin_step_updates_only_the_typed_account(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();
        $other = Admin::query()->create([
            'email' => 'editor@example.com',
            'password' => 'editor-password',
            'token' => 'token',
            'chat_id' => '1',
            'role' => AdminRole::Editor->value,
        ]);

        $this->post('/setup/admin', [
            'email' => 'owner@example.com',
            'password' => 'rotated-password',
            'password_confirmation' => 'rotated-password',
        ])->assertRedirect('/setup/bot-config');

        $this->assertTrue(
            password_verify('rotated-password', Admin::query()->where('email', 'owner@example.com')->value('password'))
        );
        $this->assertTrue(password_verify('editor-password', $other->fresh()->password));
    }

    #[Test]
    public function the_bot_configuration_step_uses_local_values_without_remote_panel_fetch(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();

        $this->post('/setup/bot-config', [
            'action' => 'save',
            'app_name' => 'My Own Brand',
            'active' => '1',
        ])->assertRedirect('/setup/import');

        $this->assertSame('My Own Brand', config('connectix_bot.app_name'));
        $this->assertSame('My Own Brand', DB::table('panel_settings')->where('setting_key', 'app_name')->value('setting_value'));
        Http::assertNothingSent();
    }

    #[Test]
    public function the_import_step_runs_in_dry_run_mode_until_it_is_confirmed(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();

        $this->post('/setup/import', ['action' => 'legacy'])
            ->assertRedirect('/setup/import')
            ->assertSessionHas('status');

        $this->assertSame(0, DB::table('users')->count());
    }

    // -----------------------------------------------------------------
    // Completion
    // -----------------------------------------------------------------

    #[Test]
    public function a_seller_api_outage_does_not_block_a_local_installation(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();
        $this->fakeTelegram();

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'bot']], 200),
            'https://seller-api.connectix.vip/externel/v1/seller/balance' => Http::response(['message' => 'nope'], 403),
        ]);

        $this->post('/setup/complete')
            ->assertRedirect('/setup/done');

        $this->assertSame(SetupState::Configured, app(SetupStateStore::class)->state());
    }

    #[Test]
    public function a_fully_validated_installation_is_marked_complete(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();

        Http::fake([
            'https://api.telegram.org/*/getMe' => Http::response([
                'ok' => true,
                'result' => ['username' => 'acme_bot'],
            ], 200),
            'https://api.telegram.org/*/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => [
                    'url' => 'https://example.com/telegram/webhook',
                    'status' => 'registered',
                ],
            ], 200),
            'https://seller-api.connectix.vip/externel/v1/seller/balance' => Http::response([
                'balance' => 1000,
            ], 200),
        ]);

        $this->post('/setup/complete')->assertRedirect('/setup/done');

        $this->assertSame(SetupState::Configured, app(SetupStateStore::class)->state());
        $this->assertIsString(app(SetupStateStore::class)->completedAt());

        // The operator who installed it is not signed in to the panel yet, so the
        // closing report has to be reachable for them - and only for them.
        $this->get('/setup/done')->assertOk();
    }

    #[Test]
    public function the_closing_report_is_not_open_to_anyone_else(): void
    {
        $this->configureApplication();

        $this->get('/setup/done')->assertNotFound();
    }

    // -----------------------------------------------------------------
    // Access after installation
    // -----------------------------------------------------------------

    #[Test]
    public function the_installer_is_closed_to_anonymous_visitors_once_installed(): void
    {
        $this->configureApplication();

        $this->get('/setup')->assertNotFound();
        $this->get('/setup/requirements')->assertNotFound();
        $this->post('/setup/reset', ['confirm' => '1'])->assertNotFound();
    }

    #[Test]
    public function the_installer_is_closed_to_a_signed_in_editor(): void
    {
        $this->configureApplication();

        $editor = Admin::query()->where('email', 'owner@example.com')->firstOrFail();
        $editor->update(['role' => AdminRole::Editor]);

        $this->actingAs($editor, 'admin')->get('/setup')->assertNotFound();
    }

    #[Test]
    public function the_installer_is_closed_to_a_non_primary_administrator(): void
    {
        $this->configureApplication();
        $secondary = Admin::query()->create([
            'email' => 'secondary@example.com',
            'password' => 'secondary-password',
            'token' => 'token',
            'chat_id' => '2',
            'role' => AdminRole::Admin->value,
            'is_primary' => false,
        ]);

        $this->actingAs($secondary, 'admin')->get('/setup')->assertNotFound();
    }

    #[Test]
    public function the_primary_admin_can_unlock_the_installer_for_this_browser_only(): void
    {
        $this->configureApplication();
        $admin = Admin::query()->where('email', 'owner@example.com')->firstOrFail();

        $response = $this->actingAs($admin, 'admin')->post(route('admin.features.store'), ['form' => 'setup_unlock']);
        $response->assertRedirect(route('setup.index'));
        $cookie = $response->getCookie(SetupUnlockService::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));

        $this->withCookie(SetupUnlockService::COOKIE, $cookie->getValue())
            ->withHeader('Origin', (string) config('app.url'))
            ->get(route('setup.index'))
            ->assertRedirect();
    }

    #[Test]
    public function a_non_primary_admin_cannot_issue_a_setup_unlock(): void
    {
        $this->configureApplication();
        $secondary = Admin::query()->create([
            'email' => 'secondary-unlock@example.com',
            'password' => 'secondary-password',
            'token' => 'token',
            'chat_id' => '3',
            'role' => AdminRole::Admin->value,
            'is_primary' => false,
        ]);

        $this->actingAs($secondary, 'admin')
            ->post(route('admin.features.store'), ['form' => 'setup_unlock'])
            ->assertForbidden();
        $this->assertFileDoesNotExist($this->unlockFile);
    }

    #[Test]
    public function installed_setup_post_requires_a_same_origin_request(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();

        $this->withHeader('Origin', 'https://attacker.example')
            ->post('/setup/reset', ['confirm' => '1'])
            ->assertNotFound();
    }

    #[Test]
    public function an_administrator_can_re_open_the_installer(): void
    {
        $this->configureApplication();

        $admin = Admin::query()->where('email', 'owner@example.com')->firstOrFail();

        $this->actingAsOwner();
        $this->get('/setup')->assertRedirect('/setup/complete');
        $this->get('/setup/complete')->assertOk();
    }

    #[Test]
    public function re_running_setup_removes_the_state_file_and_nothing_else(): void
    {
        $this->configureApplication();

        $admin = Admin::query()->where('email', 'owner@example.com')->firstOrFail();
        DB::table('users')->insert(['chat_id' => 'keep-me']);

        $this->actingAsOwner();
        $this->post('/setup/reset', ['confirm' => '1'])
            ->assertRedirect('/setup');

        $this->assertFileDoesNotExist($this->stateFile);
        $this->assertSame(1, DB::table('users')->where('chat_id', 'keep-me')->count());
        $this->assertSame(1, Admin::query()->where('email', 'owner@example.com')->count());
    }

    #[Test]
    public function a_reset_without_confirmation_does_nothing(): void
    {
        $this->configureApplication();

        $admin = Admin::query()->where('email', 'owner@example.com')->firstOrFail();
        app(SetupStateStore::class)->markCompleted();

        $this->actingAsOwner();
        $this->post('/setup/reset')
            ->assertSessionHasErrors('reset');

        $this->assertFileExists($this->stateFile);
    }

    // -----------------------------------------------------------------
    // Existing installations
    // -----------------------------------------------------------------

    #[Test]
    public function an_existing_database_is_recognised_instead_of_being_reinstalled(): void
    {
        // Data from a previous install, no wizard state file, no bot secrets: the
        // legacy case of pointing the new code at a live database.
        $this->configureApplication(withoutBotToken: true);

        $this->assertFileDoesNotExist($this->stateFile);

        $service = app(InstallationService::class);

        // No telegram token, so still not installed, but the schema and admin
        // checks pass: the wizard knows there is nothing to create.
        $failures = $service->failures();

        $this->assertNotContains('database.schema', $failures);
        $this->assertNotContains('admin.account', $failures);
        $this->assertContains('telegram.token', $failures);
    }

    #[Test]
    public function the_environment_writer_never_loses_a_credential_with_punctuation(): void
    {
        $writer = new EnvWriter;

        $password = 'p@ss word#with"quotes\\and$dollar';

        $writer->set(['DB_PASSWORD' => $password])->apply();

        // The round trip is what matters: a password containing a space, a hash,
        // a quote, a backslash or a dollar must come back byte for byte, or the
        // application would come up on a different password than the operator
        // typed and every login would fail.
        $this->assertSame($password, $writer->get('DB_PASSWORD'));
        $this->assertStringContainsString('DB_PASSWORD="', (string) file_get_contents($this->envFile));
    }

    #[Test]
    public function the_environment_writer_refuses_a_key_that_is_not_an_env_name(): void
    {
        $this->expectException(\RuntimeException::class);

        (new EnvWriter)->set(['BAD KEY' => 'value']);
    }

    #[Test]
    public function panel_import_reads_every_page_and_reports_live_percent(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();

        // 12 pages of 20 = 240 clients: far beyond the 5-page cap the wizard
        // used to stop at, which silently left most of the panel unimported.
        Http::fake(function ($request) {
            $url = $request->url();
            $qs = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);

            if (str_contains($url, '/clients/show')) {
                $id = (int) ($qs['id'] ?? 0);

                return Http::response([
                    'client' => [
                        'id' => $id,
                        'chat_id' => $id + 40000,
                        'username' => 'user'.($id - 1000),
                        'password' => 'secret',
                        'user_id' => $id,
                        'count_of_devices' => 0,
                        'created_at' => '2026-01-01 00:00:00',
                    ],
                ], 200);
            }

            if (str_contains($url, '/clients')) {
                $page = max(1, (int) ($qs['page'] ?? 1));
                $rows = [];

                if ($page <= 12) {
                    for ($i = 0; $i < 20; $i++) {
                        $id = 1000 + ($page - 1) * 20 + $i;
                        $rows[] = [
                            'id' => $id,
                            'chat_id' => $id + 40000,
                            'username' => 'user'.($id - 1000),
                            'password' => 'secret',
                            'user_id' => $id,
                            'count_of_devices' => 0,
                            'created_at' => '2026-01-01 00:00:00',
                        ];
                    }
                }

                return Http::response([
                    'clients' => [
                        'data' => $rows,
                        'current_page' => $page,
                        'last_page' => 12,
                        'total' => 240,
                        'next_page_url' => $page < 12
                            ? 'https://seller-api.connectix.vip/externel/v1/clients?page='.($page + 1)
                            : null,
                    ],
                ], 200);
            }

            // The wallet list: an empty "data" list ends its pagination loop.
            return Http::response(['data' => []], 200);
        });

        $this->actingAsOwner();
        $response = $this->post('/setup/import', ['action' => 'panel']);
        $response->assertRedirect('/setup/import');
        $unlockCookie = $response->getCookie(SetupUnlockService::COOKIE);
        if ($unlockCookie !== null) {
            $this->withCookie(SetupUnlockService::COOKIE, $unlockCookie->getValue());
        }

        $this->assertSame(240, Client::count(), 'every page of the panel must be imported, not just the first 5');

        $progress = ImportProgress::read();
        $this->assertSame('panel', $progress['action']);
        $this->assertFalse($progress['failed']);
        $this->assertTrue($progress['done']);
        $this->assertSame(100, $progress['percent']);
        $this->assertSame(240, $progress['processed']);
        $this->assertSame(240, $progress['total']);

        // The endpoint the import step polls while that POST is still running.
        $this->get('/setup/import/progress')
            ->assertOk()
            ->assertJsonPath('action', 'panel')
            ->assertJsonPath('done', true)
            ->assertJsonPath('percent', 100);
    }

    #[Test]
    public function panel_import_report_survives_the_progress_polls(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();

        // One page is enough: this test is about the flash, not pagination.
        Http::fake(function ($request) {
            $url = $request->url();
            $qs = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);

            if (str_contains($url, '/clients/show')) {
                $id = (int) ($qs['id'] ?? 0);

                return Http::response([
                    'client' => [
                        'id' => $id,
                        'chat_id' => $id + 40000,
                        'username' => 'user'.$id,
                        'password' => 'secret',
                        'user_id' => $id,
                        'count_of_devices' => 0,
                        'created_at' => '2026-01-01 00:00:00',
                    ],
                ], 200);
            }

            if (str_contains($url, '/clients')) {
                return Http::response([
                    'clients' => [
                        'data' => [
                            [
                                'id' => 1001,
                                'chat_id' => 41001,
                                'username' => 'user1001',
                                'password' => 'secret',
                                'user_id' => 1001,
                                'count_of_devices' => 0,
                                'created_at' => '2026-01-01 00:00:00',
                            ],
                        ],
                        'current_page' => 1,
                        'last_page' => 1,
                        'total' => 1,
                        'next_page_url' => null,
                    ],
                ], 200);
            }

            return Http::response(['data' => []], 200);
        });

        $this->post('/setup/import', ['action' => 'panel'])
            ->assertRedirect('/setup/import');

        // The page polls this every 700ms. The polls run while the POST's
        // flash (`report`) is still fresh: if the endpoint shared the session
        // it would age the flash away and the redirecting GET would render
        // the page WITHOUT the import report. Regression: report lost to a poll.
        $this->get('/setup/import/progress')
            ->assertOk()
            ->assertJsonPath('done', true);

        $this->get('/setup/import')
            ->assertOk()
            ->assertSee('گزارش انتقال');
    }

    #[Test]
    public function background_import_dispatches_a_child_process_instead_of_blocking_the_server(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();
        config(['setup.import_driver' => 'process']);

        $spawner = new class extends ImportSpawner
        {
            /** @var array<int, array{action: string, payload: array<string, mixed>}> */
            public array $dispatched = [];

            public function dispatch(string $action, array $payload): bool
            {
                $this->dispatched[] = ['action' => $action, 'payload' => $payload];

                return true;
            }
        };
        $this->app->instance(ImportSpawner::class, $spawner);

        // No Http::fake and no import work in this process: a dispatched run
        // does all its HTTP in the child, which is the point of the driver.
        $response = $this->post('/setup/import', ['action' => 'panel']);
        $response->assertRedirect('/setup/import');
        $unlockCookie = $response->getCookie(SetupUnlockService::COOKIE);
        if ($unlockCookie !== null) {
            $this->withCookie(SetupUnlockService::COOKIE, $unlockCookie->getValue());
        }

        $this->assertCount(1, $spawner->dispatched, 'the wizard must spawn exactly one child');
        $this->assertSame('panel', $spawner->dispatched[0]['action']);
        $this->assertArrayHasKey('inputs', $spawner->dispatched[0]['payload']);

        // The redirecting page load must see an active run at once, or the
        // tab would paint nothing until the child's first write landed.
        $progress = ImportProgress::read();
        $this->assertTrue($progress['active'], 'dispatch must mark the run active before spawning');

        $this->withCredentials()->getJson('/setup/import/progress')
            ->assertOk()
            ->assertJsonPath('active', true)
            ->assertJsonPath('action', 'panel');

        // Leave no active state behind for whatever runs next.
        ImportProgress::finish('test cleanup');
    }

    #[Test]
    public function a_spawn_failure_fails_the_run_visibly_instead_of_hanging_the_button(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();
        ImportProgress::finish('test reset');
        config(['setup.import_driver' => 'process']);

        $spawner = new class extends ImportSpawner
        {
            public function dispatch(string $action, array $payload): bool
            {
                return false;
            }
        };
        $this->app->instance(ImportSpawner::class, $spawner);

        $this->post('/setup/import', ['action' => 'panel'])
            ->assertRedirect('/setup/import')
            ->assertSessionHasErrors('import');

        $progress = ImportProgress::read();
        $this->assertTrue($progress['failed'], 'a failed spawn must fail the visible run');
        $this->assertFalse($progress['active']);
    }

    #[Test]
    public function setup_import_command_consumes_the_payload_and_files_the_report(): void
    {
        $this->configureApplication();

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, '/clients/show')) {
                $qs = [];
                parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);
                $id = (int) ($qs['id'] ?? 0);

                return Http::response([
                    'client' => [
                        'id' => $id,
                        'chat_id' => $id + 40000,
                        'username' => 'user'.$id,
                        'password' => 'secret',
                        'user_id' => $id,
                        'count_of_devices' => 0,
                        'created_at' => '2026-01-01 00:00:00',
                    ],
                ], 200);
            }

            if (str_contains($url, '/clients')) {
                return Http::response([
                    'clients' => [
                        'data' => [
                            [
                                'id' => 1001,
                                'chat_id' => 41001,
                                'username' => 'user1001',
                                'password' => 'secret',
                                'user_id' => 1001,
                                'count_of_devices' => 0,
                                'created_at' => '2026-01-01 00:00:00',
                            ],
                        ],
                        'current_page' => 1,
                        'last_page' => 1,
                        'total' => 1,
                        'next_page_url' => null,
                    ],
                ], 200);
            }

            return Http::response(['data' => []], 200);
        });

        // This is what ImportSpawner writes before spawning the command.
        file_put_contents(
            ImportSpawner::payloadPath(),
            json_encode(['action' => 'panel', 'inputs' => []], JSON_UNESCAPED_UNICODE),
        );

        $this->artisan('setup:import')->assertExitCode(0);

        $progress = ImportProgress::read();
        $this->assertTrue($progress['done']);
        $this->assertSame(100, $progress['percent']);
        $this->assertSame('panel', $progress['action']);
        $this->assertSame(1, $progress['report']['clients']['processed'] ?? null, 'the report must travel in the progress file');
        $this->assertFileDoesNotExist(ImportSpawner::payloadPath(), 'the payload must be consumed on the first run');
    }

    #[Test]
    public function import_report_renders_from_the_progress_file_when_the_flash_is_gone(): void
    {
        $this->configureApplication();
        $this->actingAsOwner();

        // An out-of-process run has no request left to carry a flash by the
        // time it finishes: the closing report lives in the progress file and
        // the import step must find it there after the final navigation.
        ImportProgress::start('panel', 'خواندن مشتریان از پنل');
        ImportProgress::finish('خواندن اطلاعات از پنل تمام شد.', [
            'clients' => ['processed' => 7, 'total' => 7],
            'wallets' => ['supported' => false, 'reason' => 'Seller External API v8 does not expose legacy Telegram wallets.'],
        ]);

        $this->get('/setup/import')
            ->assertOk()
            ->assertSee('گزارش انتقال');
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * The state of a deployment that has credentials, schema and an admin: the
     * point every wizard test starts from.
     */
    private function configureApplication(bool $withoutAdmin = false, bool $withoutBotToken = false): void
    {
        config([
            'connectix_bot.telegram.token' => $withoutBotToken ? null : '123456:configured-telegram-token',
            'connectix_bot.telegram.webhook_secret' => str_repeat('c', 64),
            'connectix_bot.telegram.webhook_url' => 'https://example.com/telegram/webhook',
            'connectix_bot.connectix.token' => 'panel-token',
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
        ]);

        Panel::query()->firstOrCreate(
            ['type' => 'connectix'],
            [
                'name' => 'Setup test seller',
                'base_url' => 'https://seller-api.connectix.vip/externel/v1',
                'secret' => Crypt::encryptString('panel-token'),
                'extra' => [],
                'is_active' => true,
                'priority' => 0,
            ],
        );

        if ($withoutAdmin) {
            Admin::query()->delete();

            return;
        }

        Admin::query()->updateOrCreate(
            ['email' => 'owner@example.com'],
            [
                'password' => 'a-strong-password',
                'token' => 'panel-token',
                'chat_id' => '123456789',
                'role' => AdminRole::Admin->value,
                'is_primary' => true,
                'is_active' => true,
            ],
        );
    }

    private function fakeTelegram(): void
    {
        Http::fake([
            'https://api.telegram.org/*/getMe' => Http::response([
                'ok' => true,
                'result' => ['id' => 1, 'username' => 'acme_bot'],
            ], 200),
            'https://api.telegram.org/*/getWebhookInfo' => Http::response([
                'ok' => true,
                'result' => ['url' => 'https://example.com/telegram/webhook', 'status' => 'registered'],
            ], 200),
            'https://api.telegram.org/*/setWebhook' => Http::response(['ok' => true, 'result' => true], 200),
        ]);
    }

    /**
     * Sign in as the administrator the wizard created.
     *
     * Once the application counts as installed the installer is admin only, so
     * every test that re-runs a step on a configured installation has to be that
     * administrator: that is the specification's own rule, not a test fixture.
     */
    private function actingAsOwner(): Admin
    {
        $admin = Admin::query()->where('email', 'owner@example.com')->firstOrFail();

        $this->actingAs($admin, 'admin');
        $token = app(SetupUnlockService::class)->grantAdmin(request(), (int) $admin->getKey());
        $this->withCookie(SetupUnlockService::COOKIE, $token)
            ->withHeader('Origin', (string) config('app.url'));

        return $admin;
    }
}
