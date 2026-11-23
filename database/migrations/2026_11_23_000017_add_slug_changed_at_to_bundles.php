<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bundles') && ! Schema::hasColumn('bundles', 'slug_changed_at')) {
            Schema::table('bundles', function (Blueprint $table): void {
                $table->timestamp('slug_changed_at')->nullable()->after('slug');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bundles') && Schema::hasColumn('bundles', 'slug_changed_at')) {
            Schema::table('bundles', function (Blueprint $table): void {
                $table->dropColumn('slug_changed_at');
            });
        }
    }
};
