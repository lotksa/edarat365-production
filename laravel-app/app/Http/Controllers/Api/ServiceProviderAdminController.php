<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Association;
use App\Models\Contract;
use App\Models\Role;
use App\Models\ServiceProvider;
use App\Models\ServiceProviderAssignment;
use App\Models\ServiceProviderContract;
use App\Models\User;
use App\Services\AssociationContext;
use App\Services\ProviderCatalogue;
use App\Support\ProviderListing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ServiceProviderAdminController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = ProviderListing::filters($request, ['status' => 'nullable|in:active,inactive']);
        $providers = ServiceProvider::with('user:id,email,name')
            ->withCount(['assignments' => fn (Builder $query) => $query->where('is_active', true)]);
        $stats = [
            'total' => ServiceProvider::count(),
            'active' => ServiceProvider::where('is_active', true)->count(),
            'inactive' => ServiceProvider::where('is_active', false)->count(),
            'associations' => ServiceProviderAssignment::where('is_active', true)->distinct()->count('association_id'),
        ];
        if ($search = $filters['search'] ?? null) {
            $providers->where(fn (Builder $query) => $query->whereLike('name', "%{$search}%")
                ->orWhereLike('specialty', "%{$search}%")->orWhereHas('user', fn (Builder $user) => $user->whereLike('email', "%{$search}%")));
        }
        if ($status = $filters['status'] ?? null) {
            $providers->where('is_active', $status === 'active');
        }

        return ProviderListing::response($providers->latest('id'), $filters, $this->providerData(...), $stats);
    }

    public function assignments(Request $request): JsonResponse
    {
        $filters = ProviderListing::filters($request, ['provider_id' => 'nullable|integer|min:1']);
        $query = ServiceProviderAssignment::where('is_active', true)
            ->whereHas('association', fn (Builder $association) => $association->where('section', AssociationContext::OWNERS))
            ->when($filters['provider_id'] ?? null, fn (Builder $grants, $providerId) => $grants->where('service_provider_id', $providerId));
        $stats = [
            'total' => (clone $query)->count(),
            'associations' => (clone $query)->distinct()->count('association_id'),
            'providers' => (clone $query)->distinct()->count('service_provider_id'),
        ];
        if ($search = $filters['search'] ?? null) {
            $query->where(fn (Builder $grants) => $this->searchAssignments($grants, "%{$search}%"));
        }
        $query->with(['association:id,name,association_number', 'provider:id,name,is_active'])
            ->withCount(['contractLinks' => fn (Builder $links) => $links->enabled()])
            ->latest('id');

        return ProviderListing::response($query, $filters, fn (ServiceProviderAssignment $grant) => [
            'id' => $grant->id,
            'association' => $grant->association,
            'provider' => $grant->provider,
            'permissions_count' => count($grant->permissions ?? []),
            'contracts_count' => $grant->contract_links_count,
        ], $stats);
    }

    public function contracts(Request $request): JsonResponse
    {
        $filters = ProviderListing::filters($request, ['provider_id' => 'nullable|integer|min:1']);
        $query = ServiceProviderContract::enabled()->whereHas('assignment', function (Builder $grants) use ($filters) {
            $grants->where('is_active', true)
                ->whereHas('association', fn (Builder $association) => $association->where('section', AssociationContext::OWNERS))
                ->when($filters['provider_id'] ?? null, fn (Builder $scope, $providerId) => $scope->where('service_provider_id', $providerId));
        });
        $stats = [
            'total' => (clone $query)->count(),
            'contracts' => (clone $query)->distinct()->count('contract_id'),
            'assignments' => (clone $query)->distinct()->count('assignment_id'),
        ];
        if ($search = $filters['search'] ?? null) {
            $pattern = "%{$search}%";
            $query->where(fn (Builder $links) => $links
                ->whereHas('contract', fn (Builder $contract) => $contract
                    ->whereLike('contract_number', $pattern)->orWhereLike('contract_name', $pattern))
                ->orWhereHas('assignment', fn (Builder $grants) => $this->searchAssignments($grants, $pattern)));
        }
        $query->with(['contract:id,contract_number,contract_name,status', 'assignment.association:id,name,association_number', 'assignment.provider:id,name,is_active'])
            ->latest('id');

        return ProviderListing::response($query, $filters, fn (ServiceProviderContract $link) => [
            'id' => $link->id,
            'contract' => $link->contract,
            'association' => $link->assignment->association,
            'provider' => $link->assignment->provider,
        ], $stats);
    }

    private function searchAssignments(Builder $grants, string $pattern): Builder
    {
        return $grants->whereHas('association', fn (Builder $association) => $association
            ->whereLike('association_number', $pattern)->orWhereLike('name', $pattern))
            ->orWhereHas('provider', fn (Builder $provider) => $provider->whereLike('name', $pattern));
    }

    public function options(Request $request): JsonResponse
    {
        $this->assertDelegator($request);
        $filters = $request->validate([
            'association_id' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:160',
        ]);
        $search = '%'.($filters['search'] ?? '').'%';
        if ($associationId = $filters['association_id'] ?? null) {
            Association::where('section', AssociationContext::OWNERS)->findOrFail($associationId);
            $records = Contract::where('association_id', $associationId)->where('status', '!=', 'draft')
                ->where(fn (Builder $q) => $q->whereLike('contract_number', $search)->orWhereLike('contract_name', $search))
                ->latest('id')->limit(50)->get(['id', 'contract_number', 'contract_name', 'status']);
        } else {
            $records = Association::where('section', AssociationContext::OWNERS)
                ->where(fn (Builder $q) => $q->whereLike('name', $search)->orWhereLike('association_number', $search))
                ->orderBy('name')->limit(50)->get(['id', 'name', 'association_number']);
        }

        return response()->json(['data' => $records, 'permissions' => ServiceProviderAssignment::PERMISSIONS]);
    }

    public function show(int $id): JsonResponse
    {
        $provider = ServiceProvider::with([
            'user:id,email,name',
            'assignments' => fn ($q) => $q->where('is_active', true)->orderBy('id'),
            'assignments.association:id,name,association_number',
            'assignments.contractLinks' => fn ($q) => $q->enabled(),
            'assignments.contractLinks.contract:id,association_id,contract_number,contract_name,status',
        ])->findOrFail($id);

        return response()->json(['data' => $this->providerData($provider) + [
            'assignments' => $provider->assignments->map(fn (ServiceProviderAssignment $assignment) => [
                'id' => $assignment->id,
                'association_id' => $assignment->association_id,
                'association' => $assignment->association,
                'permissions' => $assignment->permissions,
                'contracts' => $assignment->contractLinks->pluck('contract')->filter()->values(),
            ]),
        ], 'permissions' => ServiceProviderAssignment::PERMISSIONS]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->save($request, ServiceProvider::findOrFail($id));
    }

    private function save(Request $request, ?ServiceProvider $existing): JsonResponse
    {
        $this->assertDelegator($request);
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }
        $data = $request->validate([
            'name' => 'required|string|max:200',
            'contact_name' => 'required|string|max:200',
            'email' => ['required', 'email:rfc', 'max:254', Rule::unique('users', 'email')->ignore($existing?->user_id)],
            'specialty' => 'nullable|string|max:200',
            'contact_phone' => 'nullable|string|max:40',
            'is_active' => 'required|boolean',
            'assignments' => 'present|array|max:100',
            'assignments.*' => 'array:association_id,contract_ids,permissions',
            'assignments.*.association_id' => ['required', 'integer', 'distinct', Rule::exists('associations', 'id')->where('section', AssociationContext::OWNERS)],
            'assignments.*.contract_ids' => 'present|array|max:100',
            'assignments.*.contract_ids.*' => 'integer|min:1',
            'assignments.*.permissions' => 'present|array|max:'.count(ServiceProviderAssignment::PERMISSIONS),
            'assignments.*.permissions.*' => ['required', Rule::in(array_keys(ServiceProviderAssignment::PERMISSIONS))],
        ]);

        $provider = DB::transaction(function () use ($existing, $data) {
            $attributes = Arr::only($data, ['name', 'specialty', 'contact_phone', 'is_active']);
            if ($existing) {
                $provider = ServiceProvider::lockForUpdate()->findOrFail($existing->id);
                $user = $provider->user()->lockForUpdate()->firstOrFail();
                $revoke = ! $data['is_active'] || $user->email !== $data['email'];
                $user->update(['name' => $data['contact_name'], 'email' => $data['email'], 'is_active' => $data['is_active']]);
                if ($revoke) {
                    $user->tokens()->delete();
                }
                $provider->update($attributes);
            } else {
                $role = Role::where('key', 'service_provider')->firstOrFail();
                $user = User::create([
                    'name' => $data['contact_name'],
                    'email' => $data['email'],
                    'role' => $role->key,
                    'role_id' => $role->id,
                    'is_active' => $data['is_active'],
                    'password' => Str::random(64),
                ]);
                $provider = ServiceProvider::create($attributes + ['user_id' => $user->id, 'brand_key' => Str::random(40)]);
            }

            $this->syncAssignments($provider, $data['assignments']);
            ActivityLog::record('service_provider', $provider->id, $existing ? 'updated' : 'created',
                $existing ? 'تحديث مقدم خدمة وتكليفاته' : 'إضافة مقدم خدمة', null, [
                    'name' => $provider->name,
                    'is_active' => $provider->is_active,
                    'assignments' => $data['assignments'],
                ]);

            return $provider;
        }, 3);

        $response = $this->show($provider->id);
        return $response->setStatusCode($existing ? 200 : 201);
    }

    private function syncAssignments(ServiceProvider $provider, array $grants): void
    {
        $provider->assignments()->where('is_active', true)->whereNotIn('association_id', array_column($grants, 'association_id'))
            ->update(['is_active' => false]);
        foreach ($grants as $index => $grant) {
            $permissions = array_values(array_unique($grant['permissions']));
            foreach ($permissions as $permission) {
                if (array_diff(ServiceProviderAssignment::REQUIRES[$permission] ?? [], $permissions)) {
                    throw ValidationException::withMessages(["assignments.{$index}.permissions" => 'فعّل صلاحيات العرض المرتبطة بالإجراء المطلوب.']);
                }
            }
            $contractIds = array_values(array_unique($grant['contract_ids']));
            $eligible = Contract::where('association_id', $grant['association_id'])->where('status', '!=', 'draft')
                ->whereIn('id', $contractIds)->count();
            if ($eligible !== count($contractIds)) {
                throw ValidationException::withMessages(["assignments.{$index}.contract_ids" => 'العقود المختارة يجب أن تتبع الجمعية نفسها.']);
            }

            $assignment = $provider->assignments()->updateOrCreate(['association_id' => $grant['association_id']], [
                'is_active' => true,
                'permissions' => $permissions,
            ]);
            $assignment->contractLinks()->where('is_active', true)->whereNotIn('contract_id', $contractIds)
                ->update(['is_active' => false]);
            foreach ($contractIds as $contractId) {
                $assignment->contractLinks()->updateOrCreate(['contract_id' => $contractId], ['is_active' => true]);
            }
        }
    }

    public function saveService(Request $request, ProviderCatalogue $catalogue, int $id, int $assignment, ?int $service = null): JsonResponse
    {
        $this->assertDelegator($request);
        $record = DB::transaction(function () use ($request, $catalogue, $id, $assignment, $service) {
            $provider = ServiceProvider::lockForUpdate()->findOrFail($id);
            $grant = $provider->assignments()->where('is_active', true)->findOrFail($assignment);
            $item = $service ? $grant->services()->findOrFail($service) : null;
            $record = $catalogue->save($request, $grant, $item, true);
            ActivityLog::record('provider_service', $record->id, $item ? 'updated' : 'created', 'حفظ مواصفات وتسعير خدمة مقدم الخدمة');

            return $record;
        }, 3);

        return response()->json(['data' => $record], $service ? 200 : 201);
    }

    public function services(Request $request, int $id, int $assignment): JsonResponse
    {
        $grant = ServiceProvider::findOrFail($id)->assignments()->where('is_active', true)->findOrFail($assignment);
        $filters = ProviderListing::filters($request, ['status' => 'nullable|in:active,inactive']);
        $query = $grant->services()->with(['assignment.association', 'contract'])->getQuery();
        $stats = [
            'total' => (clone $query)->count(),
            'active' => (clone $query)->where('is_active', true)->count(),
            'inactive' => (clone $query)->where('is_active', false)->count(),
        ];
        if ($search = $filters['search'] ?? null) {
            $query->whereLike('name', "%{$search}%");
        }
        if ($status = $filters['status'] ?? null) {
            $query->where('is_active', $status === 'active');
        }

        return ProviderListing::response($query->latest('id'), $filters, \App\Support\ProviderData::service(...), $stats);
    }

    private function assertDelegator(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->isSuperAdmin() || ($user->hasPermission('associations.view') && $user->hasPermission('contracts.view')), 403);
    }

    private function providerData(ServiceProvider $provider): array
    {
        return $provider->only('id', 'name', 'specialty', 'contact_phone', 'is_active', 'assignments_count', 'created_at') + [
            'brand_key' => array_intersect(['login_light', 'login_dark'], array_keys($provider->brand_logos ?? [])) ? $provider->brand_key : null,
            'email' => $provider->user->email,
            'contact_name' => $provider->user->name,
        ];
    }
}
