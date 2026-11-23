<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Setup\SetupOperationLock;
use App\Services\Setup\SetupUnlockService;
use App\Support\EnvWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SetupHardeningTest extends TestCase
{
    private string $directory;

    private string $unlockFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/setup-hardening-'.bin2hex(random_bytes(6)));
        mkdir($this->directory, 0700, true);
        $this->unlockFile = $this->directory.'/.unlock';

        config([
            'setup.env_file' => $this->directory.'/.env',
            'setup.env_backup_directory' => $this->directory.'/backups',
            'setup.unlock_file' => $this->unlockFile,
        ]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            File::deleteDirectory($this->directory);
        }

        parent::tearDown();
    }

    #[Test]
    public function an_empty_value_does_not_erase_a_previously_configured_setting(): void
    {
        file_put_contents($this->directory.'/.env', "APP_NAME=Connectix\nTELEGRAM_BOT_TOKEN=123456:secret-token\n");

        $writer = new EnvWriter;
        $writer->set(['APP_NAME' => '', 'TELEGRAM_BOT_TOKEN' => '']);

        $this->assertSame('Connectix', $writer->get('APP_NAME'));
        $this->assertSame('123456:secret-token', $writer->get('TELEGRAM_BOT_TOKEN'));
        $this->assertSame([], glob($this->directory.'/backups/*') ?: []);
    }

    #[Test]
    public function an_existing_environment_file_is_backed_up_before_a_changed_write(): void
    {
        $original = "APP_NAME=Old Name\nDB_PASSWORD=old-secret\n";
        file_put_contents($this->directory.'/.env', $original);

        (new EnvWriter)->set(['APP_NAME' => 'New Name']);

        $backups = glob($this->directory.'/backups/*.bak') ?: [];
        $this->assertCount(1, $backups);
        $this->assertSame($original, file_get_contents($backups[0]));
        $this->assertSame('New Name', (new EnvWriter)->get('APP_NAME'));
        $this->assertSame('old-secret', (new EnvWriter)->get('DB_PASSWORD'));
    }

    #[Test]
    public function a_failed_environment_backup_aborts_the_write(): void
    {
        $original = "APP_NAME=Keep Me\n";
        file_put_contents($this->directory.'/.env', $original);
        file_put_contents($this->directory.'/not-a-directory', '');
        config(['setup.env_backup_directory' => $this->directory.'/not-a-directory/backups']);

        try {
            (new EnvWriter)->set(['APP_NAME' => 'Must Not Replace']);
            $this->fail('An unavailable backup location must prevent the environment write.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('backup directory', strtolower($exception->getMessage()));
        }

        $this->assertSame($original, file_get_contents($this->directory.'/.env'));
    }

    #[Test]
    public function the_setup_lock_rejects_a_second_mutation_while_the_first_is_running(): void
    {
        $lock = app(SetupOperationLock::class);
        $nestedResult = null;

        $lock->run(function () use ($lock, &$nestedResult): void {
            $nestedResult = $lock->run(static fn (): bool => true);
        });

        $this->assertFalse($nestedResult);
    }

    #[Test]
    public function the_setup_unlock_stores_only_a_hash_and_is_bound_to_the_browser_cookie(): void
    {
        $service = app(SetupUnlockService::class);
        $request = Request::create('/admin/features', 'POST', [], [], [], ['HTTP_HOST' => 'localhost']);
        $token = $service->grantAdmin($request, 42);
        $record = json_decode((string) file_get_contents($this->unlockFile), true);

        $this->assertSame('admin', $record['mode']);
        $this->assertSame(42, $record['admin_id']);
        $this->assertSame(hash('sha256', $token), $record['hash']);
        $this->assertArrayNotHasKey('token', $record);

        $validRequest = Request::create('/setup', 'GET', [], [SetupUnlockService::COOKIE => $token], [], ['HTTP_HOST' => 'localhost']);
        $this->assertSame('admin', $service->record($validRequest)['mode']);

        $wrongBrowser = Request::create('/setup', 'GET', [], [SetupUnlockService::COOKIE => 'wrong-token'], [], ['HTTP_HOST' => 'localhost']);
        $this->assertNull($service->record($wrongBrowser));
    }

    #[Test]
    public function expired_setup_unlock_records_are_rejected_and_removed(): void
    {
        $service = app(SetupUnlockService::class);
        $token = $service->grantAdmin(Request::create('/admin/features', 'POST', [], [], [], ['HTTP_HOST' => 'localhost']), 42);
        $record = json_decode((string) file_get_contents($this->unlockFile), true);
        $record['exp'] = time() - 1;
        file_put_contents($this->unlockFile, json_encode($record));

        $request = Request::create('/setup', 'GET', [], [SetupUnlockService::COOKIE => $token], [], ['HTTP_HOST' => 'localhost']);
        $this->assertNull($service->record($request));
        $this->assertFileDoesNotExist($this->unlockFile);
    }
}
