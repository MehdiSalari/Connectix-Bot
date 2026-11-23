<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminLocalServiceOperation extends Model
{
    public const PROCESSING = 'processing';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const MANUAL_REVIEW = 'manual_review';

    public const MANUAL_DELIVERY = 'manual_delivery';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'pre_state' => 'array',
            'amount' => 'integer',
            'debit_transaction_id' => 'integer',
            'refund_transaction_id' => 'integer',
            'processing_started_at' => 'datetime',
            'resolved_at' => 'datetime',
            'resolved_by' => 'integer',
        ];
    }
}
