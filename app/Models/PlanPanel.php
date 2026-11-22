<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlanPanel extends Model
{
    protected $table = 'plan_panels';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'panel_id' => 'integer',
            'sort_order' => 'integer',
        ];
    }
}
