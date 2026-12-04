<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceProvider extends Model
{
    protected $fillable = ['user_id', 'name', 'specialty', 'contact_email', 'contact_phone', 'is_active', 'brand_key', 'brand_logos', 'brand_color', 'email_events'];

    protected $hidden = ['brand_logos'];

    protected $casts = ['is_active' => 'boolean', 'brand_logos' => 'array', 'email_events' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ServiceProviderAssignment::class);
    }
}
