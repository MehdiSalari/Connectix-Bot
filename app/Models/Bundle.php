<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bundle extends Model
{
    protected $table = 'bundles';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'payment_id' => 'integer',
            'primary_panel_id' => 'integer',
            'total_bytes' => 'integer',
            'expire_ts' => 'integer',
            'devices' => 'integer',
            'used_bytes' => 'integer',
            'last_sync' => 'integer',
            'cache_at' => 'integer',
            'slug_changed_at' => 'datetime',
        ];
    }

    public function members(): HasMany
    {
        return $this->hasMany(BundleMember::class, 'bundle_id')->orderBy('id');
    }
}
