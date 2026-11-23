<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GuideItem extends Model
{
    protected $table = 'guide_items';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'buttons_json' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
