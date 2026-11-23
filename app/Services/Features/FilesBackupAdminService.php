<?php

declare(strict_types=1);

namespace App\Services\Features;

use App\Services\Telegram\TelegramService;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** Protected archive of the legacy runtime configuration and uploaded assets. */
class FilesBackupAdminService
{
    public const MAX_TELEGRAM_BYTES = 49 * 1024 * 1024;

    private const MAX_FILES = 20000;

    private const MAX_MANIFEST_BYTES = 8 * 1024 * 1024;

    private const RESTORE_TTL = 3600;

    /** @return array{path:string,name:string,manifest:array<string,mixed>} */
    public static function buildZip(): array
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new RuntimeException('افزونه ZIP در PHP نصب نیست.');
        }

        $root = realpath(base_path());
        if ($root === false) {
            throw new RuntimeException('مسیر پروژه در دسترس نیست.');
        }

        $entries = [];
        $warnings = [];
        foreach (['config.php' => true, 'setup/bot_config.json' => false] as $relative => $required) {
            $absolute = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (! is_file($absolute) || is_link($absolute)) {
                if ($required) {
                    throw new RuntimeException('فایل ضروری پیکربندی در دسترس نیست.');
                }
                $warnings[] = 'setup/bot_config.json در این نصب وجود ندارد.';

                continue;
            }
            $entries[$relative] = self::validatedFile($root, $absolute);
        }

        $assets = $root.DIRECTORY_SEPARATOR.'assets';
        if (is_dir($assets) && ! is_link($assets)) {
            $assetsRoot = realpath($assets);
            if ($assetsRoot === false) {
                throw new RuntimeException('پوشه assets قابل بررسی نیست.');
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($assetsRoot, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($iterator as $file) {
                $absolute = $file->getPathname();
                if ($file->isLink()) {
                    $warnings[] = 'یک پیوند نمادین از آرشیو حذف شد.';

                    continue;
                }
                if (! $file->isFile()) {
                    continue;
                }
                $real = realpath($absolute);
                if ($real === false || ! self::isWithin($assetsRoot, $real)) {
                    $warnings[] = 'یک مسیر خارج از پوشه assets از آرشیو حذف شد.';

                    continue;
                }
                $relative = 'assets/'.str_replace('\\', '/', substr($real, strlen($assetsRoot) + 1));
                $entries[$relative] = self::validatedFile($assetsRoot, $real);
                if (count($entries) > self::MAX_FILES) {
                    throw new RuntimeException('تعداد فایل‌های assets از سقف مجاز بکاپ بیشتر است.');
                }
            }
        } else {
            $warnings[] = 'پوشه assets در این نصب وجود ندارد.';
        }

        ksort($entries, SORT_STRING);
        $manifest = [
            'format' => 1,
            'kind' => 'files',
            'generated_at' => now()->toIso8601String(),
            'files' => [],
            'warnings' => $warnings,
        ];
        foreach ($entries as $relative => $absolute) {
            if (! is_readable($absolute) || ! is_file($absolute)) {
                throw new RuntimeException('خواندن یکی از فایل‌های بکاپ ممکن نیست.');
            }
            $manifest['files'][$relative] = [
                'size' => filesize($absolute),
                'sha256' => hash_file('sha256', $absolute),
            ];
        }

        $backupRoot = DbBackupAdminService::directory();
        $directory = $backupRoot.'/tmp';
        if (is_link($directory)) {
            throw new RuntimeException('مسیر موقت بکاپ نباید پیوند نمادین باشد.');
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('پوشه موقت بکاپ قابل ایجاد نیست.');
        }
        $realDirectory = realpath($directory);
        if ($realDirectory === false || ! self::isWithin($backupRoot, $realDirectory)) {
            throw new RuntimeException('مسیر موقت بکاپ خارج از پوشه خصوصی است.');
        }
        @chmod($directory, 0700);
        $token = bin2hex(random_bytes(12));
        $path = $directory.'/files-'.$token.'.zip';
        $previousUmask = umask(0077);

        try {
            $zip = new \ZipArchive;
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
                throw new RuntimeException('ساخت آرشیو بکاپ ناموفق بود.');
            }
            foreach ($entries as $relative => $absolute) {
                if (! $zip->addFile($absolute, $relative)) {
                    throw new RuntimeException('افزودن فایل به آرشیو ناموفق بود.');
                }
            }
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (! is_string($json) || strlen($json) > self::MAX_MANIFEST_BYTES) {
                throw new RuntimeException('manifest بکاپ از سقف مجاز بزرگ‌تر است.');
            }
            if (! is_string($json) || ! $zip->addFromString('manifest.json', $json) || ! $zip->close()) {
                throw new RuntimeException('نهایی‌سازی آرشیو بکاپ ناموفق بود.');
            }
            $zip = null;
            @chmod($path, 0600);

            // addFile() may read files when close() runs; detect files changed during packaging.
            foreach ($entries as $relative => $absolute) {
                $expected = $manifest['files'][$relative];
                if (! is_file($absolute) || is_link($absolute) || realpath($absolute) !== $absolute
                    || filesize($absolute) !== $expected['size']
                    || ! hash_equals($expected['sha256'], (string) hash_file('sha256', $absolute))) {
                    throw new RuntimeException('یکی از فایل‌ها هنگام تهیه بکاپ تغییر کرد؛ آرشیو رد شد.');
                }
            }
            self::verifyArchiveEntries($path, $manifest['files']);
            if (! is_file($path) || filesize($path) === 0) {
                throw new RuntimeException('آرشیو بکاپ خالی است.');
            }
        } catch (\Throwable $exception) {
            if (isset($zip) && $zip instanceof \ZipArchive) {
                @$zip->close();
            }
            @unlink($path);
            throw $exception;
        } finally {
            umask($previousUmask);
        }

        return ['path' => $path, 'name' => 'connectix-files-'.now()->format('Ymd-His').'.zip', 'manifest' => $manifest];
    }

    /** @return array{ok:bool,error:string|null} */
    public static function sendNow(): array
    {
        $chatId = DbBackupAdminService::targetChatId();
        if (! $chatId) {
            return ['ok' => false, 'error' => 'شناسه چت مقصد بکاپ تنظیم نشده است.'];
        }

        $archive = null;
        try {
            $archive = self::buildZip();
            if (filesize($archive['path']) > self::MAX_TELEGRAM_BYTES) {
                return ['ok' => false, 'error' => 'حجم آرشیو از محدودیت ارسال تلگرام بیشتر است؛ از دانلود مستقیم استفاده کنید.'];
            }
            app(TelegramService::class)->sendMultipart(
                'sendDocument',
                $chatId,
                'document',
                $archive['path'],
                ['caption' => '🗂 بکاپ فایل‌ها و دارایی‌ها — شامل اطلاعات حساس پیکربندی؛ محرمانه نگه دارید.'],
            );

            return ['ok' => true, 'error' => null];
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'ساخت یا ارسال آرشیو بکاپ فایل‌ها ناموفق بود.'];
        } finally {
            if (is_array($archive) && is_file($archive['path'])) {
                @unlink($archive['path']);
            }
        }
    }

    /** Inspect an uploaded archive and verify every allowlisted entry against its manifest. */
    public static function inspectRestoreArchive(string $archivePath): array
    {
        if (! class_exists(\ZipArchive::class) || ! is_file($archivePath) || is_link($archivePath) || filesize($archivePath) > 256 * 1024 * 1024) {
            throw new RuntimeException('فایل ZIP معتبر و در محدوده حجم مجاز نیست.');
        }
        $zip = new \ZipArchive;
        if ($zip->open($archivePath, \ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('آرشیو ZIP خراب است یا باز نمی‌شود.');
        }
        try {
            if ($zip->numFiles < 2 || $zip->numFiles > self::MAX_FILES + 1) {
                throw new RuntimeException('تعداد فایل‌های آرشیو خارج از محدوده مجاز است.');
            }
            $manifestIndex = $zip->locateName('manifest.json');
            $manifestStat = $manifestIndex === false ? false : $zip->statIndex($manifestIndex);
            if (! is_array($manifestStat) || (int) ($manifestStat['size'] ?? 0) > self::MAX_MANIFEST_BYTES) {
                throw new RuntimeException('اندازه یا وجود manifest آرشیو معتبر نیست.');
            }
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            if (! is_array($manifest) || ($manifest['kind'] ?? null) !== 'files' || (int) ($manifest['format'] ?? 0) !== 1
                || ! is_array($manifest['files'] ?? null) || count($manifest['files']) > self::MAX_FILES) {
                throw new RuntimeException('manifest آرشیو معتبر نیست.');
            }
            $catalog = [];
            $total = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                $entryName = (string) ($entry['name'] ?? '');
                if ($entryName !== 'manifest.json' && ! array_key_exists($entryName, $manifest['files'])) {
                    throw new RuntimeException('آرشیو شامل فایل ثبت‌نشده است.');
                }
                $opsys = 0;
                $attributes = 0;
                if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)
                    && $opsys === \ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000) {
                    throw new RuntimeException('آرشیو شامل پیوند نمادین غیرمجاز است.');
                }
            }
            foreach ($manifest['files'] as $name => $expected) {
                if (! is_string($name) || ! self::isRestorableName($name)
                    || ! is_array($expected) || ! is_int($expected['size'] ?? null)
                    || $expected['size'] < 0 || $expected['size'] > 64 * 1024 * 1024
                    || ! is_string($expected['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/', $expected['sha256'])) {
                    throw new RuntimeException('یکی از مسیرها یا مشخصات فایل در manifest معتبر نیست.');
                }
                $total += $expected['size'];
                if ($total > 512 * 1024 * 1024) {
                    throw new RuntimeException('حجم بازشده آرشیو بیش از سقف مجاز است.');
                }
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new RuntimeException('یکی از فایل‌های معرفی‌شده در manifest در آرشیو وجود ندارد.');
                }
                $hash = hash_init('sha256');
                $size = 0;
                try {
                    while (! feof($stream)) {
                        $chunk = fread($stream, 1024 * 1024);
                        if ($chunk === false) {
                            throw new RuntimeException('خواندن محتوای آرشیو ناموفق بود.');
                        }
                        $size += strlen($chunk);
                        if ($size > $expected['size']) {
                            throw new RuntimeException('اندازه فایل با manifest مطابقت ندارد.');
                        }
                        hash_update($hash, $chunk);
                    }
                } finally {
                    fclose($stream);
                }
                if ($size !== $expected['size'] || ! hash_equals($expected['sha256'], hash_final($hash))) {
                    throw new RuntimeException('SHA-256 فایل با manifest مطابقت ندارد.');
                }
                $catalog[$name] = ['size' => $size, 'sha256' => $expected['sha256']];
            }
            if (count($catalog) !== $zip->numFiles - 1) {
                throw new RuntimeException('آرشیو شامل فایل‌های اضافه یا ثبت‌نشده است.');
            }

            return $catalog;
        } finally {
            $zip->close();
        }
    }

    public static function stageRestore(string $sourcePath, string $originalName, int $adminId): array
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'zip' || ! is_file($sourcePath) || is_link($sourcePath)) {
            throw new RuntimeException('فقط آرشیو ZIP بکاپ فایل‌ها پذیرفته می‌شود.');
        }
        $catalog = self::inspectRestoreArchive($sourcePath);
        $directory = self::restorePendingDirectory();
        $token = bin2hex(random_bytes(16));
        $path = $directory.'/'.$token.'.zip';
        if (! copy($sourcePath, $path)) {
            throw new RuntimeException('ذخیره امن آرشیو موقت ناموفق بود.');
        }
        @chmod($path, 0600);
        $meta = ['admin_id' => $adminId, 'created_at' => time(), 'name' => basename($originalName), 'catalog' => $catalog];
        if (file_put_contents($directory.'/'.$token.'.json', json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            @unlink($path);
            throw new RuntimeException('ذخیره مشخصات آرشیو موقت ناموفق بود.');
        }
        @chmod($directory.'/'.$token.'.json', 0600);
        foreach (glob($directory.'/*') ?: [] as $pendingFile) {
            if (is_file($pendingFile) && ! is_link($pendingFile) && time() - (int) filemtime($pendingFile) > self::RESTORE_TTL) {
                @unlink($pendingFile);
            }
        }

        return ['token' => $token, 'catalog' => $catalog, 'name' => basename($originalName)];
    }

    public static function pendingRestore(string $token, int $adminId): ?array
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $directory = self::restorePendingDirectory();
        $path = $directory.'/'.$token.'.zip';
        $metaPath = $directory.'/'.$token.'.json';
        if (! is_file($path) || is_link($path) || filesize($path) > 256 * 1024 * 1024
            || ! is_file($metaPath) || is_link($metaPath) || filesize($metaPath) > 16 * 1024 * 1024) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($metaPath), true, 32);
        if (! is_array($meta) || (int) ($meta['admin_id'] ?? 0) !== $adminId || time() - (int) ($meta['created_at'] ?? 0) > self::RESTORE_TTL) {
            self::discardRestore($token);

            return null;
        }

        return [...$meta, 'path' => $path, 'token' => $token];
    }

    public static function discardRestore(string $token): void
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $token)) {
            return;
        }
        $directory = self::restorePendingDirectory();
        @unlink($directory.'/'.$token.'.zip');
        @unlink($directory.'/'.$token.'.json');
    }

    /** Restore only selected manifest entries; preserve originals for automatic rollback. */
    public static function restoreSelected(string $archivePath, array $catalog, array $selected): array
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        $catalog = self::inspectRestoreArchive($archivePath);
        foreach ($selected as $name) {
            if (! is_string($name) || ! isset($catalog[$name]) || ! self::isRestorableName($name)) {
                throw new RuntimeException('فهرست فایل‌های انتخاب‌شده با manifest آرشیو مطابقت ندارد.');
            }
        }
        $selected = array_values(array_unique($selected));
        if ($selected === []) {
            throw new RuntimeException('حداقل یک فایل معتبر را انتخاب کنید.');
        }
        $root = realpath(base_path());
        if ($root === false) {
            throw new RuntimeException('مسیر برنامه قابل بررسی نیست.');
        }
        $backupRoot = DbBackupAdminService::directory();
        $snapshotRoot = $backupRoot.'/files-restore-snapshots';
        if (is_link($snapshotRoot) || (! is_dir($snapshotRoot) && ! @mkdir($snapshotRoot, 0700, true))) {
            throw new RuntimeException('پوشه نسخه ایمنی فایل‌ها امن یا قابل ایجاد نیست.');
        }
        $realSnapshotRoot = realpath($snapshotRoot);
        if ($realSnapshotRoot === false || ! self::isWithin($backupRoot, $realSnapshotRoot)) {
            throw new RuntimeException('پوشه نسخه ایمنی خارج از فضای خصوصی بکاپ است.');
        }
        @chmod($snapshotRoot, 0700);
        self::pruneRestoreSnapshots($snapshotRoot);
        $snapshotDir = $snapshotRoot.'/'.bin2hex(random_bytes(12));
        if (! @mkdir($snapshotDir, 0700, true)) {
            throw new RuntimeException('ساخت نسخه ایمنی فایل‌ها ناموفق بود.');
        }
        $zip = new \ZipArchive;
        if ($zip->open($archivePath, \ZipArchive::RDONLY) !== true) {
            @rmdir($snapshotDir);
            throw new RuntimeException('آرشیو ZIP باز نشد.');
        }
        $originals = [];
        $written = [];
        $snapshotBytes = 0;
        $snapshotManifest = ['created_at' => now()->toIso8601String(), 'files' => []];
        try {
            foreach ($selected as $name) {
                $destination = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $name);
                $parent = dirname($destination);
                if (self::hasSymlinkInPath($root, $parent)) {
                    throw new RuntimeException('پوشه مقصد فایل شامل پیوند نمادین است.');
                }
                if (! is_dir($parent) && ! @mkdir($parent, 0700, true) && ! is_dir($parent)) {
                    throw new RuntimeException('ساخت پوشه مقصد فایل ناموفق بود.');
                }
                $realParent = realpath($parent);
                if ($realParent === false || ($realParent !== $root && ! self::isWithin($root, $realParent)) || self::hasSymlinkInPath($root, $parent)) {
                    throw new RuntimeException('پوشه مقصد فایل خارج از محدوده امن برنامه است.');
                }
                if (is_link($destination) || (file_exists($destination) && ! is_file($destination))) {
                    throw new RuntimeException('مسیر مقصد فایل امن نیست.');
                }
                $snapshotPath = $snapshotDir.'/'.hash('sha256', $name).'.original';
                $originals[$name] = is_file($destination) ? $snapshotPath : null;
                if (is_file($destination)) {
                    $originalSize = filesize($destination);
                    $snapshotBytes += $originalSize === false ? 0 : $originalSize;
                    if ($originalSize === false || $originalSize > 64 * 1024 * 1024 || $snapshotBytes > 512 * 1024 * 1024
                        || ! copy($destination, $snapshotPath)) {
                        throw new RuntimeException('حجم نسخه ایمنی فایل‌ها بیش از سقف مجاز است یا ذخیره آن ناموفق بود.');
                    }
                }
                if (is_file($snapshotPath)) {
                    @chmod($snapshotPath, 0600);
                }
                $snapshotManifest['files'][$name] = [
                    'existed' => $originals[$name] !== null,
                    'snapshot' => $originals[$name] === null ? null : basename($snapshotPath),
                    'size' => $originals[$name] === null ? 0 : (int) filesize($snapshotPath),
                    'sha256' => $originals[$name] === null ? null : hash_file('sha256', $snapshotPath),
                ];
                if (file_put_contents($snapshotDir.'/manifest.json', json_encode($snapshotManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
                    throw new RuntimeException('ثبت manifest نسخه ایمنی فایل‌ها ناموفق بود.');
                }
                @chmod($snapshotDir.'/manifest.json', 0600);
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new RuntimeException('خواندن فایل انتخاب‌شده از ZIP ناموفق بود.');
                }
                $temporary = $parent.'/.connectix-restore-'.bin2hex(random_bytes(8)).'.tmp';
                $output = fopen($temporary, 'xb');
                if ($output === false) {
                    fclose($stream);
                    throw new RuntimeException('ساخت فایل موقت بازیابی ناموفق بود.');
                }
                $hash = hash_init('sha256');
                $size = 0;
                try {
                    try {
                        while (! feof($stream)) {
                            $chunk = fread($stream, 1024 * 1024);
                            if ($chunk === false) {
                                throw new RuntimeException('استخراج فایل انتخاب‌شده ناموفق بود.');
                            }
                            $size += strlen($chunk);
                            hash_update($hash, $chunk);
                            if (fwrite($output, $chunk) !== strlen($chunk)) {
                                throw new RuntimeException('نوشتن فایل استخراج‌شده ناموفق بود.');
                            }
                        }
                    } finally {
                        fclose($stream);
                        fclose($output);
                    }
                    if ($size !== $catalog[$name]['size'] || ! hash_equals($catalog[$name]['sha256'], hash_final($hash))) {
                        throw new RuntimeException('محتوای فایل هنگام استخراج تغییر کرده است.');
                    }
                    @chmod($temporary, 0600);
                    if (! @rename($temporary, $destination)) {
                        throw new RuntimeException('جایگزینی فایل مقصد ناموفق بود.');
                    }
                } finally {
                    if (is_file($temporary)) {
                        @unlink($temporary);
                    }
                }
                $written[] = $name;
            }

            return ['ok' => true, 'files' => $written, 'snapshot' => basename($snapshotDir)];
        } catch (\Throwable $exception) {
            $rolledBack = true;
            foreach (array_reverse($written) as $name) {
                $destination = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $name);
                $snapshotPath = $originals[$name];
                if ($snapshotPath === null) {
                    $rolledBack = @unlink($destination) && $rolledBack;
                } else {
                    $rollbackPath = $destination.'.restore-'.bin2hex(random_bytes(6));
                    $rolledBack = copy($snapshotPath, $rollbackPath) && @rename($rollbackPath, $destination) && $rolledBack;
                }
            }

            return ['ok' => false, 'error' => 'بازیابی فایل ناموفق بود.', 'rolled_back' => $rolledBack, 'snapshot' => basename($snapshotDir)];
        } finally {
            $zip->close();
        }
    }

    private static function isRestorableName(string $name): bool
    {
        if ($name === 'config.php' || $name === 'setup/bot_config.json') {
            return true;
        }

        return str_starts_with($name, 'assets/') && ! str_contains($name, '\\') && ! str_contains($name, "\0")
            && ! str_contains($name, '//')
            && ! preg_match('~(^|/)\.{1,2}(/|$)|^[a-zA-Z]:|^/~', $name)
            && strlen($name) <= 512;
    }

    private static function hasSymlinkInPath(string $root, string $path): bool
    {
        $relative = trim(str_replace('\\', '/', substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', $root)))), '/');
        $current = $root;
        foreach ($relative === '' ? [] : explode('/', $relative) as $part) {
            $current .= DIRECTORY_SEPARATOR.$part;
            if (is_link($current)) {
                return true;
            }
        }

        return false;
    }

    private static function restorePendingDirectory(): string
    {
        $backupRoot = DbBackupAdminService::directory();
        $directory = $backupRoot.'/files-restore-pending';
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700, true))) {
            throw new RuntimeException('پوشه موقت بازگردانی فایل‌ها امن یا قابل ایجاد نیست.');
        }
        $real = realpath($directory);
        if ($real === false || ! self::isWithin($backupRoot, $real)) {
            throw new RuntimeException('پوشه موقت بازگردانی خارج از فضای خصوصی بکاپ است.');
        }
        @chmod($real, 0700);

        return $real;
    }

    private static function pruneRestoreSnapshots(string $snapshotRoot): void
    {
        $directories = array_values(array_filter(glob($snapshotRoot.'/*') ?: [], static fn ($path) => is_dir($path) && ! is_link($path)));
        usort($directories, static fn ($left, $right) => (int) filemtime($right) <=> (int) filemtime($left));
        foreach (array_slice($directories, 10) as $directory) {
            $real = realpath($directory);
            if ($real !== false && self::isWithin($snapshotRoot, $real) && preg_match('/^[a-f0-9]{24}$/', basename($real))) {
                File::deleteDirectory($real);
            }
        }
    }

    private static function validatedFile(string $boundary, string $path): string
    {
        $real = realpath($path);
        if ($real === false || is_link($path) || ! is_file($real) || ! self::isWithin($boundary, $real)) {
            throw new RuntimeException('یک فایل خارج از محدوده مجاز بکاپ شناسایی شد.');
        }

        return $real;
    }

    /** Verify the bytes actually stored in ZIP, not only the source files. */
    private static function verifyArchiveEntries(string $archivePath, array $files): void
    {
        $zip = new \ZipArchive;
        if ($zip->open($archivePath, \ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('بازخوانی آرشیو برای بررسی یکپارچگی ممکن نیست.');
        }

        try {
            foreach ($files as $name => $expected) {
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new RuntimeException('یکی از فایل‌های آرشیو ناقص است.');
                }
                $context = hash_init('sha256');
                $size = 0;
                try {
                    while (! feof($stream)) {
                        $chunk = fread($stream, 1024 * 1024);
                        if ($chunk === false) {
                            throw new RuntimeException('خواندن محتوای آرشیو ناموفق بود.');
                        }
                        $size += strlen($chunk);
                        hash_update($context, $chunk);
                    }
                } finally {
                    fclose($stream);
                }
                if ($size !== (int) $expected['size'] || ! hash_equals((string) $expected['sha256'], hash_final($context))) {
                    throw new RuntimeException('SHA-256 یکی از فایل‌های آرشیو با manifest مطابقت ندارد.');
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function isWithin(string $root, string $path): bool
    {
        $root = rtrim(str_replace('\\', '/', $root), '/').'/';
        $path = str_replace('\\', '/', $path);

        return str_starts_with(strtolower($path), strtolower($root));
    }
}
