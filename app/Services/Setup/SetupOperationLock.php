<?php

declare(strict_types=1);

namespace App\Services\Setup;

use RuntimeException;

/** A process-wide filesystem lock shared by environment writes and migrations. */
final class SetupOperationLock
{
    /**
     * Run one setup mutation while holding the installation lock.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|false False means another setup mutation currently owns the lock.
     */
    public function run(callable $callback): mixed
    {
        $directory = storage_path('framework/cache/data');

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The setup lock directory could not be created.');
        }

        if (is_link($directory)) {
            throw new RuntimeException('The setup lock directory must not be a symbolic link.');
        }

        $name = (string) config('setup.lock', 'connectix:setup');
        if ($name === '') {
            throw new RuntimeException('The setup lock name is not configured.');
        }

        $path = $directory.'/setup-'.hash('sha256', $name).'.lock';
        if (is_link($path)) {
            throw new RuntimeException('The setup lock file must not be a symbolic link.');
        }
        $handle = @fopen($path, 'c');

        if ($handle === false) {
            throw new RuntimeException('The setup lock file could not be opened.');
        }

        @chmod($path, 0600);

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
