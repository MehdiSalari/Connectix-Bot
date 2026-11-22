<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutoRenewRule extends Model
{
    protected $table = 'auto_renew_rules';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'next_check' => 'integer',
            'last_ok' => 'integer',
            'last_notice' => 'integer',
            'fails' => 'integer',
            'current_payment_id' => 'integer',
            'processing_started_at' => 'datetime',
        ];
    }
}
