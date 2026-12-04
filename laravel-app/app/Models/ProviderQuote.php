<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderQuote extends Model
{
    protected $fillable = ['amount', 'scope', 'status', 'reviewed_by', 'reviewed_at', 'decision_note'];

    protected $casts = ['amount' => 'decimal:2', 'reviewed_at' => 'datetime'];

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(ProviderWorkOrder::class, 'provider_work_order_id');
    }
}
