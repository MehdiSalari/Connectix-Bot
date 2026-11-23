<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Features\DbRestoreAdminService;
use Tests\TestCase;

class DbRestoreAdminServiceTest extends TestCase
{
    private array $fixtures = [];

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function fixture(string $contents): string
    {
        $path = storage_path('app/restore-fixture-'.bin2hex(random_bytes(6)).'.sql');
        file_put_contents($path, $contents);
        $this->fixtures[] = $path;

        return $path;
    }

    public function test_analyzer_accepts_connectix_table_dump_and_catalogs_objects(): void
    {
        $path = $this->fixture("-- Connectix database backup\n-- Generated: test\nDROP TABLE IF EXISTS `fixture`;\nCREATE TABLE `fixture` (`id` int NOT NULL);\nINSERT INTO `fixture` (`id`) VALUES\n(1),\n(2);\n-- end of backup\n");

        $catalog = DbRestoreAdminService::analyze($path);

        $this->assertArrayHasKey('fixture', $catalog['tables']);
        $this->assertSame(2, $catalog['tables']['fixture']['rows']);
        $this->assertSame(3, $catalog['statements']);
    }

    public function test_analyzer_rejects_non_backup_header_and_privileged_sql(): void
    {
        $badHeader = $this->fixture("-- arbitrary dump\nDROP TABLE IF EXISTS `fixture`;\nCREATE TABLE `fixture` (`id` int);\n");
        try {
            DbRestoreAdminService::analyze($badHeader);
            $this->fail('A foreign SQL dump must be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('سرآیند', $exception->getMessage());
        }

        $badSql = $this->fixture("-- Connectix database backup\nGRANT ALL PRIVILEGES ON *.* TO 'attacker'@'%';\nCREATE TABLE `fixture` (`id` int);\n");
        $this->expectException(\RuntimeException::class);
        DbRestoreAdminService::analyze($badSql);
    }

    public function test_v8_table_only_dump_is_accepted_but_executable_object_blocks_are_refused(): void
    {
        $legacy = $this->fixture("-- Airoxnet full database backup\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nDROP TABLE IF EXISTS `legacy_table`;\nCREATE TABLE `legacy_table` (`id` int);\nINSERT INTO `legacy_table` (`id`) VALUES (1);\n");
        $catalog = DbRestoreAdminService::analyze($legacy);
        $this->assertArrayHasKey('legacy_table', $catalog['tables']);

        $withTrigger = $this->fixture("-- Airoxnet full database backup\nDELIMITER ;;\nDROP TRIGGER IF EXISTS `legacy_trigger`;;\nCREATE DEFINER=`old`@`%` TRIGGER `legacy_trigger` BEFORE INSERT ON `legacy_table` FOR EACH ROW SET NEW.id = NEW.id;;\nDELIMITER ;\n");
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('View/Trigger/Routine/Event');
        DbRestoreAdminService::analyze($withTrigger);
    }

    public function test_insert_statements_cannot_execute_arbitrary_functions_or_selects(): void
    {
        $path = $this->fixture("-- Connectix database backup\nDROP TABLE IF EXISTS `fixture`;\nCREATE TABLE `fixture` (`id` int);\nINSERT INTO `fixture` (`id`) VALUES (SLEEP(10));\n");
        $this->expectException(\RuntimeException::class);
        DbRestoreAdminService::analyze($path);
    }

    public function test_sql_reader_respects_v8_no_backslash_mode_and_semicolons_inside_values(): void
    {
        $path = $this->fixture("-- Airoxnet full database backup\nSET SQL_MODE = 'NO_BACKSLASH_ESCAPES';\nDROP TABLE IF EXISTS `fixture`;\nCREATE TABLE `fixture` (`value` text);\nINSERT INTO `fixture` (`value`) VALUES ('semi; ''quoted'' slash\\value');\n");

        $catalog = DbRestoreAdminService::analyze($path);

        $this->assertArrayHasKey('fixture', $catalog['tables']);
        $this->assertSame(1, $catalog['tables']['fixture']['rows']);
    }

    public function test_sqlite_dump_and_versioned_sql_execution_comments_are_rejected(): void
    {
        $sqlite = $this->fixture("-- Connectix database backup\n-- Driver: sqlite\nCREATE TABLE `fixture` (`id` integer);\n");
        try {
            DbRestoreAdminService::analyze($sqlite);
            $this->fail('SQLite SQL must not be imported into MySQL.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('SQLite', $exception->getMessage());
        }

        $versionedComment = $this->fixture("-- Connectix database backup\nCREATE TABLE `fixture` (`id` int) /*!50000 ENGINE=InnoDB */;\n");
        $this->expectException(\RuntimeException::class);
        DbRestoreAdminService::analyze($versionedComment);
    }

    public function test_v8_zip_manifest_and_database_sql_are_staged_with_hash_verification(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension is unavailable.');
        }
        $sql = "-- Airoxnet full database backup\nSET NAMES utf8mb4;\nDROP TABLE IF EXISTS `v8_fixture`;\nCREATE TABLE `v8_fixture` (`id` int);\n";
        $archivePath = storage_path('app/restore-fixture-'.bin2hex(random_bytes(6)).'.zip');
        $zip = new \ZipArchive;
        $zip->open($archivePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('database-20261123-120000.sql', $sql);
        $zip->addFromString('manifest.json', json_encode(['format' => 1, 'driver' => 'mysql', 'tables' => ['v8_fixture' => ['rows' => 0]]]));
        $zip->close();
        $this->fixtures[] = $archivePath;

        $staged = DbRestoreAdminService::stage($archivePath, 'airoxnet-db.zip', 73);
        $pending = DbRestoreAdminService::pending($staged['token'], 73);
        $this->assertNotNull($pending);
        $this->assertArrayHasKey('v8_fixture', $pending['catalog']['tables']);
        DbRestoreAdminService::discard($staged['token']);
    }

    public function test_zip_with_optional_laravel_dump_hash_mismatch_is_rejected(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension is unavailable.');
        }
        $sql = "-- Connectix database backup\nDROP TABLE IF EXISTS `hash_fixture`;\nCREATE TABLE `hash_fixture` (`id` int);\n";
        $archivePath = storage_path('app/restore-fixture-'.bin2hex(random_bytes(6)).'.zip');
        $zip = new \ZipArchive;
        $zip->open($archivePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('database-current.sql', $sql);
        $zip->addFromString('manifest.json', json_encode(['format' => 2, 'driver' => 'mysql', 'dump' => ['size' => strlen($sql), 'sha256' => str_repeat('0', 64)]]));
        $zip->close();
        $this->fixtures[] = $archivePath;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SHA-256');
        DbRestoreAdminService::stage($archivePath, 'connectix-db.zip', 73);
    }

    public function test_stage_binds_pending_upload_to_admin_and_expires_outside_private_storage(): void
    {
        $source = $this->fixture("-- Connectix database backup\nDROP TABLE IF EXISTS `fixture`;\nCREATE TABLE `fixture` (`id` int);\n");
        $staged = DbRestoreAdminService::stage($source, 'backup.sql', 42);
        $pending = DbRestoreAdminService::pending($staged['token'], 42);

        $this->assertNotNull($pending);
        $this->assertNull(DbRestoreAdminService::pending($staged['token'], 43));
        $this->assertFalse(is_link(dirname($pending['path'])));
        $this->assertFalse(is_link($pending['path']));
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->assertSame(0700, fileperms(dirname($pending['path'])) & 0777);
            $this->assertSame(0600, fileperms($pending['path']) & 0777);
        }
        DbRestoreAdminService::discard($staged['token']);
        $this->assertNull(DbRestoreAdminService::pending($staged['token'], 42));
    }
}
