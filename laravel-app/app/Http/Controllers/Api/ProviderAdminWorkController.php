<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\MaintenanceRequest;
use App\Models\ProviderWorkOrder;
use App\Models\ServiceProvider;
use App\Services\AssociationContext;
use App\Services\ProviderIntake;
use App\Services\ProviderWork;
use App\Support\ProviderData;
use App\Support\ProviderListing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ProviderAdminWorkController extends Controller
{
    public function index(Request $request, ?int $id = null): JsonResponse
    {
        if ($id !== null) {
            ServiceProvider::findOrFail($id);
        }
        $filters = ProviderListing::filters($request, [
            'status' => ['nullable', Rule::in(ProviderWorkOrder::STAGES)],
            'provider_id' => 'nullable|integer|min:1',
        ]);
        $query = $this->orders($id ?? ($filters['provider_id'] ?? null));
        $stats = ['total' => (clone $query)->count()];
        foreach (['awaiting', 'progress', 'completed'] as $stage) {
            $stats[$stage] = (clone $query)->inStage($stage)->count();
        }
        if ($search = $filters['search'] ?? null) {
            $pattern = "%{$search}%";
            $query->where(fn (Builder $scope) => $scope->whereLike('reference', $pattern)
                ->orWhereHas('maintenance', fn (Builder $item) => $item->whereLike('title', $pattern))
                ->orWhereHas('assignment.provider', fn (Builder $provider) => $provider->whereLike('name', $pattern))
                ->orWhereHas('assignment.association', fn (Builder $association) => $association
                    ->whereLike('name', $pattern)->orWhereLike('association_number', $pattern)));
        }
        $query->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->inStage($status))
            ->latest('id');

        return ProviderListing::response($query, $filters, $this->orderData(...), $stats);
    }

    public function show(int $id, int $orderId): JsonResponse
    {
        $order = $this->orders($id)->with(['visits' => fn ($visits) => $visits->latest('scheduled_at')])->findOrFail($orderId);

        return response()->json(['data' => $this->orderData($order) + [
            'visits' => $order->visits->map(fn ($visit) => $visit->only('id', 'reference', 'scheduled_at', 'team', 'status')),
        ]]);
    }

    private function orders(?int $providerId): Builder
    {
        return ProviderWorkOrder::whereHas('assignment.association', fn (Builder $association) => $association->where('section', AssociationContext::OWNERS))
            ->whereHas('maintenance')
            ->when($providerId, fn (Builder $orders) => $orders->whereHas('assignment', fn (Builder $grant) => $grant->where('service_provider_id', $providerId)))
            ->with([...ProviderData::ORDER_RELATIONS, 'assignment.provider:id,name'])->withExists('scheduledVisits');
    }

    private function orderData(ProviderWorkOrder $order): array
    {
        return ProviderData::order($order) + ['provider' => $order->assignment->provider->only('id', 'name')];
    }

    public function options(Request $request, ProviderIntake $intake, int $id): JsonResponse
    {
        $data = $request->validate([
            'association_id' => 'required|integer|min:1',
            'search' => 'nullable|string|max:160',
            'resource' => 'required|in:services,requests',
        ]);
        $grant = ServiceProvider::findOrFail($id)->assignments()->enabled()->permitting('requests.manage')
            ->where('association_id', $data['association_id'])->firstOrFail();
        if ($data['resource'] === 'services') {
            $records = $intake->services($grant->association_id, $id, $data['search'] ?? null)
                ->orderBy('name')->limit(50)->get(['id', 'name', 'billing', 'price']);
        } else {
            $records = MaintenanceRequest::where('association_id', $grant->association_id)
                ->where('status', 'open')->doesntHave('providerWorkOrder')
                ->when($data['search'] ?? null, fn (Builder $q, $search) => $q->whereLike('title', "%{$search}%"))
                ->latest('id')->limit(50)->get(['id', 'title', 'priority']);
        }

        return response()->json(['data' => $records]);
    }

    public function assign(Request $request, ProviderWork $work, int $id): JsonResponse
    {
        $data = $request->validate([
            'association_id' => 'required|integer|min:1',
            'service_id' => 'required|integer|min:1',
            'maintenance_id' => 'required|integer|min:1',
        ]);
        $order = $work->register($id, $data['association_id'], $data['service_id'], [], $data['maintenance_id']);

        return response()->json(['data' => $order->only('id', 'reference')], 201);
    }

    public function review(Request $request, ProviderWork $work, int $id, int $orderId): JsonResponse
    {
        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'note' => 'required_if:decision,rejected|nullable|string|max:4000',
        ]);
        $work->locked($id, function (ServiceProvider $provider) use ($request, $work, $orderId, $data) {
            $order = ProviderWorkOrder::accessible($provider->id)->findOrFail($orderId);
            $work->reviewQuote($order, $data['decision'], $data['note'] ?? null, $request->user()->id);
            ActivityLog::record('provider_work_order', $order->id, 'quote_'.$data['decision'], 'مراجعة عرض سعر لطلب خدمة');
        });

        return response()->json(['message' => 'تم تسجيل قرار المراجعة.']);
    }
}
