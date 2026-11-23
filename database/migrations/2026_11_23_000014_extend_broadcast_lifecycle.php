<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Add the durable worker and schedule state used by the v8 broadcast engine. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcast_logs', function (Blueprint $table): void {
            $table->string('segment', 32)->default('all');
            $table->string('segment_label')->default('همه کاربران');
            $table->longText('payload')->nullable();
            $table->unsignedInteger('cursor_idx')->default(0);
            $table->timestamp('heartbeat_at')->nullable()->index();
            $table->string('worker_token', 32)->nullable()->index();
            $table->boolean('stop_requested')->default(false);
            $table->string('notify_chat_id')->nullable();
            $table->string('notify_title')->nullable();
            $table->boolean('notified')->default(false);
        });

        Schema::table('scheduled_broadcasts', function (Blueprint $table): void {
            $table->timestamp('claimed_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_broadcasts', function (Blueprint $table): void {
            $table->dropIndex(['claimed_at']);
            $table->dropColumn('claimed_at');
        });

        Schema::table('broadcast_logs', function (Blueprint $table): void {
            $table->dropIndex(['heartbeat_at']);
            $table->dropIndex(['worker_token']);
            $table->dropColumn([
                'segment', 'segment_label', 'payload', 'cursor_idx', 'heartbeat_at',
                'worker_token', 'stop_requested', 'notify_chat_id', 'notify_title', 'notified',
            ]);
        });
    }
};
