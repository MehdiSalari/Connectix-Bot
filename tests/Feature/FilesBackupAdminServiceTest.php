<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Features\FilesBackupAdminService;
use Tests\TestCase;
use ZipArchive;

class FilesBackupAdminServiceTest extends TestCase
{
    private string $fixtureDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtureDirectory = base_path('assets/.files-backup-test-'.bin2hex(random_bytes(5)));
        mkdir($this->fixtureDirectory, 0700, true);
        file_put_contents($this->fixtureDirectory.'/fixture.txt', "asset fixture\n");
    }

    protected function tearDown(): void
    {
        if (is_dir($this->fixtureDirectory)) {
            foreach (new \FilesystemIterator($this->fixtureDirectory) as $entry) {
                if ($entry->isLink() || $entry->isFile()) {
                    @unlink($entry->getPathname());
                }
            }
            @rmdir($this->fixtureDirectory);
        }
        parent::tearDown();
    }

    public function test_archive_contains_allowlisted_files_and_sha256_manifest(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension is unavailable.');
        }

        $archive = FilesBackupAdminService::buildZip();
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($archive['path']) === true);
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            $this->assertIsArray($manifest);
            $this->assertSame('files', $manifest['kind']);
            $this->assertArrayHasKey('config.php', $manifest['files']);
            $this->assertArrayHasKey('assets/'.basename($this->fixtureDirectory).'/fixture.txt', $manifest['files']);
            $entry = 'assets/'.basename($this->fixtureDirectory).'/fixture.txt';
            $this->assertSame(hash('sha256', "asset fixture\n"), $manifest['files'][$entry]['sha256']);
            $this->assertSame("asset fixture\n", $zip->getFromName($entry));
            $this->assertFalse(isset($manifest['files']['.env']));
            $zip->close();
        } finally {
            @unlink($archive['path']);
        }
    }

    public function test_symlinked_assets_are_never_added_to_archive(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension is unavailable.');
        }

        $outside = storage_path('app/files-backup-outside-'.bin2hex(random_bytes(5)).'.txt');
        file_put_contents($outside, 'outside boundary');
        $link = $this->fixtureDirectory.'/outside.txt';
        if (! @symlink($outside, $link)) {
            @unlink($outside);
            $this->markTestSkipped('Symlink creation is unavailable on this platform.');
        }

        $archive = FilesBackupAdminService::buildZip();
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($archive['path']) === true);
            $entry = 'assets/'.basename($this->fixtureDirectory).'/outside.txt';
            $this->assertFalse(isset($archive['manifest']['files'][$entry]));
            $this->assertFalse($zip->locateName($entry) !== false);
            $zip->close();
        } finally {
            @unlink($archive['path']);
            @unlink($link);
            @unlink($outside);
        }
    }

    public function test_restore_archive_rejects_manifest_path_traversal_and_bad_hashes(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension is unavailable.');
        }
        $path = storage_path('app/files-restore-invalid-'.bin2hex(random_bytes(5)).'.zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('../.env', 'secret');
        $zip->addFromString('manifest.json', json_encode(['format' => 1, 'kind' => 'files', 'files' => ['../.env' => ['size' => 6, 'sha256' => hash('sha256', 'secret')]]]));
        $zip->close();

        try {
            $this->expectException(\RuntimeException::class);
            FilesBackupAdminService::inspectRestoreArchive($path);
        } finally {
            @unlink($path);
        }
    }

    public function test_restore_archive_rejects_hash_mismatch_for_an_allowlisted_path(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension is unavailable.');
        }
        $path = storage_path('app/files-restore-hash-'.bin2hex(random_bytes(5)).'.zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $entry = 'assets/fixture.txt';
        $zip->addFromString($entry, 'actual bytes');
        $zip->addFromString('manifest.json', json_encode(['format' => 1, 'kind' => 'files', 'files' => [$entry => ['size' => 12, 'sha256' => str_repeat('0', 64)]]]));
        $zip->close();

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('SHA-256');
            FilesBackupAdminService::inspectRestoreArchive($path);
        } finally {
            @unlink($path);
        }
    }

    public function test_selected_asset_restore_keeps_a_private_original_snapshot(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension is unavailable.');
        }
        $relative = 'assets/'.basename($this->fixtureDirectory).'/fixture.txt';
        $payload = "restored asset\n";
        $path = storage_path('app/files-restore-valid-'.bin2hex(random_bytes(5)).'.zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($relative, $payload);
        $zip->addFromString('manifest.json', json_encode(['format' => 1, 'kind' => 'files', 'files' => [$relative => ['size' => strlen($payload), 'sha256' => hash('sha256', $payload)]]]));
        $zip->close();

        $snapshot = null;
        try {
            $catalog = FilesBackupAdminService::inspectRestoreArchive($path);
            $result = FilesBackupAdminService::restoreSelected($path, $catalog, [$relative]);
            $snapshot = storage_path('app/backups/files-restore-snapshots/'.$result['snapshot']);
            $this->assertTrue($result['ok']);
            $this->assertSame($payload, file_get_contents($this->fixtureDirectory.'/fixture.txt'));
            $this->assertDirectoryExists($snapshot);
            $this->assertSame("asset fixture\n", file_get_contents($snapshot.'/'.hash('sha256', $relative).'.original'));
            $snapshotManifest = json_decode((string) file_get_contents($snapshot.'/manifest.json'), true);
            $this->assertSame(hash('sha256', "asset fixture\n"), $snapshotManifest['files'][$relative]['sha256']);
        } finally {
            @unlink($path);
            if ($snapshot !== null) {
                foreach (glob($snapshot.'/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($snapshot);
            }
        }
    }

    public function test_failed_selected_restore_rolls_back_files_already_replaced(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('PHP zip extension is unavailable.');
        }
        $relative = 'assets/'.basename($this->fixtureDirectory).'/fixture.txt';
        $blockerRelative = 'assets/'.basename($this->fixtureDirectory).'/blocker/child.txt';
        $blocker = $this->fixtureDirectory.'/blocker';
        file_put_contents($blocker, 'not a directory');
        $firstPayload = 'replacement';
        $secondPayload = 'unreachable';
        $path = storage_path('app/files-restore-rollback-'.bin2hex(random_bytes(5)).'.zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($relative, $firstPayload);
        $zip->addFromString($blockerRelative, $secondPayload);
        $zip->addFromString('manifest.json', json_encode(['format' => 1, 'kind' => 'files', 'files' => [
            $relative => ['size' => strlen($firstPayload), 'sha256' => hash('sha256', $firstPayload)],
            $blockerRelative => ['size' => strlen($secondPayload), 'sha256' => hash('sha256', $secondPayload)],
        ]]));
        $zip->close();
        $snapshot = null;

        try {
            $catalog = FilesBackupAdminService::inspectRestoreArchive($path);
            $result = FilesBackupAdminService::restoreSelected($path, $catalog, [$relative, $blockerRelative]);
            $snapshot = storage_path('app/backups/files-restore-snapshots/'.$result['snapshot']);
            $this->assertFalse($result['ok']);
            $this->assertTrue($result['rolled_back']);
            $this->assertSame("asset fixture\n", file_get_contents($this->fixtureDirectory.'/fixture.txt'));
        } finally {
            @unlink($path);
            if ($snapshot !== null) {
                foreach (glob($snapshot.'/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($snapshot);
            }
            @unlink($blocker);
        }
    }
}
