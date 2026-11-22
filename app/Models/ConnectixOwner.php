<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConnectixOwner extends Model
{
    protected $table = 'connectix_owner';

    protected $primaryKey = 'client_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public function panel(): BelongsTo
    {
        return $this->belongsTo(Panel::class, 'panel_id');
    }
}
