<?php

declare(strict_types=1);

namespace App\Services\Features;

use App\Models\PanelSetting;
use App\Services\Panel\PanelSettingsService;
use App\Services\Telegram\TelegramService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Scheduled database backup (بکاپ دیتابیس).
 *
 * Port of the fork's DbBackupService, with two deliberate differences:
 *
 *  - no mysqldump dependency: MySQL uses a consistent repeatable-read
 *    snapshot and an unbuffered PDO cursor; SQLite uses a read transaction.
 *    The dump and its integrity manifest are kept in private local storage.
 *  - sendNow(?callable $sender) keeps a test seam; production defaults to the
 *    Telegram transport when a destination is configured.
 *
 * The installer uses SetupOperationLock for schema/environment mutations;
 * buildSetupSnapshot() shares this service's backup mutex before upgrades.
 *
 * Settings live in `panel_settings` under `db_backup_*` keys.
 */
class DbBackupAdminService
{
    private const BATCH_ROWS = 500;

    private const MAX_UPLOAD_BYTES = 49 * 1024 * 1024;

    private const RETAIN_BACKUPS = 3;

    public static function defaults(): array
    {
        return [
            'enabled' => '0',
            'frequency' => 'daily',
            'time' => '03:00',
            'weekday' => '1',
            'target' => 'admin_id',
            'custom_chat_id' => '',
            'last_sent_at' => '',
            'last_attempt_at' => '',
            'last_error' => '',
            'fail_count' => 0,
        ];
    }

    /** @return array<string, mixed> */
    public static function get(): array
    {
        $d = self::defaults();

        return [
            'enabled' => self::read('db_backup_enabled') === '1',
            'frequency' => self::read('db_backup_frequency') === 'weekly' ? 'weekly' : 'daily',
            'time' => preg_match('/^\d{2}:\d{2}$/', (string) self::read('db_backup_time'))
                ? (string) self::read('db_backup_time')
                : $d['time'],
            'weekday' => max(1, min(7, (int) (self::read('db_backup_weekday') ?? $d['weekday']))),
            'target' => in_array(self::read('db_backup_target'), ['admin_id', 'admin_id_2', 'admin_id_3', 'admin2', 'admin3', 'custom'], true)
                ? (string) self::read('db_backup_target')
                : $d['target'],
            'custom_chat_id' => preg_replace('/[^0-9\-]/', '', (string) self::read('db_backup_custom_chat_id')),
            'last_sent_at' => (string) (self::read('db_backup_last_sent_at') ?? ''),
            'last_attempt_at' => (string) (self::read('db_backup_last_attempt_at') ?? ''),
            'last_error' => (string) (self::read('db_backup_last_error') ?? ''),
            'fail_count' => max(0, (int) (self::read('db_backup_fail_count') ?? 0)),
        ];
    }

    public static function save(array $in): bool
    {
        $old = self::get();
        $time = trim((string) ($in['time'] ?? ''));
        $target = (string) ($in['target'] ?? 'admin_id');

        self::write('db_backup_enabled', ! empty($in['enabled']) ? '1' : '0');
        self::write('db_backup_frequency', ($in['frequency'] ?? '') === 'weekly' ? 'weekly' : 'daily');
        self::write('db_backup_time', preg_match('/^\d{2}:\d{2}$/', $time) ? $time : '03:00');
        self::write('db_backup_weekday', (string) max(1, min(7, (int) ($in['weekday'] ?? 1))));
        self::write('db_backup_target', in_array($target, ['admin_id', 'admin_id_2', 'admin_id_3', 'admin2', 'admin3', 'custom'], true) ? $target : 'admin_id');
        self::write('db_backup_custom_chat_id', preg_replace('/[^0-9\-]/', '', (string) ($in['custom_chat_id'] ?? '')));

        if (! empty($in['enabled']) && (! $old['enabled'] || $old['last_sent_at'] === '')) {
            // Match v8: enabling a schedule starts counting from now rather
            // than immediately replaying a slot that passed before activation.
            self::write('db_backup_last_sent_at', now('Asia/Tehran')->format('Y-m-d H:i:s'));
        }

        return true;
    }

