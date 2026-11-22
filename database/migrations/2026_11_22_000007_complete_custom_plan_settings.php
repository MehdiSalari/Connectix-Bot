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
        if (Schema::hasTable('custom_plan_settings')) {
            $columns = [
                'days_options' => fn (Blueprint $table) => $table->text('days_options')->nullable(),
                'special_active' => fn (Blueprint $table) => $table->boolean('special_active')->nullable(),
                'eco_active' => fn (Blueprint $table) => $table->boolean('eco_active')->nullable(),
                'price_per_gb_eco' => fn (Blueprint $table) => $table->decimal('price_per_gb_eco', 12, 0)->nullable(),
                'price_per_day_eco' => fn (Blueprint $table) => $table->decimal('price_per_day_eco', 12, 0)->nullable(),
                'auto_provision' => fn (Blueprint $table) => $table->boolean('auto_provision')->nullable(),
                'match_tolerance' => fn (Blueprint $table) => $table->unsignedInteger('match_tolerance')->nullable(),
                'auto_create_panel' => fn (Blueprint $table) => $table->integer('auto_create_panel')->nullable(),
                'auto_create_panel_eco' => fn (Blueprint $table) => $table->integer('auto_create_panel_eco')->nullable(),
            ];

            foreach ($columns as $column => $definition) {
                if (! Schema::hasColumn('custom_plan_settings', $column)) {
                    Schema::table('custom_plan_settings', $definition);
                }
            }

            DB::table('custom_plan_settings')->whereNull('days_options')->update(['days_options' => '[7,14,30,60,90,180,270,360]']);
            DB::table('custom_plan_settings')->whereNull('special_active')->update(['special_active' => true]);
            DB::table('custom_plan_settings')->whereNull('eco_active')->update(['eco_active' => true]);
            DB::table('custom_plan_settings')->whereNull('price_per_gb_eco')->update([
                'price_per_gb_eco' => DB::raw('ROUND(price_per_gb * 0.7)'),
            ]);
            DB::table('custom_plan_settings')->whereNull('price_per_day_eco')->update([
                'price_per_day_eco' => DB::raw('ROUND(price_per_day * 0.7)'),
            ]);
            DB::table('custom_plan_settings')->whereNull('auto_provision')->update(['auto_provision' => true]);
            DB::table('custom_plan_settings')->whereNull('match_tolerance')->update(['match_tolerance' => 50]);
            DB::table('custom_plan_settings')->whereNull('auto_create_panel')->update(['auto_create_panel' => 0]);
            DB::table('custom_plan_settings')->whereNull('auto_create_panel_eco')->update(['auto_create_panel_eco' => 0]);
        }

        if (Schema::hasTable('payments')) {
            if (! Schema::hasColumn('payments', 'custom_gb')) {
                Schema::table('payments', fn (Blueprint $table) => $table->decimal('custom_gb', 10, 2)->nullable());
            }
            if (! Schema::hasColumn('payments', 'custom_days')) {
                Schema::table('payments', fn (Blueprint $table) => $table->unsignedInteger('custom_days')->nullable());
            }
            if (! Schema::hasColumn('payments', 'custom_group')) {
                Schema::table('payments', fn (Blueprint $table) => $table->string('custom_group', 32)->nullable());
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'custom_gb')
            && DB::table('payments')->whereNotNull('custom_gb')->exists()) {
            throw new RuntimeException('Cannot roll back custom-plan fields while custom-plan payment records exist.');
        }

        if (Schema::hasTable('payments')) {
            $paymentColumns = array_values(array_filter(['custom_gb', 'custom_days', 'custom_group'], fn (string $column): bool => Schema::hasColumn('payments', $column)));
            if ($paymentColumns !== []) {
                Schema::table('payments', fn (Blueprint $table) => $table->dropColumn($paymentColumns));
            }
        }

        if (Schema::hasTable('custom_plan_settings')) {
            $settingsColumns = array_values(array_filter([
                'days_options', 'special_active', 'eco_active', 'price_per_gb_eco', 'price_per_day_eco',
                'auto_provision', 'match_tolerance', 'auto_create_panel', 'auto_create_panel_eco',
            ], fn (string $column): bool => Schema::hasColumn('custom_plan_settings', $column)));
            if ($settingsColumns !== []) {
                Schema::table('custom_plan_settings', fn (Blueprint $table) => $table->dropColumn($settingsColumns));
            }
        }
    }
};
