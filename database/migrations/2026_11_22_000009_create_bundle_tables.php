<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * v8 multi-panel plan mapping and bundle lifecycle tables.
 *
 * External panel operations are tracked separately from the member's display
 * state. A worker that dies in `creating`/`renewing` is moved to manual review;
 * it must never blindly repeat the external mutation.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('plan_panels')) {
            Schema::create('plan_panels', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('plan_id');
                $table->unsignedBigInteger('panel_id');
                $table->string('label', 100)->default('');
                $table->unsignedInteger('sort_order')->default(0);
                $table->unique(['plan_id', 'panel_id'], 'uq_plan_panels_plan_panel');
                $table->index(['panel_id', 'plan_id'], 'idx_plan_panels_panel_plan');
            });
        }

        if (! Schema::hasTable('bundles')) {
            Schema::create('bundles', function (Blueprint $table): void {
                $table->id();
                $table->string('token', 64)->unique('uq_bundles_token');
                $table->string('slug', 40)->nullable()->unique('uq_bundles_slug');
                $table->string('username', 40);
                $table->string('chat_id', 64)->default('');
                $table->unsignedBigInteger('plan_id');
                $table->unsignedBigInteger('primary_panel_id');
                $table->string('plan_title', 190)->default('');
                $table->unsignedBigInteger('total_bytes')->default(0);
                $table->unsignedBigInteger('expire_ts')->default(0);
                $table->unsignedInteger('devices')->default(1);
                $table->string('status', 12)->default('active');
                $table->unsignedBigInteger('used_bytes')->default(0);
                $table->unsignedBigInteger('last_sync')->default(0);
                $table->mediumText('cache_body')->nullable();
                $table->unsignedBigInteger('cache_at')->default(0);
                $table->timestamps();
                $table->index(['status', 'last_sync'], 'idx_bundles_status_sync');
                $table->index(['chat_id', 'id'], 'idx_bundles_owner');
            });
        }

        if (! Schema::hasTable('bundle_members')) {
            Schema::create('bundle_members', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('bundle_id');
                $table->unsignedBigInteger('panel_id');
                $table->string('remote_key', 120)->nullable();
                $table->string('state', 20)->default('pending');
                $table->boolean('needs_renew')->default(false);
                $table->unsignedBigInteger('used_bytes')->default(0);
                $table->string('sub_url', 600)->nullable();
                $table->string('last_error', 255)->nullable();
                $table->unsignedBigInteger('last_try')->default(0);
                $table->unsignedInteger('tries')->default(0);
                $table->unsignedBigInteger('limit_bytes')->default(0);
                $table->boolean('is_off')->default(false);
                $table->string('pending_operation', 24)->nullable();
                $table->timestamp('operation_started_at')->nullable();
                $table->unsignedInteger('operation_attempts')->default(0);
                $table->text('operation_error')->nullable();
                $table->timestamps();
                $table->unique(['bundle_id', 'panel_id'], 'uq_bundle_member');
                $table->index(['state', 'last_try'], 'idx_bundle_member_retry');
                $table->index(['panel_id', 'remote_key'], 'idx_bundle_member_remote');
            });
        }
    }

    public function down(): void
    {
        foreach (['bundle_members', 'bundles', 'plan_panels'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Cannot roll back {$table} while multi-panel configuration or service data still exists.");
            }
        }

        Schema::dropIfExists('bundle_members');
        Schema::dropIfExists('bundles');
        Schema::dropIfExists('plan_panels');
    }
};
