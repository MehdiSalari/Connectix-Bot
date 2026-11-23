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
        if (Schema::hasTable('local_plans') && ! Schema::hasColumn('local_plans', 'is_custom')) {
            Schema::table('local_plans', fn (Blueprint $table) => $table->boolean('is_custom')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('local_plans') && Schema::hasColumn('local_plans', 'is_custom')) {
            if (DB::table('local_plans')->where('is_custom', true)->exists()) {
                throw new RuntimeException('Cannot remove the custom-plan marker while generated local plans exist.');
            }

            Schema::table('local_plans', fn (Blueprint $table) => $table->dropColumn('is_custom'));
        }
    }
};