    /**
     * Build the dump and hand it to $sender.
     *
     * @param  (callable(array{path: string, name: string, chat_id: ?string}): bool)|null  $sender
     * @return array{ok: bool, error: string|null, path: string|null}
     */
    public static function sendNow(?callable $sender = null): array
    {
        return self::withLock(fn (): array => self::sendLocked($sender, false));
    }

    /** @return array{ok: bool, error: string|null, path: string|null} */
    private static function sendLocked(?callable $sender, bool $scheduled): array
    {
        try {
            $path = self::buildDump();
        } catch (\Throwable $e) {
            self::rememberAttempt(self::safeError($e), false, $scheduled);

            return ['ok' => false, 'error' => self::safeError($e), 'path' => null];
        }

        $chatId = self::targetChatId();

        if ($sender === null) {
            if ($chatId !== null) {
                $sender = static function (array $payload): bool {
                    if (filesize($payload['path']) > self::MAX_UPLOAD_BYTES) {
                        throw new \RuntimeException('حجم فایل از محدودیت ارسال تلگرام بیشتر است.');
                    }
                    app(TelegramService::class)->sendMultipart(
                        'sendDocument',
                        (string) $payload['chat_id'],
                        'document',
                        $payload['path'],
                        ['caption' => 'Connectix database backup — '.$payload['name']],
                    );

                    return true;
                };
            } else {
                $error = 'ارسال انجام نشد: شناسه چت مقصد بکاپ تنظیم نشده است.';
                self::rememberAttempt($error, false, $scheduled);

                return ['ok' => false, 'error' => $error, 'path' => $path];
            }
        }

        $ok = false;
        $error = null;
        try {
            $ok = (bool) $sender([
                'path' => $path,
                'name' => basename($path),
                'chat_id' => $chatId,
            ]);
        } catch (\Throwable $e) {
            $error = self::safeError($e);
        }

        if (! $ok) {
            $error ??= 'ارسال ناموفق بود.';
        }

        self::rememberAttempt($ok ? '' : (string) $error, $ok, $scheduled);

        return ['ok' => $ok, 'error' => $ok ? null : $error, 'path' => $path];
    }

    /**
     * Is the scheduled backup due right now?
     *
     * Port of the fork's `DbBackupService::isDue` — the same "most recent
     * scheduled slot that is <= now" arithmetic, evaluated on Tehran time
     * (the fork ran with a Tehran PHP default timezone; this app runs UTC).
     * The latest-slot trick is what makes a missed cron run or a server
     * outage catch up instead of silently skipping a whole day/week.
     */
    public static function isDue(?Carbon $now = null): bool
    {
        $settings = self::get();

        if (! $settings['enabled']) {
            return false;
        }

        $nowTehran = ($now ?? now('Asia/Tehran'))->setTimezone('Asia/Tehran');
        [$hour, $minute] = array_map('intval', explode(':', $settings['time']));

        $slot = $nowTehran->copy()->setTime($hour, $minute, 0);

        if ($settings['frequency'] === 'weekly') {
            $diff = (((int) $nowTehran->format('N')) - (int) $settings['weekday'] + 7) % 7;
            if ($diff > 0) {
                $slot->subDays($diff);
            }
            if ($slot->gt($nowTehran)) {
                $slot->subDays(7);
            }
        } elseif ($slot->gt($nowTehran)) {
            $slot->subDay();
        }

        if ($settings['last_sent_at'] === '') {
            return true;
        }

        try {
            $last = Carbon::parse($settings['last_sent_at'], 'Asia/Tehran');
        } catch (\Throwable) {
            return true;
        }

        return $last->lt($slot);
    }

