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
        if (Schema::hasTable('bundles') && ! Schema::hasColumn('bundles', 'payment_id')) {
            Schema::table('bundles', function (Blueprint $table): void {
                $table->unsignedBigInteger('payment_id')->nullable()->unique('uq_bundles_payment');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bundles') && Schema::hasColumn('bundles', 'payment_id') && DB::table('bundles')->whereNotNull('payment_id')->exists()) {
            throw new RuntimeException('Cannot remove bundle payment links while payment recovery references exist.');
        }

        if (Schema::hasTable('bundles') && Schema::hasColumn('bundles', 'payment_id')) {
            Schema::table('bundles', function (Blueprint $table): void {
                $table->dropUnique('uq_bundles_payment');
                $table->dropColumn('payment_id');
            });
        }
    }
};
