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
        if (Schema::hasTable('extra_traffic_orders')) {
            return;
        }

        Schema::create('extra_traffic_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('request_key', 64)->unique('uq_extra_traffic_request');
            $table->string('chat_id', 64)->index('idx_extra_traffic_chat');
            $table->string('client_id', 64)->index('idx_extra_traffic_client');
            $table->unsignedInteger('pack_index');
            $table->decimal('gb', 10, 2);
            $table->unsignedBigInteger('bytes');
            $table->unsignedBigInteger('price');
            $table->string('status', 24)->default('processing');
            $table->unsignedBigInteger('debit_transaction_id')->nullable();
            $table->unsignedBigInteger('refund_transaction_id')->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at'], 'idx_extra_traffic_status_created');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('extra_traffic_orders') && DB::table('extra_traffic_orders')->exists()) {
            throw new RuntimeException('Cannot roll back extra traffic orders while purchase history exists.');
        }

        Schema::dropIfExists('extra_traffic_orders');
    }
};
