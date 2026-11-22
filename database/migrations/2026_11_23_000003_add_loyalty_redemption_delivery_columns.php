<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('loyalty_redemptions') && ! Schema::hasColumn('loyalty_redemptions', 'delivered_code')) {
            Schema::table('loyalty_redemptions', function (Blueprint $table): void {
                $table->string('delivered_code', 120)->nullable()->after('code');
            });
        }

        if (Schema::hasTable('loyalty_points') && ! Schema::hasColumn('loyalty_points', 'user_note')) {
            Schema::table('loyalty_points', function (Blueprint $table): void {
                $table->string('user_note', 255)->nullable()->after('note');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('loyalty_points') && Schema::hasColumn('loyalty_points', 'user_note')) {
            Schema::table('loyalty_points', function (Blueprint $table): void {
                $table->dropColumn('user_note');
            });
        }

        if (Schema::hasTable('loyalty_redemptions') && Schema::hasColumn('loyalty_redemptions', 'delivered_code')) {
            Schema::table('loyalty_redemptions', function (Blueprint $table): void {
                $table->dropColumn('delivered_code');
            });
        }
    }
};
