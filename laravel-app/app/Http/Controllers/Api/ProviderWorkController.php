<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProviderService;
use App\Models\ProviderWorkOrder;
use App\Models\ServiceProvider;
use App\Services\ProviderCatalogue;
use App\Services\ProviderEvents;
use App\Services\ProviderIntake;
use App\Services\ProviderWork;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class ProviderWorkController extends Controller
{
    public function __construct(private ProviderWork $work, private ProviderIntake $intake) {}

    public function options(Request $request): JsonResponse
    {
        $data = $request->validate([
            'association_id' => 'required|integer|min:1',
            'search' => 'nullable|string|max:160',
            'owners' => 'sometimes|boolean',
        ]);
        $provider = $request->user()->serviceProvider;
        $grant = $provider->assignments()->enabled()->permitting('requests.manage')->where('association_id', $data['association_id'])->firstOrFail();
        $query = $this->intake->services($grant->association_id, $provider->id);
        if ($data['owners'] ?? false) {
            $query = $this->intake->owners($grant->association_id);
            $fields = ['id', 'full_name', 'account_number'];
            $name = 'full_name';
        } else {
            $fields = ['id', 'name', 'billing', 'price', 'billing_unit'];
            $name = 'name';
        }
        if ($search = $data['search'] ?? null) {
            $query->whereLike($name, "%{$search}%");
        }
        return response()->json(['data' => $query->orderBy($name)->limit(50)->get($fields)]);
    }

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'association_id' => 'required|integer|min:1',
            'service_id' => 'required|integer|min:1',
            'owner_id' => 'nullable|integer|min:1',
        ]);
        $provider = $request->user()->serviceProvider;
        $association = $data['association_id'];
        $provider->assignments()->enabled()->permitting('requests.manage')->where('association_id', $association)->firstOrFail();
        $owner = isset($data['owner_id']) ? $this->intake->owners($association)->findOrFail($data['owner_id']) : null;
        $order = $this->work->register($provider->id, $association, $data['service_id'], $this->intake->requestData($request, $association, $owner));

        return response()->json(['data' => $order->only('id', 'reference')], 201);
    }

    public function transition(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:acknowledge,start,complete,cancel,escalate,note',
            'note' => 'required_if:action,complete,cancel,note|nullable|string|max:4000',
            'shared' => 'sometimes|boolean',
        ]);
        $this->forOrder($request, $id, 'requests.manage', fn (ProviderWorkOrder $order) =>
            $this->work->transition($order, $data['action'], $data['note'] ?? null, $data['shared'] ?? false));

        return response()->json(['message' => 'تم تحديث الطلب.']);
    }

    public function schedule(Request $request, int $id): JsonResponse
    {
        $visit = $request->route('visit');
        $data = $request->validate([
            'scheduled_at' => 'required|date',
            'team' => 'required|string|max:200',
            'notes' => 'nullable|string|max:4000',
        ]);
        $item = $this->forOrder($request, $id, 'visits.manage', fn (ProviderWorkOrder $order) =>
            $this->work->schedule($order, $data, $visit ? $order->visits()->findOrFail($visit) : null));

        return response()->json(['data' => $item->only('id', 'reference')], $visit ? 200 : 201);
    }

    public function finishVisit(Request $request, int $id, int $visit): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:completed,cancelled', 'notes' => 'required|string|max:4000']);
        $this->forOrder($request, $id, 'visits.manage', fn (ProviderWorkOrder $order) =>
            $this->work->finishVisit($order, $order->visits()->findOrFail($visit), $data['status'], $data['notes']));

        return response()->json(['message' => 'تم تحديث الزيارة.']);
    }

    public function submitQuote(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:100000000|decimal:0,2',
            'scope' => 'required|string|max:4000',
        ]);
        $this->forOrder($request, $id, 'quotes.manage', fn (ProviderWorkOrder $order) => $this->work->submitQuote($order, $data));

        return response()->json(['message' => 'تم رفع عرض السعر للموافقة.'], 201);
    }

    public function attach(Request $request, int $id, ProviderEvents $events): JsonResponse
    {
        $file = $request->validate(['file' => 'required|file|mimes:pdf,jpg,jpeg,png,webp|max:5120'])['file'];
        $directory = "provider-requests/{$id}";
        $key = $file->hashName();
        $path = null;
        try {
            $attachment = $this->forOrder($request, $id, 'requests.manage', function (ProviderWorkOrder $order) use ($file, $directory, $key, $events, &$path) {
                abort_if(in_array($order->maintenance->status, ProviderWorkOrder::CLOSED_STATUSES, true), 409, 'الطلب مغلق.');
                abort_if($order->files()->count() >= 20, 422, 'يمكن إضافة 20 مرفقًا لكل طلب.');
                $path = $file->storeAs($directory, $key, 'local');
                abort_unless($path, 503, 'تعذر حفظ المرفق.');
                $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $file->getClientOriginalName()) ?: $key;
                $attachment = $order->files()->create([
                    'name' => Str::limit($name, 255, ''),
                    'path' => $path,
                    'size' => $file->getSize(),
                ]);
                $events->record($order, 'attachment');

                return $attachment;
            });
        } catch (Throwable $error) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }

        return response()->json(['data' => $attachment->only('id', 'name', 'size', 'created_at')], 201);
    }

    public function attachment(Request $request, int $id, int $file): StreamedResponse
    {
        $order = ProviderWorkOrder::accessible($request->user()->serviceProvider->id)->findOrFail($id);
        $item = $order->files()->findOrFail($file);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($item->path), 404);
        $name = str_replace(['%', '/', '\\'], '_', $item->name);

        return $disk->download($item->path, $name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function saveService(Request $request, ProviderCatalogue $catalogue): JsonResponse
    {
        $id = $request->route('id');
        $service = $this->work->locked($request->user()->serviceProvider->id, function (ServiceProvider $provider) use ($request, $catalogue, $id) {
            $grants = $provider->assignments()->enabled()->permitting('services.manage');
            if ($id) {
                $item = ProviderService::withContractAccess()->whereIn('assignment_id', $grants->select('id'))->findOrFail($id);
                $assignment = $item->assignment;
            } else {
                $data = $request->validate(['assignment_id' => 'required|integer|min:1']);
                $assignment = $grants->findOrFail($data['assignment_id']);
                $item = null;
            }
            return $catalogue->save($request, $assignment, $item, false);
        });

        return response()->json(['data' => $service->only('id', 'name')], $id ? 200 : 201);
    }

    private function forOrder(Request $request, int $id, string $permission, callable $action): mixed
    {
        return $this->work->locked($request->user()->serviceProvider->id, function (ServiceProvider $provider) use ($id, $permission, $action) {
            $order = ProviderWorkOrder::accessible($provider->id, $permission)->findOrFail($id);
            abort_unless($order->maintenance->association_id === $order->assignment->association_id, 404);
            return $action($order);
        });
    }
}
