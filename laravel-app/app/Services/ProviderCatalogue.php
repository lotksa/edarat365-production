<?php

namespace App\Services;

use App\Models\ProviderService;
use App\Models\ServiceProviderAssignment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ProviderCatalogue
{
    public function save(Request $request, ServiceProviderAssignment $assignment, ?ProviderService $service, bool $admin): ProviderService
    {
        $data = $request->validate([
            'name' => 'required|string|max:200',
            'category' => ['required', Rule::in(ProviderService::CATEGORIES)],
            'billing_unit' => ['required', Rule::in(ProviderService::BILLING_UNITS)],
            'response_hours' => 'required|integer|min:1|max:2160',
            'target_hours' => 'required|integer|gte:response_hours|max:8760',
            'frequency' => 'nullable|string|max:190',
            'scope' => 'required|string|max:4000',
            'acceptance' => 'required|string|max:4000',
            'exclusions' => 'nullable|string|max:4000',
            'is_active' => 'required|boolean',
        ] + ($admin ? [
            'billing' => ['required', Rule::in(ProviderService::BILLING)],
            'price' => 'required_if:billing,fixed|nullable|numeric|min:0.01|max:100000000|decimal:0,2',
            'contract_id' => 'required_if:billing,included,fixed|nullable|integer|min:1',
        ] : ($service ? [] : ['contract_id' => 'nullable|integer|min:1'])));

        if (! $admin && $service) {
            unset($data['category'], $data['billing_unit']);
        } elseif (! $admin) {
            $data['billing'] = 'quote';
        }

        if (isset($data['contract_id']) && ! $assignment->contractLinks()->enabled()->where('contract_id', $data['contract_id'])->exists()) {
            throw ValidationException::withMessages(['contract_id' => 'اختر عقدًا مكلفًا به مقدم الخدمة لهذه الجمعية.']);
        }
        if (isset($data['billing']) && $data['billing'] !== 'fixed') {
            $data['price'] = null;
        }

        return $service ? tap($service)->update($data) : $assignment->services()->create($data);
    }
}
