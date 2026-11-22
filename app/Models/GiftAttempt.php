<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GiftAttempt extends Model
{
    protected $table = 'gift_attempts';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['attempted_at' => 'datetime'];
    }
}
