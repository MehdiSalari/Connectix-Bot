<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_local_service_operations') && ! Schema::hasColumn('admin_local_service_operations', 'pre_state')) {
            Schema::table('admin_local_service_operations', function (Blueprint $table): void {
                $table->json('pre_state')->nullable()->after('payload');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_local_service_operations') && Schema::hasColumn('admin_local_service_operations', 'pre_state')) {
            Schema::table('admin_local_service_operations', function (Blueprint $table): void {
                $table->dropColumn('pre_state');
            });
        }
    }
};
