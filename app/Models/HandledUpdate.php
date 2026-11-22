<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\LogRedaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One Telegram update with retryable processing state, keyed by `update_id`.
 *
 * A PROCESSING row suppresses concurrent deliveries, PROCESSED rows are
 * idempotent no-ops, and FAILED/stale PROCESSING rows may be retried.
 *
 * @property int $update_id
 */
class HandledUpdate extends Model
{
    protected $table = 'telegram_updates';

    protected $primaryKey = 'update_id';

    protected $keyType = 'int';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'handled_at' => 'datetime',
            'processed_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /**
     * Record the update and report whether it is new.
     *
     * A row lock and primary key ensure only one concurrent delivery owns the
     * handler. Failed updates and processing rows stale for five minutes can
     * be reclaimed by Telegram's retry delivery.
     */
    public static function claim(int $updateId): bool
    {
        if ($updateId <= 0) {
            return true;
        }

        return DB::transaction(function () use ($updateId): bool {
            $record = static::query()->whereKey($updateId)->lockForUpdate()->first();

            if ($record === null) {
                $inserted = static::query()->insertOrIgnore([
                    'update_id' => $updateId,
                    'handled_at' => now(),
                    'status' => 'PROCESSING',
                    'attempts' => 1,
                ]);

                if ($inserted > 0) {
                    return true;
                }

                $record = static::query()->whereKey($updateId)->lockForUpdate()->first();
            }

            if ($record === null || $record->status === 'PROCESSED') {
                return false;
            }

            if ($record->status === 'PROCESSING' && $record->handled_at !== null
                && $record->handled_at->gt(now()->subMinutes(5))) {
                return false;
            }

            $record->forceFill([
                'status' => 'PROCESSING',
                'attempts' => ((int) $record->attempts) + 1,
                'handled_at' => now(),
                'failed_at' => null,
                'last_error' => null,
            ])->save();

            return true;
        });
    }

    public static function markProcessed(int $updateId): void
    {
        static::query()->whereKey($updateId)->update([
            'status' => 'PROCESSED',
            'processed_at' => now(),
            'failed_at' => null,
            'last_error' => null,
        ]);
    }

    public static function markFailed(int $updateId, Throwable $exception): void
    {
        static::query()->whereKey($updateId)->where('status', 'PROCESSING')->update([
            'status' => 'FAILED',
            'failed_at' => now(),
            'last_error' => mb_substr(LogRedaction::mask($exception::class.': '.$exception->getMessage()), 0, 255),
        ]);
    }
}
