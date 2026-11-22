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
        if (Schema::hasTable('auto_renew_rules')) {
            return;
        }

        Schema::create('auto_renew_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('client_id', 100)->unique('uq_auto_renew_client');
            $table->string('chat_id', 64)->index('idx_auto_renew_chat');
            $table->string('plan_id', 100);
            $table->boolean('enabled')->default(true);
            $table->string('state', 24)->default('active');
            $table->unsignedBigInteger('next_check')->default(0);
            $table->unsignedBigInteger('last_ok')->default(0);
            $table->unsignedBigInteger('last_notice')->default(0);
            $table->unsignedInteger('fails')->default(0);
            $table->string('last_result', 190)->default('');
            $table->unsignedBigInteger('current_payment_id')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamps();
            $table->index(['enabled', 'state', 'next_check'], 'idx_auto_renew_due');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('auto_renew_rules') && DB::table('auto_renew_rules')->exists()) {
            throw new RuntimeException('Cannot roll back auto-renew rules while customer settings exist.');
        }

        Schema::dropIfExists('auto_renew_rules');
    }
};
