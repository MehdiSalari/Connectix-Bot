<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_sales_announcements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('gateway_order_id')->unique();
            $table->string('status', 16)->default('pending');
            $table->dateTime('attempted_at')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_sales_announcements');
    }
};
