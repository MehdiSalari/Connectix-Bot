<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('winback_logs') && ! Schema::hasColumn('winback_logs', 'cycle_key')) {
            Schema::table('winback_logs', function (Blueprint $table): void {
                $table->string('cycle_key', 20)->nullable()->index();
            });
        }

        if (Schema::hasTable('winback_sent')) {
            Schema::table('winback_sent', function (Blueprint $table): void {
                if (! Schema::hasColumn('winback_sent', 'winback_log_id')) {
                    $table->unsignedBigInteger('winback_log_id')->nullable()->index();
                }
                if (! Schema::hasColumn('winback_sent', 'sent_at')) {
                    $table->timestamp('sent_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('winback_logs') && Schema::hasColumn('winback_logs', 'cycle_key')) {
            Schema::table('winback_logs', function (Blueprint $table): void {
                $table->dropIndex(['cycle_key']);
                $table->dropColumn('cycle_key');
            });
        }
        if (Schema::hasTable('winback_sent')) {
            Schema::table('winback_sent', function (Blueprint $table): void {
                if (Schema::hasColumn('winback_sent', 'winback_log_id')) {
                    $table->dropIndex(['winback_log_id']);
                    $table->dropColumn('winback_log_id');
                }
                if (Schema::hasColumn('winback_sent', 'sent_at')) {
                    $table->dropColumn('sent_at');
                }
            });
        }
    }
};
