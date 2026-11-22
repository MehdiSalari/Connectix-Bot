<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bundles') && Schema::hasColumn('bundles', 'status')) {
            Schema::table('bundles', function (Blueprint $table): void {
                $table->string('status', 20)->default('active')->change();
            });
        }
    }

    public function down(): void
    {
        // Deliberately keep the wider column: a manual_review row must never
        // be truncated by rollback while an operator is investigating it.
    }
};
