<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceProviderContract extends Model
{
    protected $fillable = ['assignment_id', 'contract_id', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(ServiceProviderAssignment::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('service_provider_contracts.is_active', true)
            ->whereExists(function ($subquery) {
                $subquery->selectRaw('1')->from('contracts')
                    ->join('service_provider_assignments', 'service_provider_assignments.association_id', '=', 'contracts.association_id')
                    ->whereColumn('contracts.id', 'service_provider_contracts.contract_id')
                    ->whereColumn('service_provider_assignments.id', 'service_provider_contracts.assignment_id')
                    ->where('contracts.status', '!=', 'draft');
            });
    }
}
