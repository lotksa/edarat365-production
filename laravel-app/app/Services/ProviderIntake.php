<?php

namespace App\Services;

use App\Models\Owner;
use App\Models\ProviderService;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class ProviderIntake
{
    public function services(int $associationId, ?int $providerId = null, ?string $search = null): Builder
    {
        return ProviderService::bookable()->whereHas('assignment', fn (Builder $grant) => $grant->where('association_id', $associationId)
            ->when($providerId, fn (Builder $q) => $q->where('service_provider_id', $providerId)))
            ->when($search, fn (Builder $q) => $q->whereLike('name', "%{$search}%"));
    }

    public function owners(int $associationId): Builder
    {
        return Owner::where('status', 'active')->where(fn (Builder $owner) => $owner->where('association_id', $associationId)
            ->orWhereHas('properties', fn (Builder $q) => $q->where('association_id', $associationId))
            ->orWhereHas('units.property', fn (Builder $q) => $q->where('association_id', $associationId)));
    }

    public function requestData(Request $request, int $associationId, ?Owner $owner): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:200',
            'description' => 'required|string|max:5000',
            'location' => 'required|string|max:255',
            'priority' => 'required|in:low,medium,high,urgent',
            'unit_id' => 'nullable|integer|min:1',
        ]);
        $unit = null;
        if ($unitId = $data['unit_id'] ?? null) {
            $unit = Unit::whereHas('property', fn (Builder $property) => $property->where('association_id', $associationId))
                ->when($owner, fn (Builder $q) => $q->whereHas('owners', fn (Builder $owners) => $owners->where('owners.id', $owner->id)))
                ->find($unitId);
            if (! $unit || ! $owner) {
                throw ValidationException::withMessages(['unit_id' => 'اختر وحدة يملكها صاحب الطلب ضمن الجمعية.']);
            }
        }

        return Arr::except($data, ['unit_id']) + ['unit_id' => $unit?->id, 'property_id' => $unit?->property_id, 'owner_id' => $owner?->id];
    }
}
