<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderService extends Model
{
    public const CATEGORIES = ['facilities', 'cleaning', 'landscape', 'general', 'cameras', 'gates'];
    public const BILLING = ['included', 'fixed', 'quote'];
    public const BILLING_UNITS = ['visit', 'device', 'job', 'month'];

    protected $fillable = [
        'assignment_id', 'contract_id', 'name', 'category', 'billing', 'price', 'billing_unit',
        'response_hours', 'target_hours', 'frequency', 'scope', 'acceptance', 'exclusions', 'is_active',
    ];

    protected $casts = ['price' => 'decimal:2', 'is_active' => 'boolean'];

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(ServiceProviderAssignment::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function scopeWithContractAccess(Builder $query): Builder
    {
        return $query->where(fn (Builder $scope) => $scope->whereNull('provider_services.contract_id')
            ->orWhereExists(ServiceProviderContract::enabled()->selectRaw('1')
                ->whereColumn('service_provider_contracts.assignment_id', 'provider_services.assignment_id')
                ->whereColumn('service_provider_contracts.contract_id', 'provider_services.contract_id')->toBase()));
    }

    public function scopeBookable(Builder $query): Builder
    {
        $today = now('Asia/Riyadh')->toDateString();

        return $query->where('is_active', true)->withContractAccess()
            ->whereHas('assignment', fn (Builder $grant) => $grant->enabled()->permitting('requests.manage'))
            ->where(fn (Builder $scope) => $scope->whereNull('provider_services.contract_id')->orWhereHas('contract',
                fn (Builder $contract) => $contract->where('status', 'active')
                    ->where(fn (Builder $starts) => $starts->whereNull('start_date')->orWhereDate('start_date', '<=', $today))
                    ->where(fn (Builder $ends) => $ends->whereNull('end_date')->orWhereDate('end_date', '>=', $today))));
    }
}
