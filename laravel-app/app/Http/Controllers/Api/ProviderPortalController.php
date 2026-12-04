<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProviderEvent;
use App\Models\ProviderService;
use App\Models\ProviderVisit;
use App\Models\ProviderWorkOrder;
use App\Models\ServiceProvider;
use App\Models\ServiceProviderContract;
use App\Services\ProviderEvents;
use App\Support\ProviderData;
use App\Support\ProviderListing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ProviderPortalController extends Controller
{
    public function context(Request $request): JsonResponse
    {
        $provider = $request->user()->serviceProvider;
        $grants = $provider->assignments()->enabled()->with('association')->orderBy('id')->get();

        return response()->json(['data' => [
            'provider' => $this->profile($provider),
            'assignments' => $grants->map(ProviderData::grant(...)),
            'unread' => $this->events($provider->id)->whereNull('read_at')->count(),
        ]]);
    }

    private function profile(ServiceProvider $provider): array
    {
        return $provider->only('id', 'name', 'specialty', 'contact_email', 'contact_phone', 'brand_key', 'brand_color') + [
            'email' => $provider->user->email,
            'contact_name' => $provider->user->name,
            'logo_variants' => array_keys($provider->brand_logos ?? []),
            'email_events' => $provider->email_events ?? ProviderEvents::PREFERENCES,
        ];
    }

    public function requests(Request $request): JsonResponse
    {
        $filters = ProviderListing::filters($request, [
            'association_id' => 'nullable|integer|min:1',
            'status' => ['nullable', Rule::in([...ProviderWorkOrder::STAGES, 'overdue'])],
            'priority' => 'nullable|in:low,medium,high,urgent',
        ]);
        $query = ProviderWorkOrder::accessible($request->user()->serviceProvider->id)
            ->whereHas('maintenance')
            ->when($filters['association_id'] ?? null, fn (Builder $q, $association) => $q->whereHas('assignment', fn (Builder $grant) => $grant->where('association_id', $association)));

        $stats = ['total' => (clone $query)->count(), 'overdue' => (clone $query)->overdue()->count()];
        foreach (ProviderWorkOrder::STAGES as $stage) {
            $stats[$stage] = (clone $query)->inStage($stage)->count();
        }
        $stats['weekly_completed'] = (clone $query)->inStage('completed')->whereHas('maintenance',
            fn (Builder $item) => $item->whereDate('completed_date', '>=', now('Asia/Riyadh')->subDays(6)->toDateString()))->count();

        if ($status = $filters['status'] ?? null) {
            $status === 'overdue' ? $query->overdue() : $query->inStage($status);
        }
        if ($priority = $filters['priority'] ?? null) {
            $query->whereHas('maintenance', fn (Builder $item) => $item->where('priority', $priority));
        }
        if ($search = $filters['search'] ?? null) {
            $query->where(fn (Builder $scope) => $scope->whereLike('reference', "%{$search}%")
                ->orWhereHas('maintenance', fn (Builder $item) => $item->whereLike('title', "%{$search}%")->orWhereLike('location', "%{$search}%"))
                ->orWhereHas('service', fn (Builder $service) => $service->whereLike('name', "%{$search}%")));
        }
        $query->with(ProviderData::ORDER_RELATIONS)->withExists('scheduledVisits')->latest('id');

        return ProviderListing::response($query, $filters, fn (ProviderWorkOrder $order) => ProviderData::order($order), $stats);
    }

    public function requestDetail(Request $request, int $id): JsonResponse
    {
        $order = ProviderWorkOrder::accessible($request->user()->serviceProvider->id)->whereHas('maintenance')
            ->with(ProviderData::ORDER_RELATIONS)->withExists('scheduledVisits')->findOrFail($id);
        $permissions = $order->assignment->permissions;
        $visits = in_array('visits.view', $permissions, true) ? $order->visits()->latest('id')->get()
            ->map(fn (ProviderVisit $visit) => ProviderData::visit($visit->setRelation('workOrder', $order))) : [];

        return response()->json(['data' => ProviderData::order($order) + [
            'requester' => $order->maintenance->owner?->full_name,
            'source' => $order->source,
            'service_scope' => $order->service_scope,
            'permissions' => $permissions,
            'visits' => $visits,
            'attachments' => $order->files()->latest('id')->get(['id', 'name', 'size', 'created_at']),
            'timeline' => $order->events()->latest('id')->limit(100)->get()
                ->map(fn (ProviderEvent $entry) => $entry->only('id', 'event', 'note', 'created_at') + ['title' => ProviderEvents::LABELS[$entry->event]]),
        ]]);
    }

    public function visits(Request $request): JsonResponse
    {
        $filters = ProviderListing::filters($request, [
            'association_id' => 'nullable|integer|min:1',
            'status' => 'nullable|in:scheduled,completed,cancelled',
        ]);
        $query = ProviderVisit::whereHas('workOrder', fn (Builder $order) => $order
            ->accessible($request->user()->serviceProvider->id, 'visits.view')->whereHas('maintenance')
            ->when($filters['association_id'] ?? null, fn (Builder $q, $association) => $q->whereHas('assignment', fn (Builder $grant) => $grant->where('association_id', $association))));
        $stats = ['total' => (clone $query)->count()];
        foreach (['scheduled', 'completed', 'cancelled'] as $status) {
            $stats[$status] = (clone $query)->where('status', $status)->count();
        }
        if ($search = $filters['search'] ?? null) {
            $query->where(fn (Builder $q) => $q->whereLike('reference', "%{$search}%")->orWhereLike('team', "%{$search}%")
                ->orWhereHas('workOrder', fn (Builder $order) => $order->whereLike('reference', "%{$search}%")));
        }
        $query->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->with(['workOrder.assignment.association', 'workOrder.maintenance'])->latest('scheduled_at')->latest('id');

        return ProviderListing::response($query, $filters, ProviderData::visit(...), $stats);
    }

    public function associations(Request $request): JsonResponse
    {
        $filters = ProviderListing::filters($request, ['status' => 'nullable|in:active,inactive']);
        $query = $request->user()->serviceProvider->assignments()->enabled()->getQuery();
        $stats = [
            'total' => (clone $query)->count(),
            'requests' => (clone $query)->permitting('requests.view')->count(),
            'visits' => (clone $query)->permitting('visits.view')->count(),
            'services' => (clone $query)->permitting('services.manage')->count(),
        ];
        if ($search = $filters['search'] ?? null) {
            $query->whereHas('association', fn (Builder $q) => $q->whereLike('name', "%{$search}%")->orWhereLike('association_number', "%{$search}%"));
        }
        $query->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->whereHas('association', fn (Builder $a) => $a->where('status', $status)))
            ->with('association')->withCount(['contractLinks as contracts_count' => fn ($q) => $q->enabled()])->latest('id');

        return ProviderListing::response($query, $filters, fn ($grant) => ProviderData::grant($grant) + ['contracts_count' => $grant->contracts_count], $stats);
    }

    public function contracts(Request $request): JsonResponse
    {
        $filters = ProviderListing::filters($request, [
            'association_id' => 'nullable|integer|min:1',
            'status' => 'nullable|in:active,expired,terminated,pending',
        ]);
        $query = ServiceProviderContract::enabled()->whereHas('assignment', fn (Builder $grant) => $grant->enabled()
            ->where('service_provider_id', $request->user()->serviceProvider->id)
            ->when($filters['association_id'] ?? null, fn (Builder $q, $id) => $q->where('association_id', $id)))
            ->whereHas('contract');
        $stats = [
            'total' => (clone $query)->count(),
            'active' => (clone $query)->whereHas('contract', fn (Builder $q) => $q->where('status', 'active'))->count(),
            'expired' => (clone $query)->whereHas('contract', fn (Builder $q) => $q->where('status', 'expired'))->count(),
            'terminating' => (clone $query)->whereHas('contract', fn (Builder $q) => $q->where('status', 'active')
                ->whereBetween('end_date', [now('Asia/Riyadh')->toDateString(), now('Asia/Riyadh')->addDays(30)->toDateString()]))->count(),
        ];
        if ($search = $filters['search'] ?? null) {
            $query->whereHas('contract', fn (Builder $q) => $q->whereLike('contract_name', "%{$search}%")->orWhereLike('contract_number', "%{$search}%"));
        }
        $query->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->whereHas('contract', fn (Builder $contract) => $contract->where('status', $status)))
            ->with(['contract', 'assignment.association'])->latest('id');

        return ProviderListing::response($query, $filters, fn ($link) => ProviderData::contract($link->contract) + [
            'association' => ProviderData::association($link->assignment->association),
        ], $stats);
    }

    public function services(Request $request): JsonResponse
    {
        $filters = ProviderListing::filters($request, [
            'association_id' => 'nullable|integer|min:1',
            'category' => ['nullable', Rule::in(ProviderService::CATEGORIES)],
            'billing' => ['nullable', Rule::in(ProviderService::BILLING)],
            'status' => 'nullable|in:active,inactive',
        ]);
        $query = ProviderService::withContractAccess()->whereHas('assignment', fn (Builder $grant) => $grant->enabled()
            ->where('service_provider_id', $request->user()->serviceProvider->id)
            ->when($filters['association_id'] ?? null, fn (Builder $q, $association) => $q->where('association_id', $association)));
        $stats = ['total' => (clone $query)->count(), 'active' => (clone $query)->where('is_active', true)->count()];
        foreach (ProviderService::BILLING as $billing) {
            $stats[$billing] = (clone $query)->where('billing', $billing)->count();
        }
        if ($search = $filters['search'] ?? null) {
            $query->whereLike('name', "%{$search}%");
        }
        $query->when($filters['category'] ?? null, fn (Builder $q, $category) => $q->where('category', $category))
            ->when($filters['billing'] ?? null, fn (Builder $q, $billing) => $q->where('billing', $billing))
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('is_active', $status === 'active'))
            ->with(['assignment.association', 'contract'])->latest('id');

        return ProviderListing::response($query, $filters, ProviderData::service(...), $stats);
    }

    public function notifications(Request $request): JsonResponse
    {
        $filters = ProviderListing::filters($request, [
            'tab' => 'nullable|in:inbox,email',
            'status' => 'nullable|in:unread,read,accepted,failed,pending',
        ]);
        $query = $this->events($request->user()->serviceProvider->id);
        if (($filters['tab'] ?? null) === 'email') {
            $query->where('mail_status', '!=', 'disabled');
        }
        $stats = [
            'total' => (clone $query)->count(),
            'unread' => (clone $query)->whereNull('read_at')->count(),
            'accepted' => (clone $query)->where('mail_status', 'accepted')->count(),
            'failed' => (clone $query)->where('mail_status', 'failed')->count(),
        ];
        if ($search = $filters['search'] ?? null) {
            $query->whereHas('workOrder', fn (Builder $q) => $q->whereLike('reference', "%{$search}%"));
        }
        if ($status = $filters['status'] ?? null) {
            match ($status) {
                'read' => $query->whereNotNull('read_at'),
                'unread' => $query->whereNull('read_at'),
                default => $query->where('mail_status', $status),
            };
        }

        return ProviderListing::response($query->with('workOrder:id,reference')->latest('id'), $filters, ProviderData::event(...), $stats);
    }

    public function markRead(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => 'nullable|array|min:1|max:100', 'ids.*' => 'integer|distinct|min:1']);
        $this->events($request->user()->serviceProvider->id)
            ->when(isset($data['ids']), fn (Builder $q) => $q->whereIn('id', $data['ids']))
            ->whereNull('read_at')->update(['read_at' => now()]);
        return response()->json(['message' => 'تم تحديث حالة القراءة.']);
    }

    private function events(int $providerId): Builder
    {
        return ProviderEvent::whereHas('workOrder', fn (Builder $order) => $order->accessible($providerId)->whereHas('maintenance'));
    }
}
