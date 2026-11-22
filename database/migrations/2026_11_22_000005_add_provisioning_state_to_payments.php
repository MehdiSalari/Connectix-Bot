<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        $hasStatus = Schema::hasColumn('payments', 'provisioning_status');
        $hasStage = Schema::hasColumn('payments', 'provisioning_stage');
        $hasStartedAt = Schema::hasColumn('payments', 'provisioning_started_at');
        $hasCompletedAt = Schema::hasColumn('payments', 'provisioning_completed_at');
        $hasAttempts = Schema::hasColumn('payments', 'provisioning_attempts');
        $hasError = Schema::hasColumn('payments', 'provisioning_error');

        Schema::table('payments', function (Blueprint $table) use (
            $hasStatus,
            $hasStage,
            $hasStartedAt,
            $hasCompletedAt,
            $hasAttempts,
            $hasError,
        ): void {
            if (! $hasStatus) {
                $table->string('provisioning_status', 24)->default('pending');
            }
            if (! $hasStage) {
                $table->string('provisioning_stage', 24)->default('none');
            }
            if (! $hasStartedAt) {
                $table->dateTime('provisioning_started_at')->nullable();
            }
            if (! $hasCompletedAt) {
                $table->dateTime('provisioning_completed_at')->nullable();
            }
            if (! $hasAttempts) {
                $table->unsignedInteger('provisioning_attempts')->default(0);
            }
            if (! $hasError) {
                $table->text('provisioning_error')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        $columns = array_values(array_filter([
            Schema::hasColumn('payments', 'provisioning_status') ? 'provisioning_status' : null,
            Schema::hasColumn('payments', 'provisioning_stage') ? 'provisioning_stage' : null,
            Schema::hasColumn('payments', 'provisioning_started_at') ? 'provisioning_started_at' : null,
            Schema::hasColumn('payments', 'provisioning_completed_at') ? 'provisioning_completed_at' : null,
            Schema::hasColumn('payments', 'provisioning_attempts') ? 'provisioning_attempts' : null,
            Schema::hasColumn('payments', 'provisioning_error') ? 'provisioning_error' : null,
        ]));

        if ($columns !== []) {
            Schema::table('payments', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
