<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gateway_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('gateway_orders', 'extra_url')) {
                $table->text('extra_url')->nullable();
            }

            if (! Schema::hasColumn('gateway_orders', 'payable_toman')) {
                $table->bigInteger('payable_toman')->nullable();
            }

            if (! Schema::hasColumn('gateway_orders', 'gateway_expires_at')) {
                $table->dateTime('gateway_expires_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        // This migration is intentionally additive and supports databases
        // where some of these columns may predate the migration. Without a
        // per-column ownership record, dropping them here could destroy
        // existing provider data. Nullable leftovers are backward compatible.
    }
};
