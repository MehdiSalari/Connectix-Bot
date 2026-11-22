<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BundleMember extends Model
{
    protected $table = 'bundle_members';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'bundle_id' => 'integer',
            'panel_id' => 'integer',
            'needs_renew' => 'boolean',
            'used_bytes' => 'integer',
            'last_try' => 'integer',
            'tries' => 'integer',
            'limit_bytes' => 'integer',
            'is_off' => 'boolean',
            'operation_attempts' => 'integer',
            'operation_started_at' => 'datetime',
        ];
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class, 'bundle_id');
    }
}
