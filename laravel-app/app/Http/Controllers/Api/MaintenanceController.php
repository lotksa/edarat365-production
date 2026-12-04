<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MaintenanceRequest;
use App\Models\Owner;
use App\Models\Property;
use App\Models\Unit;
use App\Services\Notifier;
use Illuminate\Http\{Request, JsonResponse};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MaintenanceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = MaintenanceRequest::with(['association', 'property', 'unit', 'owner', 'providerWorkOrder:id,maintenance_request_id,reference']);

        if ($request->filled('association_id')) {
            $associationId = $request->association_id;
            $q->where(function ($sq) use ($associationId) {
                $sq->where('association_id', $associationId)
                   ->orWhereHas('property', fn ($pq) => $pq->where('association_id', $associationId))
                   ->orWhereHas('unit.property', fn ($uq) => $uq->where('association_id', $associationId));
            });
        }
        if ($request->filled('property_id')) {
            $q->where('property_id', $request->property_id);
        }
        if ($request->filled('owner_id')) {
            $q->where('owner_id', $request->owner_id);
        }
        if ($request->filled('unit_id')) {
            $q->where('unit_id', $request->unit_id);
        }
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        if ($request->filled('priority')) {
            $q->where('priority', $request->priority);
        }
        if ($request->filled('type')) {
            $q->where('type', $request->type);
        }
        if ($request->filled('search')) {
            $s = $request->search;
            $q->where(function ($q2) use ($s) {
                $q2->where('title', 'LIKE', "%{$s}%")
                   ->orWhere('description', 'LIKE', "%{$s}%")
                   ->orWhere('assigned_to', 'LIKE', "%{$s}%")
                   ->orWhereHas('providerWorkOrder', fn ($order) => $order->whereLike('reference', "%{$s}%"))
                   ->orWhereHas('owner', fn($o) => $o->where('full_name', 'LIKE', "%{$s}%"));
            });
        }

        $perPage = $request->input('per_page', 15);
        $data = $q->latest('id')->paginate($perPage);

        return response()->json([
            'data' => $data->items(),
            'meta' => [
                'current_page' => $data->currentPage(),
                'last_page' => $data->lastPage(),
                'per_page' => $data->perPage(),
                'total' => $data->total(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $item = MaintenanceRequest::with(['association', 'property', 'unit', 'owner', 'providerWorkOrder:id,maintenance_request_id,reference'])->findOrFail($id);
        return response()->json(['data' => $item]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'association_id' => 'nullable|exists:associations,id',
            'property_id' => 'nullable|exists:properties,id',
            'owner_id' => 'nullable|exists:owners,id',
            'unit_id' => 'nullable|exists:units,id',
            'title' => 'required|string|max:255',
            'type' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:5000',
            'location' => 'nullable|string|max:255',
            'priority' => 'required|string|in:low,medium,high,urgent',
            'status' => 'nullable|string|in:open,in_progress,on_hold,completed,closed,cancelled',
            'assigned_to' => 'nullable|string|max:255',
            'assigned_phone' => 'nullable|string|max:50|regex:/^[\d+\-() ]{6,50}$/',
            'estimated_cost' => 'nullable|numeric|min:0|max:100000000',
            'actual_cost' => 'nullable|numeric|min:0|max:100000000',
            'scheduled_date' => 'nullable|date',
            'images' => 'nullable|array|max:20',
            'images.*' => 'string|max:1024',
        ]);

        if (!isset($data['status'])) $data['status'] = 'open';
        $data = $this->normalizeAssociationScope($data);
        // SECURITY: only validated keys reach the model.
        $item = MaintenanceRequest::create($data);
        $item->load(['association', 'property', 'unit', 'owner']);

        Notifier::dispatch('maintenance.created', [
            'subject'  => $item,
            'owner_id' => $item->owner_id,
            'data' => [
                'id'       => $item->id,
                'title'    => $item->title,
                'priority' => $item->priority,
                'status'   => $item->status,
            ],
        ]);

        return response()->json(['data' => $item, 'message' => 'created'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'title' => 'sometimes|string|max:255',
            'association_id' => 'nullable|exists:associations,id',
            'property_id' => 'nullable|exists:properties,id',
            'owner_id' => 'nullable|exists:owners,id',
            'unit_id' => 'nullable|exists:units,id',
            'type' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:5000',
            'location' => 'nullable|string|max:255',
            'priority' => 'sometimes|string|in:low,medium,high,urgent',
            'status' => 'sometimes|string|in:open,in_progress,on_hold,completed,closed,cancelled',
            'assigned_to' => 'nullable|string|max:255',
            'assigned_phone' => 'nullable|string|max:50|regex:/^[\d+\-() ]{6,50}$/',
            'estimated_cost' => 'nullable|numeric|min:0|max:100000000',
            'actual_cost' => 'nullable|numeric|min:0|max:100000000',
            'scheduled_date' => 'nullable|date',
            'completed_date' => 'nullable|date',
            'resolution_notes' => 'nullable|string|max:5000',
            'rating' => 'nullable|integer|min:1|max:5',
            'images' => 'nullable|array|max:20',
            'images.*' => 'string|max:1024',
        ]);

        [$item, $oldStatus] = DB::transaction(function () use ($id, $data) {
            $item = MaintenanceRequest::lockForUpdate()->findOrFail($id);
            $this->assertUnassigned($item);
            $oldStatus = $item->status;
            $item->update($this->normalizeAssociationScope($data, $item));
            if ($oldStatus !== 'completed' && $item->status === 'completed' && ! $item->completed_date) {
                $item->update(['completed_date' => now()->toDateString()]);
            }
            return [$item, $oldStatus];
        });

        $newStatus = $item->status;
        if ($newStatus !== $oldStatus) {
            $eventKey = $newStatus === 'completed' ? 'maintenance.completed' : 'maintenance.status_changed';
            Notifier::dispatch($eventKey, [
                'subject'  => $item,
                'owner_id' => $item->owner_id,
                'data' => [
                    'id'     => $item->id,
                    'title'  => $item->title,
                    'status' => $newStatus,
                ],
            ]);
        }

        $item->load(['association', 'property', 'unit', 'owner']);
        return response()->json(['data' => $item, 'message' => 'updated']);
    }

    public function destroy(int $id): JsonResponse
    {
        DB::transaction(function () use ($id) {
            $item = MaintenanceRequest::lockForUpdate()->findOrFail($id);
            $this->assertUnassigned($item);
            $item->delete();
        });
        return response()->json(['message' => 'deleted']);
    }

    public function stats(Request $request): JsonResponse
    {
        $q = MaintenanceRequest::query();
        if ($request->filled('association_id')) {
            $associationId = $request->association_id;
            $q->where(function ($sq) use ($associationId) {
                $sq->where('association_id', $associationId)
                   ->orWhereHas('property', fn ($pq) => $pq->where('association_id', $associationId))
                   ->orWhereHas('unit.property', fn ($uq) => $uq->where('association_id', $associationId));
            });
        }
        if ($request->filled('property_id')) $q->where('property_id', $request->property_id);
        if ($request->filled('owner_id')) $q->where('owner_id', $request->owner_id);
        if ($request->filled('unit_id')) $q->where('unit_id', $request->unit_id);

        $total = $q->count();
        $open = (clone $q)->where('status', 'open')->count();
        $inProgress = (clone $q)->where('status', 'in_progress')->count();
        $onHold = (clone $q)->where('status', 'on_hold')->count();
        $completed = (clone $q)->where('status', 'completed')->count();
        $closed = (clone $q)->where('status', 'closed')->count();
        $cancelled = (clone $q)->where('status', 'cancelled')->count();
        $urgent = (clone $q)->where('priority', 'urgent')->where('status', '!=', 'completed')->where('status', '!=', 'closed')->count();

        return response()->json(compact('total', 'open', 'inProgress', 'onHold', 'completed', 'closed', 'cancelled', 'urgent'));
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'status' => 'required|string|in:open,in_progress,on_hold,completed,closed,cancelled',
        ]);

        [$item, $oldStatus] = DB::transaction(function () use ($request, $id) {
            $item = MaintenanceRequest::lockForUpdate()->findOrFail($id);
            $this->assertUnassigned($item);
            $oldStatus = $item->status;
            $item->update(['status' => $request->status]);
            if ($request->status === 'completed' && ! $item->completed_date) {
                $item->update(['completed_date' => now()->toDateString()]);
            }
            return [$item, $oldStatus];
        });

        if ($oldStatus !== $request->status) {
            $eventKey = $request->status === 'completed' ? 'maintenance.completed' : 'maintenance.status_changed';
            Notifier::dispatch($eventKey, [
                'subject'  => $item,
                'owner_id' => $item->owner_id,
                'data' => [
                    'id'     => $item->id,
                    'title'  => $item->title,
                    'status' => $request->status,
                ],
            ]);
        }

        return response()->json(['data' => $item, 'message' => 'status_updated']);
    }

    private function assertUnassigned(MaintenanceRequest $item): void
    {
        abort_if($item->providerWorkOrder()->exists(), 409, 'يُتابع هذا الطلب من لوحة مقدم الخدمة.');
    }

    private function normalizeAssociationScope(array $data, ?MaintenanceRequest $item = null): array
    {
        $associationId = $data['association_id'] ?? $item?->association_id;
        $propertyId = array_key_exists('property_id', $data) ? $data['property_id'] : $item?->property_id;
        $unitId = array_key_exists('unit_id', $data) ? $data['unit_id'] : $item?->unit_id;
        $ownerId = array_key_exists('owner_id', $data) ? $data['owner_id'] : $item?->owner_id;

        if (!$associationId && $propertyId) {
            $associationId = Property::whereKey($propertyId)->value('association_id');
        }

        if (!$associationId && $unitId) {
            $associationId = Unit::with('property')->find($unitId)?->property?->association_id;
        }

        if (!$associationId) {
            return $data;
        }

        if ($propertyId && !Property::whereKey($propertyId)->where('association_id', $associationId)->exists()) {
            throw ValidationException::withMessages([
                'property_id' => ['المبنى المحدد لا يتبع هذه الجمعية.'],
            ]);
        }

        if ($unitId) {
            $unit = Unit::with('property')->find($unitId);
            if (!$unit || (int) $unit->property?->association_id !== (int) $associationId) {
                throw ValidationException::withMessages([
                    'unit_id' => ['الوحدة المحددة لا تتبع هذه الجمعية.'],
                ]);
            }
        }

        if ($ownerId && !$this->ownerBelongsToAssociation((int) $ownerId, (int) $associationId)) {
            throw ValidationException::withMessages([
                'owner_id' => ['المالك المحدد لا يتبع هذه الجمعية.'],
            ]);
        }

        if ($unitId && $ownerId && !Unit::whereKey($unitId)
            ->whereHas('owners', fn ($q) => $q->where('owners.id', $ownerId))
            ->exists()) {
            throw ValidationException::withMessages([
                'owner_id' => ['المالك المحدد لا يملك هذه الوحدة.'],
            ]);
        }

        $data['association_id'] = $associationId;

        return $data;
    }

    private function ownerBelongsToAssociation(int $ownerId, int $associationId): bool
    {
        return Owner::whereKey($ownerId)
            ->where(function ($q) use ($associationId) {
                $q->where('owners.association_id', $associationId)->orWhereHas('properties', fn ($pq) => $pq->where('association_id', $associationId))
                  ->orWhereHas('units.property', fn ($uq) => $uq->where('association_id', $associationId));
            })
            ->exists();
    }
}
