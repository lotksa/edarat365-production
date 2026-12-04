<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ProviderWorkOrder extends Model
{
    public const CLOSED_STATUSES = ['completed', 'closed', 'cancelled'];
    public const STAGES = ['new', 'ready', 'scheduled', 'progress', 'awaiting', 'completed', 'cancelled'];

    protected $fillable = [
        'assignment_id', 'maintenance_request_id', 'provider_service_id', 'contract_id',
        'reference', 'source', 'service_scope', 'billing', 'price', 'respond_by', 'due_at', 'responded_at', 'escalated_at',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'respond_by' => 'datetime',
        'due_at' => 'datetime',
        'responded_at' => 'datetime',
        'escalated_at' => 'datetime',
    ];

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(ServiceProviderAssignment::class);
    }

    public function maintenance(): BelongsTo
    {
        return $this->belongsTo(MaintenanceRequest::class, 'maintenance_request_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(ProviderService::class, 'provider_service_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(ProviderVisit::class);
    }

    public function scheduledVisits(): HasMany
    {
        return $this->visits()->where('status', 'scheduled');
    }

    public function quote(): HasOne
    {
        return $this->hasOne(ProviderQuote::class)->latestOfMany();
    }

    public function events(): HasMany
    {
        return $this->hasMany(ProviderEvent::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(ProviderRequestFile::class);
    }

    public function scopeAccessible(Builder $query, int $providerId, string $permission = 'requests.view'): Builder
    {
        return $query->whereHas('assignment', fn (Builder $grant) => $grant->enabled()
                ->where('service_provider_id', $providerId)->permitting($permission))
            ->whereHas('maintenance')->withContractAccess();
    }

    public function scopeWithContractAccess(Builder $query): Builder
    {
        return $query->where(fn (Builder $scope) => $scope->whereNull('provider_work_orders.contract_id')
            ->orWhereExists(ServiceProviderContract::enabled()->selectRaw('1')
                ->whereColumn('service_provider_contracts.assignment_id', 'provider_work_orders.assignment_id')
                ->whereColumn('service_provider_contracts.contract_id', 'provider_work_orders.contract_id')->toBase()));
    }

    public function scopeInStage(Builder $query, string $stage): Builder
    {
        $statuses = match ($stage) {
            'progress' => ['in_progress'],
            'completed' => ['completed', 'closed'],
            'cancelled' => ['cancelled'],
            default => ['open', 'on_hold'],
        };
        $query->whereHas('maintenance', fn (Builder $item) => $item->whereIn('status', $statuses));

        return match ($stage) {
            'new' => $query->whereNull('responded_at'),
            'awaiting' => $query->whereHas('quote', fn (Builder $quote) => $quote->where('status', 'pending')),
            'scheduled' => $query->has('scheduledVisits'),
            'ready' => $query->whereNotNull('responded_at')->doesntHave('scheduledVisits')
                ->whereDoesntHave('quote', fn (Builder $quote) => $quote->where('status', 'pending')),
            default => $query,
        };
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->inStage('new')->where('respond_by', '<', now());
    }
}
