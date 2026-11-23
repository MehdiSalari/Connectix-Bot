<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BroadcastLifecycleMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_down_removes_broadcast_lifecycle_indexes_before_their_columns(): void
    {
        $this->assertTrue(Schema::hasColumn('broadcast_logs', 'worker_token'));
        $this->assertTrue(Schema::hasColumn('scheduled_broadcasts', 'claimed_at'));

        $migration = require database_path('migrations/2026_11_23_000014_extend_broadcast_lifecycle.php');
        $migration->down();

        $this->assertFalse(Schema::hasColumn('broadcast_logs', 'worker_token'));
        $this->assertFalse(Schema::hasColumn('broadcast_logs', 'heartbeat_at'));
        $this->assertFalse(Schema::hasColumn('scheduled_broadcasts', 'claimed_at'));
    }
}
