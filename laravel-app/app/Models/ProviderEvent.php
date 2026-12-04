<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderEvent extends Model
{
    protected $fillable = ['event', 'note', 'read_at', 'mail_status', 'mail_recipient', 'mailed_at'];

    protected $casts = ['read_at' => 'datetime', 'mailed_at' => 'datetime'];

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(ProviderWorkOrder::class, 'provider_work_order_id');
    }
}
