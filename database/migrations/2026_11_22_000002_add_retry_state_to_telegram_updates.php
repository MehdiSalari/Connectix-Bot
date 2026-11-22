<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_updates', function (Blueprint $table): void {
            if (! Schema::hasColumn('telegram_updates', 'status')) {
                // Rows from the old claim-before-handle implementation are
                // conservatively treated as processed; only new/retried rows
                // enter PROCESSING after the application update.
                $table->string('status', 16)->default('PROCESSED');
            }

            if (! Schema::hasColumn('telegram_updates', 'attempts')) {
                $table->unsignedSmallInteger('attempts')->default(1);
            }

            if (! Schema::hasColumn('telegram_updates', 'processed_at')) {
                $table->timestamp('processed_at')->nullable();
            }

            if (! Schema::hasColumn('telegram_updates', 'failed_at')) {
                $table->timestamp('failed_at')->nullable();
            }

            if (! Schema::hasColumn('telegram_updates', 'last_error')) {
                $table->string('last_error', 255)->nullable();
            }
        });

        DB::table('telegram_updates')
            ->whereNull('processed_at')
            ->update(['processed_at' => DB::raw('handled_at')]);
    }

    public function down(): void
    {
        // This migration is intentionally additive. Existing installations
        // may already contain part of the retry schema; dropping a column
        // here could erase retry history or pre-existing operational data.
    }
};
