<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExtraTrafficOrder extends Model
{
    public const PROCESSING = 'processing';

    public const APPLIED = 'applied';

    public const FAILED = 'failed';

    public const REFUNDED = 'refunded';

    public const MANUAL_REVIEW = 'manual_review';

    protected $table = 'extra_traffic_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'pack_index' => 'integer',
            'gb' => 'decimal:2',
            'bytes' => 'integer',
            'price' => 'integer',
            'debit_transaction_id' => 'integer',
            'refund_transaction_id' => 'integer',
        ];
    }
}
