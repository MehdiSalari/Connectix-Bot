<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GiftCode extends Model
{
    public const ACTIVE = 'active';

    public const PROCESSING = 'processing';

    public const MANUAL_REVIEW = 'manual_review';

    public const REDEEMED = 'redeemed';

    public const CANCELLED = 'cancelled';

    protected $table = 'gift_codes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'expires_at' => 'datetime',
            'refunded_at' => 'datetime',
            'redeemed_at' => 'datetime',
            'processing_started_at' => 'datetime',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lte(now());
    }
}
