<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderVisit extends Model
{
    protected $fillable = ['reference', 'scheduled_at', 'team', 'status', 'notes'];

    protected $casts = ['scheduled_at' => 'datetime'];

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(ProviderWorkOrder::class, 'provider_work_order_id');
    }
}
