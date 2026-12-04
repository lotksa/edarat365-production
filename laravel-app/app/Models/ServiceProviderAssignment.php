<?php

namespace App\Models;

use App\Services\AssociationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceProviderAssignment extends Model
{
    public const PERMISSIONS = [
        'requests.view' => ['عرض الطلبات', 'View requests'],
        'requests.manage' => ['تسجيل الطلبات وتحديثها', 'Register and update requests'],
        'visits.view' => ['عرض الزيارات', 'View visits'],
        'visits.manage' => ['جدولة الزيارات وتحديثها', 'Schedule and update visits'],
        'services.manage' => ['إدارة كتالوج الخدمات', 'Manage service catalogue'],
        'quotes.manage' => ['رفع عروض الأسعار', 'Submit quotes'],
    ];

    public const REQUIRES = [
        'requests.manage' => ['requests.view'],
        'visits.view' => ['requests.view'],
        'visits.manage' => ['requests.view', 'visits.view'],
        'quotes.manage' => ['requests.view'],
    ];

    protected $fillable = ['service_provider_id', 'association_id', 'is_active', 'permissions'];

    protected $casts = ['is_active' => 'boolean', 'permissions' => 'array'];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ServiceProvider::class, 'service_provider_id');
    }

    public function association(): BelongsTo
    {
        return $this->belongsTo(Association::class);
    }

    public function contractLinks(): HasMany
    {
        return $this->hasMany(ServiceProviderContract::class, 'assignment_id');
    }

    public function services(): HasMany
    {
        return $this->hasMany(ProviderService::class, 'assignment_id');
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->whereHas('association', fn (Builder $association) => $association->where('section', AssociationContext::OWNERS))
            ->whereHas('provider', fn (Builder $provider) => $provider->where('is_active', true)->whereHas('user', fn (Builder $user) => $user->where('is_active', true)));
    }

    public function scopePermitting(Builder $query, string $permission): Builder
    {
        return $query->whereJsonContains('permissions', $permission);
    }
}
