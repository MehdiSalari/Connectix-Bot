<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Durable mapping for custom requests to existing or builder-created seller plans. */
class CustomPlanPlan extends Model
{
    protected $table = 'custom_plan_plan_registry';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'traffic_gb' => 'decimal:2',
            'days' => 'integer',
            'devices' => 'integer',
            'seller_panel_id' => 'integer',
            'created_by_builder' => 'boolean',
        ];
    }
}
