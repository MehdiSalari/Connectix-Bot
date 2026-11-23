<?php

declare(strict_types=1);

namespace App\Services\Features;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Validates and restores Connectix's own MySQL table dumps. */
class DbRestoreAdminService
{
    private const MAX_SQL_BYTES = 512 * 1024 * 1024;

    private const MAX_STATEMENT_BYTES = 64 * 1024 * 1024;

    private const MAX_TABLES = 5000;

    private const PENDING_TTL = 3600;

    public static function pendingDirectory(): string
    {
        $backupRoot = DbBackupAdminService::directory();
        $directory = $backupRoot.'/restore-pending';
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700, true))) {
            throw new RuntimeException('پوشه موقت بازگردانی قابل ایجاد نیست.');
        }
        $real = realpath($directory);
        if ($real === false || ! str_starts_with(str_replace('\\', '/', strtolower($real)), rtrim(str_replace('\\', '/', strtolower($backupRoot)), '/').'/')) {
            throw new RuntimeException('پوشه موقت بازگردانی خارج از فضای خصوصی بکاپ است.');
        }
        @chmod($directory, 0700);

        return $real;
    }

    /** Validate uploaded SQL without touching the database; returns a random one-hour token. */
    public static function stage(string $sourcePath, string $originalName, int $adminId): array
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        $directory = self::pendingDirectory();
        $token = bin2hex(random_bytes(16));
        $path = $directory.'/'.$token.'.sql';
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $zipManifest = null;
        if (! is_file($sourcePath) || is_link($sourcePath)) {
            throw new RuntimeException('فایل آپلودشده معتبر نیست.');
        }
        if ($extension === 'sql') {
            if (filesize($sourcePath) < 1 || filesize($sourcePath) > self::MAX_SQL_BYTES) {
                throw new RuntimeException('فایل SQL خالی، بیش از حد بزرگ یا غیرقابل ذخیره است.');
            }
            if (! copy($sourcePath, $path)) {
                @unlink($path);
                throw new RuntimeException('ذخیره فایل SQL در فضای خصوصی ناموفق بود.');
            }
        } elseif ($extension === 'zip') {
            if (filesize($sourcePath) > 256 * 1024 * 1024) {
                throw new RuntimeException('فایل ZIP بیش از سقف ۲۵۶ مگابایت است.');
            }
            if (! class_exists(\ZipArchive::class)) {
                throw new RuntimeException('افزونه ZIP در PHP نصب نیست.');
            }
            $zip = new \ZipArchive;
            if ($zip->open($sourcePath, \ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('فایل ZIP خراب است.');
            }
            try {
                if ($zip->numFiles < 1 || $zip->numFiles > 20002) {
                    throw new RuntimeException('تعداد ورودی‌های ZIP خارج از محدوده مجاز است.');
                }
                $sqlEntries = [];
                $manifestEntries = [];
                $seenEntries = [];
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $stat = $zip->statIndex($index);
                    $name = (string) ($stat['name'] ?? '');
                    if (isset($seenEntries[$name])) {
                        throw new RuntimeException('ZIP شامل نام فایل تکراری است.');
                    }
                    $seenEntries[$name] = true;
                    if (! self::safeZipEntry($name)) {
                        throw new RuntimeException('ZIP شامل مسیر غیرمجاز است.');
                    }
                    if (preg_match('~\.sql$~i', $name)) {
                        $uncompressed = (int) ($stat['size'] ?? 0);
                        $compressed = (int) ($stat['comp_size'] ?? 0);
                        if ($uncompressed < 1 || $uncompressed > self::MAX_SQL_BYTES || $compressed < 1
                            || $compressed > filesize($sourcePath) || $uncompressed > max(1024 * 1024, $compressed * 1000)) {
                            throw new RuntimeException('اندازه فشرده یا بازشده SQL داخل ZIP معتبر نیست.');
                        }
                        $sqlEntries[] = [$index, $name, $uncompressed];
                    } elseif (preg_match('~(?:^|/)manifest\.json$~i', $name)) {
                        $manifestEntries[] = [$index, $name, (int) ($stat['size'] ?? 0)];
                    } elseif (! str_ends_with($name, '/')) {
                        throw new RuntimeException('ZIP شامل ورودی اضافی یا مسیر غیرمجاز است.');
                    }
                    $opsys = 0;
                    $attributes = 0;
                    if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)
                        && $opsys === \ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000) {
                        throw new RuntimeException('ZIP شامل پیوند نمادین غیرمجاز است.');
                    }
                }
                if (count($sqlEntries) !== 1 || count($manifestEntries) > 1) {
                    throw new RuntimeException('ZIP باید دقیقاً یک فایل SQL و حداکثر یک manifest داشته باشد.');
                }
                $sqlEntry = $sqlEntries[0];
                $manifestEntry = $manifestEntries[0] ?? null;
                if ($manifestEntry !== null) {
                    if ($manifestEntry[2] > 8 * 1024 * 1024) {
                        throw new RuntimeException('اندازه manifest داخل ZIP بیش از حد مجاز است.');
                    }
                    $manifestRaw = $zip->getFromIndex($manifestEntry[0]);
                    if (! is_string($manifestRaw)) {
                        throw new RuntimeException('خواندن manifest داخل ZIP ناموفق بود.');
                    }
                    $manifest = json_decode($manifestRaw, true);
                    if (! is_array($manifest) || ! in_array($manifest['driver'] ?? null, ['mysql', 'sqlite'], true)
                        || ! in_array((int) ($manifest['format'] ?? 0), [1, 2], true)) {
                        throw new RuntimeException('manifest آرشیو دیتابیس معتبر نیست.');
                    }
                    if (($manifest['driver'] ?? '') !== 'mysql') {
                        throw new RuntimeException('بازیابی بکاپ SQLite از طریق SQL پشتیبانی نمی‌شود.');
                    }
                    $zipManifest = $manifest;
                }
                $stream = $zip->getStream($sqlEntry[1]);
                $output = fopen($path, 'xb');
                if ($stream === false || $output === false) {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                    throw new RuntimeException('استخراج فایل SQL از ZIP ناموفق بود.');
                }
                $written = 0;
                try {
                    while (! feof($stream)) {
                        $chunk = fread($stream, 1024 * 1024);
                        if ($chunk === false) {
                            throw new RuntimeException('خواندن SQL داخل ZIP ناموفق بود.');
                        }
                        $written += strlen($chunk);
                        if ($written > self::MAX_SQL_BYTES || fwrite($output, $chunk) !== strlen($chunk)) {
                            throw new RuntimeException('فایل SQL داخل ZIP از سقف حجم عبور کرد یا ناقص استخراج شد.');
                        }
                    }
                } finally {
                    fclose($stream);
                    fclose($output);
                }
                if ($written !== $sqlEntry[2]) {
                    throw new RuntimeException('اندازه فایل SQL داخل ZIP با اطلاعات آرشیو مطابقت ندارد.');
                }
                if (isset($manifest['dump'])) {
                    $dumpMeta = $manifest['dump'];
                    if (! is_array($dumpMeta) || (int) ($dumpMeta['size'] ?? -1) !== $written
                        || ! is_string($dumpMeta['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/', $dumpMeta['sha256'])
                        || ! hash_equals($dumpMeta['sha256'], (string) hash_file('sha256', $path))) {
                        throw new RuntimeException('اندازه یا SHA-256 فایل SQL با manifest مطابقت ندارد.');
                    }
                }
            } catch (\Throwable $exception) {
                @unlink($path);
                throw $exception;
            } finally {
                $zip->close();
            }
        } else {
            throw new RuntimeException('فقط فایل SQL یا ZIP بکاپ دیتابیس پذیرفته می‌شود.');
        }
        @chmod($path, 0600);
        try {
            $catalog = self::analyze($path);
            if (is_array($zipManifest)) {
                foreach (['views', 'triggers', 'routines', 'events'] as $objectType) {
                    if (! empty($zipManifest[$objectType])) {
                        throw new RuntimeException('manifest نسخه v8 شامل '.$objectType.' است. این اشیای اجرایی به‌دلیل محدودیت بازیابی امن پشتیبانی نمی‌شوند.');
                    }
                }
                if (! is_array($zipManifest['tables'] ?? null)) {
                    throw new RuntimeException('manifest دیتابیس فهرست جدول‌های معتبر ندارد.');
                }
                if (is_array($zipManifest['tables'])) {
                    $manifestTables = array_map('strval', array_keys($zipManifest['tables']));
                    $dumpTables = array_map('strval', array_keys($catalog['tables']));
                    sort($manifestTables);
                    sort($dumpTables);
                    if ($manifestTables !== $dumpTables) {
                        throw new RuntimeException('فهرست جدول‌های SQL با manifest بکاپ مطابقت ندارد.');
                    }
                    foreach ($zipManifest['tables'] as $tableName => $tableMeta) {
                        if (! is_array($tableMeta) || ! is_int($tableMeta['rows'] ?? null) || $tableMeta['rows'] < 0) {
                            throw new RuntimeException('شمار ردیف‌های جدول در manifest معتبر نیست.');
                        }
                        $catalog['tables'][$tableName]['rows'] = $tableMeta['rows'];
                    }
                }
            }
            $meta = ['admin_id' => $adminId, 'created_at' => time(), 'name' => basename($originalName), 'catalog' => $catalog];
            if (file_put_contents($directory.'/'.$token.'.json', json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
                throw new RuntimeException('ذخیره مشخصات فایل موقت ناموفق بود.');
            }
            @chmod($directory.'/'.$token.'.json', 0600);
        } catch (\Throwable $exception) {
            @unlink($path);
            @unlink($directory.'/'.$token.'.json');
            throw $exception;
        }

        self::prune();

        return ['token' => $token, 'catalog' => $catalog, 'name' => basename($originalName)];
    }

    public static function pending(string $token, int $adminId): ?array
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $directory = self::pendingDirectory();
        $path = $directory.'/'.$token.'.sql';
        $metaPath = $directory.'/'.$token.'.json';
        if (! is_file($path) || is_link($path) || filesize($path) > self::MAX_SQL_BYTES
            || ! is_file($metaPath) || is_link($metaPath) || filesize($metaPath) > 8 * 1024 * 1024) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($metaPath), true, 32);
        if (! is_array($meta) || (int) ($meta['admin_id'] ?? 0) !== $adminId
            || time() - (int) ($meta['created_at'] ?? 0) > self::PENDING_TTL) {
            self::discard($token);

            return null;
        }

        return [...$meta, 'path' => $path, 'token' => $token];
    }

    public static function discard(string $token): void
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $token)) {
            return;
        }
        $directory = self::pendingDirectory();
        @unlink($directory.'/'.$token.'.sql');
        @unlink($directory.'/'.$token.'.json');
    }

    /** @return array{tables:array<string,array{rows:int,bytes:int}>,statements:int} */
    public static function analyze(string $path): array
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        $header = file_get_contents($path, false, null, 0, 512);
        if (! is_string($header) || (! str_starts_with(ltrim($header), '-- Connectix database backup')
            && ! str_starts_with(ltrim($header), '-- Airoxnet full database backup'))) {
            throw new RuntimeException('سرآیند فایل با فرمت بکاپ Connectix یا v8 مطابقت ندارد.');
        }
        if (preg_match('/^--\s*Driver:\s*sqlite\b/im', $header)) {
            throw new RuntimeException('بکاپ SQLite قابل بازگردانی با این ابزار نیست؛ فقط MySQL/MariaDB پشتیبانی می‌شود.');
        }
        $tables = [];
        $statements = 0;
        foreach (self::statements($path) as [$sql, $line]) {
            $kind = self::kind($sql);
            if ($kind === null) {
                if (preg_match('/^(?:DELIMITER\b|DROP\s+(?:VIEW|TRIGGER|PROCEDURE|FUNCTION|EVENT)\b|CREATE\s+(?:OR\s+REPLACE\s+)?(?:VIEW|TRIGGER|PROCEDURE|FUNCTION|EVENT)\b)/i', ltrim($sql))) {
                    throw new RuntimeException('این بکاپ شامل View/Trigger/Routine/Event اجرایی نسخه v8 است. برای ایمنی، بازیابی این اشیای اجرایی در این نسخه پشتیبانی نمی‌شود؛ فقط جدول‌ها قابل بازیابی‌اند.');
                }
                throw new RuntimeException("دستور SQL غیرمجاز یا پشتیبانی‌نشده در خط {$line} است.");
            }
            $statements++;
            if (preg_match('/^(?:DROP\s+TABLE\s+IF\s+EXISTS|CREATE\s+TABLE|INSERT\s+INTO)\s+`((?:``|[^`])+)`/i', ltrim($sql), $match)) {
                $name = str_replace('``', '`', $match[1]);
                $tables[$name] ??= ['rows' => 0, 'bytes' => 0, 'dropped' => false, 'created' => false];
                $tables[$name]['bytes'] += strlen($sql);
                $statementType = strtoupper(strtok(ltrim($sql), " \t\r\n"));
                if ($statementType === 'DROP') {
                    if ($tables[$name]['dropped'] || $tables[$name]['created']) {
                        throw new RuntimeException('ترتیب DROP TABLE در بکاپ معتبر نیست.');
                    }
                    $tables[$name]['dropped'] = true;
                } elseif ($statementType === 'CREATE') {
                    if (! $tables[$name]['dropped'] || $tables[$name]['created']) {
                        throw new RuntimeException('هر جدول باید دقیقاً یک DROP و سپس یک CREATE داشته باشد.');
                    }
                    $tables[$name]['created'] = true;
                } elseif ($statementType === 'INSERT') {
                    if (! $tables[$name]['created']) {
                        throw new RuntimeException('INSERT جدول پیش از CREATE آن قرار گرفته است.');
                    }
                    $tables[$name]['rows'] += substr_count($sql, "),\n(") + 1;
                }
            }
        }
        if ($statements === 0 || $tables === []) {
            throw new RuntimeException('فایل بکاپ جدول قابل بازیابی ندارد.');
        }
        if (count($tables) > self::MAX_TABLES) {
            throw new RuntimeException('تعداد جدول‌های بکاپ از سقف ۵۰۰۰ بیشتر است.');
        }
        foreach ($tables as $name => $info) {
            if (! $info['dropped'] || ! $info['created']) {
                throw new RuntimeException('هر جدول در بکاپ باید DROP و CREATE کامل داشته باشد.');
            }
            if (! preg_match('/^[\pL\pN_$.-]{1,128}$/u', $name)) {
                throw new RuntimeException('نام جدول در بکاپ معتبر نیست.');
            }
            unset($tables[$name]['dropped'], $tables[$name]['created']);
        }
        ksort($tables, SORT_NATURAL | SORT_FLAG_CASE);

        return ['tables' => $tables, 'statements' => $statements];
    }

    /** Restore selected tables, taking and retaining a complete pre-restore dump first. */
    public static function restore(string $path, array $catalog, array $selected): array
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        $catalog = self::analyze($path);
        $pdo = DB::connection()->getPdo();
        if (DB::connection()->getDriverName() !== 'mysql') {
            throw new RuntimeException('بازگردانی دیتابیس فقط برای MySQL/MariaDB پشتیبانی می‌شود.');
        }
        $tables = array_fill_keys(array_keys($catalog['tables'] ?? []), true);
        foreach ($selected as $name) {
            if (! is_string($name) || ! isset($tables[$name])) {
                throw new RuntimeException('فهرست جدول‌های انتخاب‌شده با کاتالوگ بکاپ مطابقت ندارد.');
            }
        }
        $filter = array_fill_keys(array_values(array_unique($selected)), true);
        if ($filter === []) {
            throw new RuntimeException('حداقل یک جدول معتبر را انتخاب کنید.');
        }
        $before = array_map('strval', $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN));
        $placeholders = implode(',', array_fill(0, count($filter), '?'));
        $triggerCheck = $pdo->query('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() LIMIT 1');
        if ($triggerCheck->fetchColumn() !== false) {
            throw new RuntimeException('این دیتابیس Trigger دارد. چون تعریف Triggerها و وابستگی آن‌ها در snapshot فعلی ثبت نمی‌شود، Restore جدول‌ها متوقف شد.');
        }
        $viewCheck = $pdo->prepare("SELECT VIEW_NAME FROM information_schema.VIEW_TABLE_USAGE WHERE VIEW_SCHEMA = DATABASE() AND TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders}) LIMIT 1");
        $viewCheck->execute(array_keys($filter));
        if ($viewCheck->fetchColumn() !== false) {
            throw new RuntimeException('یک View موجود به جدول انتخاب‌شده وابسته است. چون تعریف View در snapshot و فایل Restore ثبت نمی‌شود، بازگردانی این جدول متوقف شد.');
        }
        if ($pdo->query('SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() LIMIT 1')->fetchColumn() !== false) {
            throw new RuntimeException('این دیتابیس Routine دارد و وابستگی‌های پویا از metadata قابل اثبات نیستند؛ Restore جدولی تا زمان تهیه snapshot کامل اشیای اجرایی مسدود است.');
        }
        if ($pdo->query('SELECT EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE() LIMIT 1')->fetchColumn() !== false) {
            throw new RuntimeException('این دیتابیس Event دارد و ممکن است هنگام Restore جدول‌ها را تغییر دهد؛ Restore تا زمان توقف و snapshot امن Eventها مسدود است.');
        }
        $foreignKeyCheck = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME IN ({$placeholders}) AND REFERENCED_TABLE_NAME IS NOT NULL AND REFERENCED_TABLE_NAME NOT IN ({$placeholders})) OR (REFERENCED_TABLE_NAME IN ({$placeholders}) AND TABLE_NAME NOT IN ({$placeholders}))) LIMIT 1");
        $foreignKeyCheck->execute([...array_keys($filter), ...array_keys($filter), ...array_keys($filter), ...array_keys($filter)]);
        if ($foreignKeyCheck->fetchColumn() !== false) {
            throw new RuntimeException('بین جدول‌های انتخاب‌شده و انتخاب‌نشده رابطه کلید خارجی وجود دارد. همه جدول‌های مرتبط را با هم انتخاب کنید تا داده یا محدودیت رابطه ناهماهنگ نشود.');
        }

        // The safety dump is created before the first statement that can mutate the DB.
        $snapshot = DbBackupAdminService::buildDump();
        $snapshotName = basename($snapshot);
        $snapshotSize = filesize($snapshot) ?: 0;
        try {
            $result = self::execute($pdo, $path, $filter);
            if (! $result['ok']) {
                $rollback = self::execute($pdo, $snapshot, $filter);
                if ($rollback['ok']) {
                    $rollback['ok'] = self::dropNewTables($pdo, array_keys($filter), $before);
                }
                $result['rolled_back'] = $rollback['ok'];
                $result['rollback_error'] = $rollback['ok'] ? null : 'بازگردانی نسخه ایمنی کامل نشد.';
                $result['snapshot'] = ['name' => $snapshotName, 'size' => $snapshotSize];

                return $result;
            }

            return [...$result, 'rolled_back' => null, 'snapshot' => ['name' => $snapshotName, 'size' => $snapshotSize]];
        } catch (\Throwable) {
            $rollback = self::execute($pdo, $snapshot, $filter);
            if ($rollback['ok']) {
                $rollback['ok'] = self::dropNewTables($pdo, array_keys($filter), $before);
            }

            return ['ok' => false, 'error' => 'بازگردانی ناموفق بود؛ '.($rollback['ok'] ? 'نسخه ایمنی بازیابی شد.' : 'بازیابی خودکار نسخه ایمنی نیز ناموفق بود.'), 'rolled_back' => $rollback['ok'], 'rollback_error' => $rollback['ok'] ? null : 'بازگردانی نسخه ایمنی کامل نشد.', 'snapshot' => ['name' => $snapshotName, 'size' => $snapshotSize]];
        }
    }

    private static function execute(\PDO $pdo, string $path, array $selected): array
    {
        $count = 0;
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $mode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $timeZone = (string) $pdo->query('SELECT @@SESSION.time_zone')->fetchColumn();
        $uniqueChecks = (int) $pdo->query('SELECT @@SESSION.unique_checks')->fetchColumn();
        $foreignKeyChecks = (int) $pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn();
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $pdo->exec('SET UNIQUE_CHECKS=0');
            foreach (self::statements($path) as [$sql]) {
                $kind = self::kind($sql);
                if ($kind === null) {
                    return ['ok' => false, 'error' => 'دستور SQL غیرمجاز شناسایی شد.', 'statements' => $count];
                }
                if ($kind === 'set') {
                    self::applySessionStatement($pdo, $sql);

                    continue;
                }
                if (! preg_match('/^(?:DROP\s+TABLE\s+IF\s+EXISTS|CREATE\s+TABLE|INSERT\s+INTO)\s+`((?:``|[^`])+)`/i', ltrim($sql), $match)) {
                    return ['ok' => false, 'error' => 'ساختار جدول در دستور SQL معتبر نیست.', 'statements' => $count];
                }
                $name = str_replace('``', '`', $match[1]);
                if (isset($selected[$name])) {
                    $pdo->exec($sql);
                    $count++;
                }
            }

            return ['ok' => true, 'statements' => $count, 'tables' => array_keys($selected)];
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'اجرای یک دستور SQL ناموفق بود.', 'statements' => $count];
        } finally {
            try {
                $pdo->exec('SET FOREIGN_KEY_CHECKS='.$foreignKeyChecks);
                $pdo->exec('SET UNIQUE_CHECKS='.$uniqueChecks);
                $pdo->exec('SET SESSION sql_mode='.$pdo->quote($mode));
                $pdo->exec('SET SESSION time_zone='.$pdo->quote($timeZone));
            } catch (\Throwable) {
            }
        }
    }

    private static function applySessionStatement(\PDO $pdo, string $sql): void
    {
        $sql = trim($sql);
        if (preg_match('/^SET\s+NAMES\s+utf8mb4$/i', $sql)) {
            $pdo->exec('SET NAMES utf8mb4');

            return;
        }
        if (preg_match("/^SET\\s+TIME_ZONE\\s*=\\s*'((?:''|[^'])*)'$/i", $sql, $match)) {
            $zone = str_replace("''", "'", $match[1]);
            if (preg_match('/^(?:SYSTEM|[+-](?:0\d|1[0-4]):[0-5]\d)$/i', $zone)) {
                $pdo->exec('SET SESSION time_zone='.$pdo->quote($zone));
            }

            return;
        }
        if (preg_match("/^SET\\s+SQL_MODE\\s*=\\s*'((?:''|[^'])*)'$/i", $sql, $match)) {
            $sqlMode = str_replace("''", "'", $match[1]);
            if (preg_match('/^[A-Z0-9_, -]{0,1024}$/i', $sqlMode)) {
                $pdo->exec('SET SESSION sql_mode='.$pdo->quote($sqlMode));
            }

            return;
        }
        if (preg_match('/^SET\s+(?:FOREIGN_KEY_CHECKS|UNIQUE_CHECKS)\s*=\s*[01]$/i', $sql)) {
            return;
        }

        throw new RuntimeException('تنظیم نشست SQL در بکاپ پشتیبانی نمی‌شود.');
    }

    private static function dropNewTables(\PDO $pdo, array $selected, array $before): bool
    {
        try {
            foreach (array_diff($selected, $before) as $createdTable) {
                $pdo->exec('DROP TABLE IF EXISTS `'.str_replace('`', '``', $createdTable).'`');
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Stream SQL without splitting semicolons inside quoted values. */
    private static function statements(string $path): \Generator
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('خواندن فایل SQL ناموفق بود.');
        }
        $buffer = '';
        $line = 1;
        $start = 1;
        $quote = null;
        $noBackslash = false;
        $skipCommentLine = false;
        $escapeNext = false;
        try {
            while (($row = fgets($handle, 65536)) !== false) {
                $endsLine = str_ends_with($row, "\n");
                if ($skipCommentLine) {
                    if ($endsLine) {
                        $skipCommentLine = false;
                        $line++;
                    }

                    continue;
                }
                if (trim($buffer) === '') {
                    $trimmed = ltrim($row);
                    if (trim($row) === '') {
                        if ($endsLine) {
                            $line++;
                        }

                        continue;
                    }
                    if (str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
                        $skipCommentLine = ! $endsLine;
                        if ($endsLine) {
                            $line++;
                        }
                        $buffer = '';

                        continue;
                    }
                }
                if (trim($buffer) === '' && preg_match('/^SET\s+SQL_MODE\s*=/i', ltrim($row))) {
                    $noBackslash = (bool) preg_match('/\bNO_BACKSLASH_ESCAPES\b/i', $row);
                }
                $length = strlen($row);
                for ($i = 0; $i < $length; $i++) {
                    $char = $row[$i];
                    if ($quote !== null) {
                        $buffer .= $char;
                        if ($escapeNext) {
                            $escapeNext = false;
                        } elseif ($char === '\\' && ! $noBackslash) {
                            if (isset($row[$i + 1])) {
                                $escaped = $row[++$i];
                                $buffer .= $escaped;
                                if ($escaped === "\n") {
                                    $line++;
                                }
                            } else {
                                $escapeNext = true;
                            }
                        } elseif ($char === $quote) {
                            if (($row[$i + 1] ?? '') === $quote) {
                                $buffer .= $row[++$i];
                            } else {
                                $quote = null;
                            }
                        }
                    } elseif ($char === "'" || $char === '"') {
                        if (trim($buffer) === '') {
                            $start = $line;
                        }
                        $buffer .= $char;
                        $quote = $char;
                    } elseif ($char === ';') {
                        yield [rtrim($buffer, "\r\n \t"), $start];
                        $buffer = '';
                    } else {
                        if (trim($buffer) === '' && ! ctype_space($char)) {
                            $start = $line;
                        }
                        $buffer .= $char;
                    }
                    if ($char === "\n") {
                        $line++;
                    }
                    if (strlen($buffer) > self::MAX_STATEMENT_BYTES) {
                        throw new RuntimeException("دستور SQL در خط {$start} از سقف ۶۴ مگابایت عبور کرد.");
                    }
                }
            }
            if (trim($buffer) !== '') {
                throw new RuntimeException('آخرین دستور SQL کامل نیست.');
            }
        } finally {
            fclose($handle);
        }
    }

    private static function kind(string $sql): ?string
    {
        $sql = ltrim($sql);
        if (preg_match('/^SET\s+(?:NAMES\b|TIME_ZONE\s*=|SQL_MODE\s*=|FOREIGN_KEY_CHECKS\s*=|UNIQUE_CHECKS\s*=)/i', $sql)) {
            return 'set';
        }
        if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+[`"][A-Za-z0-9_$.-]+[`"]\s*$/i', $sql)) {
            return 'table';
        }
        if (preg_match('/^CREATE\s+TABLE\s+[`"][A-Za-z0-9_$.-]+[`"]\s*\(/i', $sql)
            && ! preg_match('/\b(?:SELECT|INTO\s+OUTFILE|DATA\s+DIRECTORY|INDEX\s+DIRECTORY|CONNECTION)\b|ENGINE\s*=\s*FEDERATED|\/\*!/i', $sql)) {
            return 'table';
        }
        if (preg_match('/^INSERT\s+INTO\s+[`"][A-Za-z0-9_$.-]+[`"]\s*\([^)]*\)\s+VALUES\s*\(/i', $sql)
            && preg_match('/\bVALUES\s+(.+)$/is', $sql, $values)) {
            $literalOnly = preg_replace("/'(?:''|\\\\.|[^'])*'/s", '', $values[1]);
            if (is_string($literalOnly)
                && preg_match('/^(?:(?:NULL|CONVERT|USING|utf8mb4|0x[0-9a-f]+)|[0-9eE+.,()\\s-])+$/i', $literalOnly)) {
                return 'table';
            }
        }

        return null;
    }

    private static function prune(): void
    {
        foreach (glob(self::pendingDirectory().'/*') ?: [] as $file) {
            if (is_file($file) && ! is_link($file) && time() - (int) filemtime($file) > self::PENDING_TTL) {
                @unlink($file);
            }
        }
    }

    private static function safeZipEntry(string $name): bool
    {
        if ($name === '' || strlen($name) > 512 || str_contains($name, '//') || str_contains($name, '\\') || str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('/^[a-zA-Z]:/', $name)) {
            return false;
        }
        foreach (explode('/', rtrim($name, '/')) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }

        return true;
    }
}
