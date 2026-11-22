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
        if (! Schema::hasTable('gift_codes')) {
            Schema::create('gift_codes', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 20)->unique('uq_gift_codes_code');
                $table->string('purchase_key', 80)->nullable()->unique('uq_gift_codes_purchase_key');
                $table->string('plan_id', 64);
                $table->string('plan_title', 255)->nullable();
                $table->unsignedBigInteger('price')->default(0);
                $table->string('source', 10)->default('user');
                $table->string('buyer_chat_id', 64)->nullable();
                $table->string('note', 255)->nullable();
                $table->string('message', 255)->nullable();
                $table->string('status', 24)->default('active');
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('refunded_at')->nullable();
                $table->string('redeemed_by', 64)->nullable();
                $table->timestamp('redeemed_at')->nullable();
                $table->string('client_id', 100)->nullable();
                $table->uuid('redeem_token')->nullable()->unique('uq_gift_codes_redeem_token');
                $table->string('provisioning_stage', 24)->default('none');
                $table->text('provisioning_error')->nullable();
                $table->timestamp('processing_started_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'expires_at'], 'idx_gift_codes_status_expiry');
                $table->index(['buyer_chat_id', 'source', 'id'], 'idx_gift_codes_buyer');
                $table->index(['redeemed_by', 'status'], 'idx_gift_codes_redeemer');
            });
        }

        if (! Schema::hasTable('gift_attempts')) {
            Schema::create('gift_attempts', function (Blueprint $table): void {
                $table->id();
                $table->string('chat_id', 64);
                $table->timestamp('attempted_at');
                $table->index(['chat_id', 'attempted_at'], 'idx_gift_attempts_rate_limit');
            });
        }
    }

    public function down(): void
    {
        if ((Schema::hasTable('gift_codes') && DB::table('gift_codes')->exists())
            || (Schema::hasTable('gift_attempts') && DB::table('gift_attempts')->exists())) {
            throw new RuntimeException('Cannot roll back gift tables while gift records or redemption attempts exist.');
        }

        Schema::dropIfExists('gift_attempts');
        Schema::dropIfExists('gift_codes');
    }
};
