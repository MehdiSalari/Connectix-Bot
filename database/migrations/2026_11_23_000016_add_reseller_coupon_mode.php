<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('resellers', 'coupon_mode')) {
            Schema::table('resellers', function (Blueprint $table): void {
                $table->boolean('coupon_mode')->nullable()->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('resellers', 'coupon_mode')) {
            Schema::table('resellers', function (Blueprint $table): void {
                $table->dropColumn('coupon_mode');
            });
        }
    }
};
