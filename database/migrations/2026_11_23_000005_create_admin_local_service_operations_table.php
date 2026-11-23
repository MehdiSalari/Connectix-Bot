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
        if (Schema::hasTable('admin_local_service_operations')) {
            return;
        }

        Schema::create('admin_local_service_operations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_key')->unique('uq_admin_local_service_request');
            $table->string('operation', 24);
            $table->string('state', 24)->default('processing');
            $table->string('chat_id', 64)->nullable()->index('idx_admin_local_service_chat');
            $table->string('client_id', 100)->nullable()->index('idx_admin_local_service_client');
            $table->string('username', 80)->nullable();
            $table->json('payload')->nullable();
            $table->unsignedBigInteger('amount')->default(0);
            $table->unsignedBigInteger('debit_transaction_id')->nullable();
            $table->unsignedBigInteger('refund_transaction_id')->nullable();
            $table->text('error')->nullable();
            $table->string('resolution', 24)->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamps();
            $table->index(['state', 'created_at'], 'idx_admin_local_service_state');
            $table->index(['chat_id', 'operation', 'state'], 'idx_admin_local_service_chat_operation');
            $table->index(['client_id', 'state'], 'idx_admin_local_service_client_state');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_local_service_operations') && DB::table('admin_local_service_operations')->exists()) {
            throw new RuntimeException('Cannot roll back admin local service operations while operation history exists.');
        }

        Schema::dropIfExists('admin_local_service_operations');
    }
};