    /**
     * The scheduler entry point (fork: cron/db_backup_cron.php — fires every
     * 15 minutes and lets isDue() decide). When due, builds the dump and
     * uploads it to the configured target chat through the bot.
     *
     * @param  callable|null  $sender  receives path/name/chat_id; defaults to
     *                                 a Telegram sendDocument to the target.
     * @return array{ok: bool, skipped: bool, error: string|null, path: string|null}
     */
    public static function runDue(?callable $sender = null): array
    {
        $sender ??= function (array $payload): bool {
            if (filesize($payload['path']) > self::MAX_UPLOAD_BYTES) {
                throw new \RuntimeException('حجم فایل از محدودیت ارسال تلگرام بیشتر است.');
            }
            $response = app(TelegramService::class)->sendMultipart(
                'sendDocument',
                $payload['chat_id'],
                'document',
                $payload['path'],
                ['caption' => 'Connectix database backup — '.$payload['name']],
            );

            return (bool) ($response['ok'] ?? false);
        };

        return self::withLock(function () use ($sender): array {
            $settings = self::get();
            if (! self::isDue() || self::inBackoff($settings)) {
                return ['ok' => false, 'skipped' => true, 'error' => null, 'path' => null];
            }

            $result = self::sendLocked($sender, true);
            $result['skipped'] = false;

            return $result;
        });
    }

    /** Where the dump lands: storage/app/backups/database-<ts>.sql. */
    public static function directory(): string
    {
        $dir = (string) config('setup.database_backup_directory', storage_path('app/backups'));
        if (is_link($dir)) {
            throw new \RuntimeException('مسیر ذخیره بکاپ نباید پیوند نمادین باشد.');
        }
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (! is_dir($dir) || ! is_writable($dir)) {
            throw new \RuntimeException('پوشه بکاپ قابل استفاده نیست.');
        }
        @chmod($dir, 0700);

        return $dir;
    }

    /**
     * SELECT-based INSERT dump of every table. No shell, no mysqldump.
     */
    public static function buildDump(): string
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $pdo = $connection->getPdo();

        $dir = self::directory();
        if (! is_writable($dir)) {
            throw new \RuntimeException('پوشه بکاپ قابل نوشتن نیست.');
        }

