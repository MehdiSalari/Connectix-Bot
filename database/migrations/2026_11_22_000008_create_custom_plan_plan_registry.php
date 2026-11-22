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
        Schema::create('custom_plan_plan_registry', function (Blueprint $table): void {
            $table->id();
            $table->string('request_key', 64)->unique();
            $table->string('tier', 32);
            $table->decimal('traffic_gb', 10, 2);
            $table->unsignedInteger('days');
            $table->unsignedInteger('devices');
            $table->unsignedBigInteger('seller_panel_id')->nullable()->index();
            $table->string('seller_plan_id', 100)->nullable()->index();
            $table->string('plan_title', 255)->nullable();
            $table->boolean('created_by_builder')->default(false);
            $table->string('status', 24)->default('creating')->index();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('custom_plan_plan_registry')) {
            $createdIds = DB::table('custom_plan_plan_registry')
                ->where('created_by_builder', true)
                ->whereNotNull('seller_plan_id')
                ->pluck('seller_plan_id')
                ->all();

            if ($createdIds !== [] && Schema::hasTable('payments')) {
                $referenced = DB::table('payments')->whereIn('plan_id', $createdIds)->exists();
                if ($referenced) {
                    throw new RuntimeException('Cannot roll back custom plan registry while payments reference builder-created seller plans.');
                }
            }

            if (DB::table('custom_plan_plan_registry')->where('created_by_builder', true)->exists()) {
                throw new RuntimeException('Cannot roll back custom plan registry while builder-created seller plans may still exist remotely.');
            }
        }

        Schema::dropIfExists('custom_plan_plan_registry');
    }
};
