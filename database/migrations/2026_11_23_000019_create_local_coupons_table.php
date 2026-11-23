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
        if (Schema::hasTable('local_coupons')) {
            return;
        }

        Schema::create('local_coupons', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 100)->unique();
            $table->integer('per_cent')->nullable();
            $table->unsignedBigInteger('amount')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('start_at', 19)->nullable();
            $table->string('end_at', 19)->nullable();
            $table->text('plan_ids')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
        });

        // Preserve coupons created by the earlier Laravel JSON-backed draft
        // while adopting the v8 relational schema. The JSON setting is left in
        // place as a recovery copy; the relational table becomes authoritative.
        if (Schema::hasTable('panel_settings')) {
            $raw = DB::table('panel_settings')->where('setting_key', 'local_coupons')->value('setting_value');
            $legacy = is_string($raw) ? json_decode($raw, true) : null;

            foreach (is_array($legacy) ? $legacy : [] as $coupon) {
                if (! is_array($coupon)) {
                    continue;
                }

                $code = trim((string) ($coupon['code'] ?? ''));
                if (preg_match('/^[A-Za-z0-9_\-]{3,40}$/', $code) !== 1) {
                    continue;
                }

                $kind = ($coupon['kind'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
                $value = max(0, (int) ($coupon['value'] ?? 0));
                $plans = $coupon['plan_ids'] ?? null;

                DB::table('local_coupons')->insertOrIgnore([
                    'code' => $code,
                    'per_cent' => $kind === 'percent' ? $value : null,
                    'amount' => $kind === 'fixed' ? $value : null,
                    'is_active' => (bool) ($coupon['is_active'] ?? false),
                    'start_at' => $coupon['starts_at'] ?? null,
                    'end_at' => $coupon['ends_at'] ?? null,
                    'plan_ids' => is_array($plans) && $plans !== [] ? json_encode(array_values($plans), JSON_UNESCAPED_UNICODE) : null,
                    'note' => mb_substr(trim((string) ($coupon['note'] ?? '')), 0, 255),
                    'created_at' => now(),
                ]);

                $limit = (int) ($coupon['max_uses'] ?? 0);
                if ($limit > 0 && Schema::hasTable('coupon_restrictions')) {
                    DB::table('coupon_restrictions')->updateOrInsert(
                        ['coupon_code' => $code],
                        ['usage_limit' => $limit, 'updated_at' => now()],
                    );
                }
            }
        }
    }

    public function down(): void
    {
        // This is a data-bearing v8 table and may predate Laravel's migration
        // history. Preserve it on rollback rather than deleting administrator
        // coupons from an existing installation.
    }
};