        $path = $dir.'/database-'.now('Asia/Tehran')->format('Ymd-His').'-'.bin2hex(random_bytes(4)).'.sql';

        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('ساخت فایل بکاپ ممکن نشد.');
        }

        @chmod($path, 0600);
        $manifest = ['format' => 2, 'driver' => $driver, 'generated_at' => now('Asia/Tehran')->toIso8601String(), 'tables' => [], 'warnings' => []];
        $transactionStarted = false;
        $originalIsolation = null;
        try {
            if ($driver === 'mysql') {
                if (! $pdo->inTransaction()) {
                    try {
                        $originalIsolation = (string) $pdo->query('SELECT @@SESSION.transaction_isolation')->fetchColumn();
                    } catch (\Throwable) {
                        $originalIsolation = (string) $pdo->query('SELECT @@SESSION.tx_isolation')->fetchColumn();
                    }
                    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
                    $transactionStarted = true;
                }
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                $manifest['server_version'] = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
                $manifest['database'] = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            } elseif ($driver === 'sqlite') {
                if (! $pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $transactionStarted = true;
                }
                $manifest['server_version'] = (string) $pdo->query('SELECT sqlite_version()')->fetchColumn();
            } else {
                throw new \RuntimeException('نوع دیتابیس برای بکاپ پشتیبانی نمی‌شود.');
            }

            $omittedInventory = self::omittedObjects($driver);
            $manifest['omitted_objects'] = $omittedInventory['objects'];
            foreach ($omittedInventory['warnings'] as $warning) {
                $manifest['warnings'][] = $warning;
            }
            $omittedCounts = [];
            foreach ($manifest['omitted_objects'] as $type => $names) {
                $omittedCounts[] = $type.'='.($names === null ? 'unknown' : count($names));
            }
            $omittedNames = array_filter($manifest['omitted_objects'], static fn ($names): bool => is_array($names) && $names !== []);
            if ($omittedNames !== []) {
                $manifest['warnings'][] = 'Non-table database objects are not included in this dump: '.implode(', ', $omittedCounts).'.';
            }

            fwrite($handle, "-- Connectix database backup\n-- Generated: ".now('Asia/Tehran')->format('Y-m-d H:i:s')."\n-- Driver: {$driver}\n-- Snapshot: ".($driver === 'mysql' ? 'REPEATABLE READ' : 'SQLite read transaction')."\n-- Omitted objects (not included): ".implode('; ', $omittedCounts)."\n-- Warning: only base tables are included; views, triggers, routines and events are not restored.\n\n");
            foreach (self::tables() as $table) {
                self::dumpTable($handle, $table, $manifest);
            }
            fwrite($handle, "\n-- end of backup\n");
            if (! fflush($handle)) {
                throw new \RuntimeException('نوشتن فایل بکاپ کامل نشد.');
            }
            fclose($handle);
            $handle = null;
            if ($transactionStarted) {
                $pdo->commit();
                $transactionStarted = false;
            }
            clearstatcache(true, $path);
            $dumpSize = filesize($path);
            $dumpHash = hash_file('sha256', $path);
            clearstatcache(true, $path);
            if (! is_int($dumpSize) || ! is_string($dumpHash)
                || filesize($path) !== $dumpSize
                || ! hash_equals($dumpHash, (string) hash_file('sha256', $path))) {
                throw new \RuntimeException('اعتبارسنجی یکپارچگی فایل بکاپ ناموفق بود.');
            }
            $manifest['dump'] = ['size' => $dumpSize, 'sha256' => $dumpHash];
            $manifestPath = $path.'.manifest.json';
            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (! is_string($manifestJson) || file_put_contents($manifestPath, $manifestJson, LOCK_EX) === false) {
                throw new \RuntimeException('ذخیره manifest بکاپ ناموفق بود.');
            }
            @chmod($manifestPath, 0600);
            self::pruneBackups();

            if (! is_file($path) || filesize($path) === 0) {
                throw new \RuntimeException('فایل بکاپ خالی است.');
            }

            return $path;
        } catch (\Throwable $e) {
            if ($transactionStarted && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            @unlink($path);
            @unlink($path.'.manifest.json');
            throw $e;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($driver === 'mysql') {
                try {
                    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                } catch (\Throwable) {
                }
                if ($originalIsolation !== null) {
                    $isolation = strtoupper(str_replace('_', '-', trim($originalIsolation)));
                    if (in_array($isolation, ['READ-UNCOMMITTED', 'READ-COMMITTED', 'REPEATABLE-READ', 'SERIALIZABLE'], true)) {
                        try {
                            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL '.$isolation);
                        } catch (\Throwable) {
                        }
                    }
                }
            }
        }
    }

    /** Build a setup snapshot under the same lock used by scheduled/manual backups. */
    public static function buildSetupSnapshot(): string
    {
        $result = self::withLock(static fn (): array => ['ok' => true, 'path' => self::buildDump()]);

        if (! ($result['ok'] ?? false) || ! is_string($result['path'] ?? null)) {
            throw new \RuntimeException((string) ($result['error'] ?? 'A database backup is already running.'));
        }

        return $result['path'];
    }

    /**
     * @return list<string>
     */
    public static function tables(): array
    {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'sqlite') {
            $rows = $connection->select(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
            );

            return array_map(static fn ($row): string => (string) $row->name, $rows);
        }

        try {
            $rows = $connection->select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        } catch (\Throwable $e) {
            $rows = $connection->select('SHOW TABLES');
        }

        $tables = [];
        foreach ($rows as $row) {
            $values = array_values((array) $row);
            if ($values !== []) {
                $tables[] = (string) $values[0];
            }
        }

        return $tables;
    }

    /** Inventory database objects omitted from the table-only SQL dump. Null means inventory failed. */
    private static function omittedObjects(string $driver): array
    {
        $objects = ['views' => [], 'triggers' => [], 'routines' => [], 'events' => []];
        $warnings = [];
        $queries = $driver === 'mysql'
            ? [
                'views' => static function (): array {
                    $rows = DB::select("SHOW FULL TABLES WHERE Table_type = 'VIEW'");

                    return array_map(static fn ($row): string => (string) array_values((array) $row)[0], $rows);
                },
                'triggers' => static function (): array {
                    $rows = DB::select('SHOW TRIGGERS');

                    return array_values(array_filter(array_map(static fn ($row): string => (string) ($row->Trigger ?? ''), $rows)));
                },
                'routines' => static function (): array {
                    $rows = DB::select('SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() ORDER BY ROUTINE_NAME');

                    return array_map(static fn ($row): string => (string) $row->ROUTINE_NAME, $rows);
                },
                'events' => static function (): array {
                    $rows = DB::select('SELECT EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE() ORDER BY EVENT_NAME');

                    return array_map(static fn ($row): string => (string) $row->EVENT_NAME, $rows);
                },
            ]
            : [
                'views' => static function (): array {
                    $rows = DB::select("SELECT name FROM sqlite_master WHERE type = 'view' ORDER BY name");

                    return array_map(static fn ($row): string => (string) $row->name, $rows);
                },
                'triggers' => static function (): array {
                    $rows = DB::select("SELECT name FROM sqlite_master WHERE type = 'trigger' ORDER BY name");

                    return array_map(static fn ($row): string => (string) $row->name, $rows);
                },
                'routines' => static fn (): array => [],
                'events' => static fn (): array => [],
            ];

        foreach ($queries as $type => $query) {
            try {
                $objects[$type] = $query();
            } catch (\Throwable) {
                $objects[$type] = null;
                $warnings[] = "Could not inventory omitted database object type: {$type}.";
            }
        }

        return ['objects' => $objects, 'warnings' => $warnings];
    }

    /** Latest private dump manifest, used to show omitted objects in the admin UI. */
    public static function latestManifest(): ?array
    {
        try {
            $files = glob(self::directory().'/database-*.sql.manifest.json') ?: [];
        } catch (\Throwable) {
            return null;
        }
        usort($files, static fn (string $left, string $right): int => (filemtime($right) ?: 0) <=> (filemtime($left) ?: 0));
        $path = $files[0] ?? null;
        if (! is_string($path) || ! is_file($path) || is_link($path) || filesize($path) > 8 * 1024 * 1024) {
            return null;
        }
        $manifest = json_decode((string) file_get_contents($path), true, 32);
        if (! is_array($manifest)) {
            return null;
        }

        return ['name' => basename($path), 'omitted_objects' => $manifest['omitted_objects'] ?? [], 'warnings' => $manifest['warnings'] ?? []];
    }

    /**
     * @param  resource  $handle
     */
    private static function dumpTable($handle, string $table, array &$manifest): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $pdo = $connection->getPdo();
        $quoted = self::quoteIdentifier($table, $driver);

        fwrite($handle, "-- ----------------------------\n-- Table: {$table}\n-- ----------------------------\n");

        $generated = [];
        $binary = [];
        if ($driver === 'mysql') {
            try {
                $create = $connection->select("SHOW CREATE TABLE {$quoted}");
                $createRow = array_values((array) ($create[0] ?? []));
                if (count($createRow) > 1) {
                    fwrite($handle, 'DROP TABLE IF EXISTS '.$quoted.";\n".(string) $createRow[1].";\n\n");
                } else {
                    throw new \RuntimeException("تعریف جدول {$table} برگردانده نشد.");
                }
                foreach ($connection->select("SHOW COLUMNS FROM {$quoted}") as $column) {
                    $extra = (string) ($column->Extra ?? '');
                    if (preg_match('/(VIRTUAL|STORED) GENERATED/i', $extra)) {
                        $generated[] = (string) $column->Field;
                    }
                    if (preg_match('/^(tinyblob|mediumblob|longblob|blob|varbinary|binary|bit)\\b/i', (string) $column->Type)) {
                        $binary[] = (string) $column->Field;
                    }
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException("ساختار جدول {$table} قابل خواندن نیست.", 0, $e);
            }
        } else {
            $create = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name=?");
            $create->execute([$table]);
            $sql = $create->fetchColumn();
            if (is_string($sql) && $sql !== '') {
                fwrite($handle, 'DROP TABLE IF EXISTS '.$quoted.";\n".$sql.";\n\n");
            }
        }

        if ($driver === 'mysql') {
            $columns = array_values(array_filter(array_map(static fn ($c): string => (string) $c->Field, $connection->select("SHOW COLUMNS FROM {$quoted}")), static fn (string $c): bool => ! in_array($c, $generated, true)));
        } else {
            $columns = [];
            foreach ($connection->select("PRAGMA table_info({$quoted})") as $column) {
                $name = (string) $column->name;
                $columns[] = $name;
                if (preg_match('/(BLOB|BINARY)/i', (string) $column->type)) {
                    $binary[] = $name;
                }
            }
        }
        $colList = implode(',', array_map(static fn (string $c): string => self::quoteIdentifier($c, $driver), $columns));
        $expected = (int) $pdo->query("SELECT COUNT(*) FROM {$quoted}")->fetchColumn();
        $manifest['tables'][$table] = ['expected_rows' => $expected, 'rows' => 0];
        $consistent = true;
        if ($driver === 'mysql') {
            $engineQuery = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $engineQuery->execute([$table]);
            $engine = (string) ($engineQuery->fetchColumn() ?: 'unknown');
            if (strcasecmp($engine, 'InnoDB') !== 0) {
                $consistent = false;
                $manifest['warnings'][] = "Table {$table} uses {$engine}; the transaction cannot guarantee a consistent row snapshot for this engine.";
            }
        }
        if ($generated !== []) {
            $manifest['warnings'][] = "Generated columns omitted from {$table}: ".implode(', ', $generated);
        }
        if ($columns === []) {
            return;
        }

        $batch = [];
        $written = 0;
        if ($driver === 'mysql') {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }
        $statement = $pdo->query("SELECT {$colList} FROM {$quoted}");
        try {
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $values = [];
                foreach ($row as $index => $v) {
                    $column = $columns[$index] ?? '';
                    if ($v === null) {
                        $values[] = 'NULL';
                    } elseif (in_array($column, $binary, true)) {
                        $values[] = $driver === 'sqlite'
                            ? "X'".bin2hex((string) $v)."'"
                            : ((string) $v === '' ? "''" : '0x'.bin2hex((string) $v));
                    } else {
                        $values[] = self::literal($v, $pdo, $driver);
                    }
                }
                $batch[] = '('.implode(',', $values).')';
                $written++;

                if (count($batch) >= self::BATCH_ROWS) {
                    fwrite($handle, "INSERT INTO {$quoted} ({$colList}) VALUES\n".implode(",\n", $batch).";\n");
                    $batch = [];
                }
            }
        } finally {
            $statement->closeCursor();
            if ($driver === 'mysql') {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            }
        }

        if ($batch !== []) {
            fwrite($handle, "INSERT INTO {$quoted} ({$colList}) VALUES\n".implode(",\n", $batch).";\n");
        }

        fwrite($handle, "\n");
        $manifest['tables'][$table]['rows'] = $written;
        if ($written !== $expected) {
            if ($consistent) {
                throw new \RuntimeException("بکاپ ناقص است: جدول {$table} انتظار {$expected} ردیف داشت و {$written} ردیف نوشته شد.");
            }
            $manifest['warnings'][] = "Row count changed while dumping non-transactional table {$table}: expected {$expected}, wrote {$written}.";
        }
    }

    private static function literal(mixed $value, PDO $pdo, string $driver): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($driver === 'mysql') {
            // Hex avoids SQL_MODE/NO_BACKSLASH_ESCAPES differences entirely.
            return 'CONVERT(0x'.bin2hex((string) $value).' USING utf8mb4)';
        }

        return $pdo->quote((string) $value) ?: "''";
    }

    private static function quoteIdentifier(string $identifier, string $driver): string
    {
        return $driver === 'sqlite'
            ? '"'.str_replace('"', '""', $identifier).'"'
            : '`'.str_replace('`', '``', $identifier).'`';
    }

    private static function withLock(callable $callback): array
    {
        $lockPath = self::directory().'/.db-backup.lock';
        $handle = @fopen($lockPath, 'c');
        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            return ['ok' => false, 'skipped' => true, 'error' => 'عملیات بکاپ دیگری در حال اجرا است.', 'path' => null];
        }
        @chmod($lockPath, 0600);
        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function backoffSeconds(?array $settings = null): int
    {
        $failures = max(1, (int) (($settings ?? self::get())['fail_count'] ?? 1));

        return min(21600, 900 * (2 ** min($failures - 1, 5)));
    }

    private static function inBackoff(array $settings): bool
    {
        if ($settings['last_error'] === '' || $settings['last_attempt_at'] === '') {
            return false;
        }
        try {
            $last = Carbon::parse($settings['last_attempt_at'], 'Asia/Tehran');
        } catch (\Throwable) {
            return false;
        }

        return $last->diffInSeconds(now('Asia/Tehran')) < self::backoffSeconds($settings);
    }

    private static function pruneBackups(): void
    {
        $files = glob(self::directory().'/database-*.sql') ?: [];
        usort($files, static fn (string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));
        foreach (array_slice($files, self::RETAIN_BACKUPS) as $old) {
            @unlink($old);
            @unlink($old.'.manifest.json');
        }
    }

    private static function safeError(\Throwable $error): string
    {
        // Driver exceptions can contain SQL, connection strings and credentials.
        return 'عملیات بکاپ ناموفق بود.';
    }

    public static function targetChatId(?array $c = null): ?string
    {
        $c = $c ?? self::get();

        if ($c['target'] === 'custom') {
            return $c['custom_chat_id'] !== '' ? $c['custom_chat_id'] : null;
        }

        $key = match ($c['target']) {
            'admin_id_2', 'admin2' => 'admin_id_2',
            'admin_id_3', 'admin3' => 'admin_id_3',
            default => 'admin_id',
        };

        $id = PanelSetting::query()->where('setting_key', $key)->value('setting_value');
        if ($id === null || $id === '') {
            $ids = app(PanelSettingsService::class)->adminIds();

            if ($ids === []) {
                return null;
            }
            $index = match ($key) {
                'admin_id_2' => 1,
                'admin_id_3' => 2,
                default => 0,
            };

            return $ids[$index] ?? ($ids[0] ?? null);
        }

        return (string) $id;
    }

    private static function rememberAttempt(string $error, bool $sent = false, bool $scheduled = false): void
    {
        self::write('db_backup_last_attempt_at', now('Asia/Tehran')->format('Y-m-d H:i:s'));
        self::write('db_backup_last_error', $error);

        if ($scheduled) {
            $failures = max(0, (int) (self::read('db_backup_fail_count') ?? 0));
            self::write('db_backup_fail_count', (string) ($sent ? 0 : $failures + 1));
        }

        if ($sent && $scheduled) {
            self::write('db_backup_last_sent_at', now('Asia/Tehran')->format('Y-m-d H:i:s'));
        }
    }

    private static function read(string $key): ?string
    {
        return PanelSetting::query()->where('setting_key', $key)->value('setting_value');
    }

    private static function write(string $key, string $value): void
    {
        PanelSetting::query()->updateOrInsert(
            ['setting_key' => $key],
            ['setting_value' => $value]
        );
    }
}
