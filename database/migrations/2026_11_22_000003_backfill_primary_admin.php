<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admins') || ! Schema::hasColumn('admins', 'is_primary')) {
            return;
        }

        $hasPrimary = DB::table('admins')->where('is_primary', true)->exists();

        if ($hasPrimary) {
            return;
        }

        $firstAdminId = DB::table('admins')->orderBy('id')->value('id');

        if ($firstAdminId !== null) {
            DB::table('admins')->where('id', $firstAdminId)->update([
                'is_primary' => true,
                'role' => 'admin',
            ]);
        }
    }

    public function down(): void
    {
        // The primary marker protects the installation's root administrator.
        // Rolling it back would silently remove the only super-admin identity.
    }
};
