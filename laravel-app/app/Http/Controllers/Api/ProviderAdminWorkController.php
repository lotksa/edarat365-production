<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\MaintenanceRequest;
use App\Models\ProviderService;
use App\Models\ProviderWorkOrder;
use App\Models\ServiceProvider;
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
    public function index(Request $request, int $id): JsonResponse
    {
        ServiceProvider::findOrFail($id);
        $filters = ProviderListing::filters($request, ['status' => ['nullable', Rule::in(ProviderWorkOrder::STAGES)]]);
        $query = ProviderWorkOrder::whereHas('assignment', fn (Builder $grant) => $grant->where('service_provider_id', $id))
            ->whereHas('assignment.association')->whereHas('maintenance');
        $stats = ['total' => (clone $query)->count()];
        foreach (['awaiting', 'progress', 'completed'] as $stage) {
            $stats[$stage] = (clone $query)->inStage($stage)->count();
        }
        if ($search = $filters['search'] ?? null) {
            $query->where(fn (Builder $scope) => $scope->whereLike('reference', "%{$search}%")
                ->orWhereHas('maintenance', fn (Builder $item) => $item->whereLike('title', "%{$search}%")));
        }
        $query->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->inStage($status))
            ->with(ProviderData::ORDER_RELATIONS)->withExists('scheduledVisits')->latest('id');

        return ProviderListing::response($query, $filters, fn (ProviderWorkOrder $order) => ProviderData::order($order), $stats);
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
