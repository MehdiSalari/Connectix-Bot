<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cross-worker replay protection for inbound bank SMS webhooks.
 *
 * The fingerprint is unique only for the five-minute matching window. The
 * expiry is pruned by SmsPaymentService, allowing a genuinely new transfer
 * with an identical normalized message after that window.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sms_payment_dedupes')) {
            Schema::create('sms_payment_dedupes', function (Blueprint $table): void {
                $table->char('fingerprint', 64)->primary();
                $table->timestamp('expires_at')->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_payment_dedupes');
    }
};
