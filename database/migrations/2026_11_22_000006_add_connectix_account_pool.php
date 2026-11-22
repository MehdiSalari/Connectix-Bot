<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('panels') && ! Schema::hasColumn('panels', 'priority')) {
            Schema::table('panels', function (Blueprint $table): void {
                $table->integer('priority')->default(0);
            });
        }

        if (! Schema::hasTable('connectix_owner')) {
            Schema::create('connectix_owner', function (Blueprint $table): void {
                $table->string('client_id', 100)->primary();
                $table->unsignedBigInteger('panel_id')->index();
                $table->timestamps();
            });
        }

        // One-time, encrypted import of the old single-token configuration.
        // Keep the environment value untouched as an emergency fallback, but
        // prefer the persisted account pool once this row exists.
        $legacyToken = trim((string) config('connectix_bot.connectix.token', ''));
        if (
            $legacyToken !== ''
            && Schema::hasTable('panels')
            && DB::table('panels')->where('type', 'connectix')->doesntExist()
        ) {
            $legacyPanelId = DB::table('panels')->insertGetId([
                'name' => 'Legacy Seller Account',
                'type' => 'connectix',
                'base_url' => rtrim((string) config('connectix_bot.connectix.base_url', 'https://seller-api.connectix.vip/externel/v1'), '/'),
                'username' => null,
                'secret' => Crypt::encryptString($legacyToken),
                'extra' => json_encode(['legacy_config_seed' => true], JSON_THROW_ON_ERROR),
                'is_active' => true,
                'priority' => 0,
                'created_at' => now(),
            ]);

            // Existing Laravel clients were created through the single legacy
            // token, so pin them to the imported seller before any secondary
            // account is added (client ids are not guaranteed globally unique).
            if (Schema::hasTable('clients') && Schema::hasColumn('clients', 'id')) {
                DB::table('clients')->select('id')->orderBy('id')->chunk(500, function ($clients) use ($legacyPanelId): void {
                    $now = now();
                    $owners = $clients->map(fn (object $client): array => [
                        'client_id' => (string) $client->id,
                        'panel_id' => (int) $legacyPanelId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all();

                    if ($owners !== []) {
                        DB::table('connectix_owner')->insertOrIgnore($owners);
                    }
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('connectix_owner') && DB::table('connectix_owner')->exists()) {
            throw new RuntimeException('Cannot roll back Connectix seller accounts while client ownership mappings still exist.');
        }

        if (Schema::hasTable('panels')) {
            $connectixPanels = DB::table('panels')->where('type', 'connectix')->get(['id', 'extra']);
            $seededIds = [];

            foreach ($connectixPanels as $panel) {
                $extra = is_array($panel->extra) ? $panel->extra : json_decode((string) $panel->extra, true);
                if (is_array($extra) && ! empty($extra['legacy_config_seed'])) {
                    $seededIds[] = (int) $panel->id;
                }
            }

            $customAccounts = $seededIds === []
                ? $connectixPanels->count()
                : $connectixPanels->whereNotIn('id', $seededIds)->count();
            if ($customAccounts > 0) {
                throw new RuntimeException('Cannot roll back while administrator-managed Connectix seller accounts still exist.');
            }

            if ($seededIds !== []) {
                DB::table('panels')->whereIn('id', $seededIds)->delete();
            }
        }

        Schema::dropIfExists('connectix_owner');

        if (Schema::hasTable('panels') && Schema::hasColumn('panels', 'priority')) {
            Schema::table('panels', function (Blueprint $table): void {
                $table->dropColumn('priority');
            });
        }
    }
};
