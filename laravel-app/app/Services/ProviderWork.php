<?php

namespace App\Services;

use App\Models\MaintenanceRequest;
use App\Models\ProviderService;
use App\Models\ProviderVisit;
use App\Models\ProviderWorkOrder;
use App\Models\ServiceProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProviderWork
{
    public function __construct(private ProviderEvents $events) {}

    public function locked(int $providerId, callable $action): mixed
    {
        return DB::transaction(function () use ($providerId, $action) {
            $provider = ServiceProvider::lockForUpdate()->findOrFail($providerId);
            abort_unless($provider->is_active && $provider->user->is_active, 403, 'حساب مقدم الخدمة موقوف.');

            return $action($provider);
        }, 3);
    }

    public function register(int $providerId, int $associationId, int $serviceId, array $data, ?int $existingId = null, string $source = 'provider'): ProviderWorkOrder
    {
        return $this->locked($providerId, function (ServiceProvider $provider) use ($associationId, $serviceId, $data, $existingId, $source) {
            $service = ProviderService::bookable()->whereHas('assignment', fn (Builder $grant) => $grant
                ->where('service_provider_id', $provider->id)->where('association_id', $associationId))
                ->with('assignment')->findOrFail($serviceId);

            if ($existingId !== null) {
                $maintenance = MaintenanceRequest::where('association_id', $associationId)->lockForUpdate()->findOrFail($existingId);
                abort_unless($maintenance->status === 'open' && ! $maintenance->providerWorkOrder()->exists(), 409, 'الطلب غير متاح للتكليف.');
                $maintenance->update(['assigned_to' => $provider->name]);
            } else {
                $maintenance = MaintenanceRequest::create($data + [
                    'association_id' => $associationId,
                    'assigned_to' => $provider->name,
                    'type' => 'service_provider',
                    'category' => $service->category,
                    'status' => 'open',
                ]);
            }

            $order = ProviderWorkOrder::create([
                'assignment_id' => $service->assignment_id,
                'maintenance_request_id' => $maintenance->id,
                'provider_service_id' => $service->id,
                'contract_id' => $service->contract_id,
                'reference' => $this->number('request'),
                'source' => $existingId === null ? $source : 'administration',
                'service_scope' => $service->scope,
                'billing' => $service->billing,
                'price' => $service->price,
                'respond_by' => now()->addHours($service->response_hours),
                'due_at' => now()->addHours($service->target_hours),
            ]);
            $this->events->record($order, 'incoming');
            if ($existingId === null) {
                $this->notifyMaintenance($maintenance, 'maintenance.created');
            }

            return $order;
        });
    }

    public function transition(ProviderWorkOrder $order, string $action, ?string $note, bool $shared = false): void
    {
        $maintenance = $order->maintenance()->lockForUpdate()->firstOrFail();
        abort_if(in_array($maintenance->status, ProviderWorkOrder::CLOSED_STATUSES, true), 409, 'الطلب مغلق.');
        $event = match ($action) {
            'acknowledge' => $this->acknowledge($order),
            'start' => $this->start($order, $maintenance),
            'complete' => $this->complete($order, $maintenance, $note),
            'cancel' => $this->cancel($order, $maintenance, $note),
            'escalate' => $this->escalate($order),
            'note' => $shared && $maintenance->owner_id ? 'shared_note' : 'note',
        };
        $this->events->record($order, $event, $note);
        if (in_array($event, ['started', 'completed', 'cancelled'], true)) {
            $this->notifyMaintenance($maintenance, $event === 'completed' ? 'maintenance.completed' : 'maintenance.status_changed');
        }
    }

    public function schedule(ProviderWorkOrder $order, array $data, ?ProviderVisit $visit): ProviderVisit
    {
        $this->assertReady($order);
        abort_if(in_array($order->maintenance->status, ProviderWorkOrder::CLOSED_STATUSES, true), 409, 'الطلب مغلق.');
        abort_if($visit && $visit->status !== 'scheduled', 409, 'الزيارة منتهية.');
        abort_if(! $visit && $order->scheduledVisits()->exists(), 409, 'يوجد موعد مجدول لهذا الطلب.');

        $data['scheduled_at'] = Carbon::parse($data['scheduled_at'], 'Asia/Riyadh')->utc();
        if ($data['scheduled_at']->isPast()) {
            throw ValidationException::withMessages(['scheduled_at' => 'اختر موعدًا قادمًا للزيارة.']);
        }
        $visit = $visit ? tap($visit)->update($data) : $order->visits()->create($data + ['reference' => $this->number('visit')]);
        $order->maintenance->update(['scheduled_date' => $visit->scheduled_at->copy()->setTimezone('Asia/Riyadh')->toDateString()]);
        $this->events->record($order, 'visit', $visit->reference);

        return $visit;
    }

    public function finishVisit(ProviderWorkOrder $order, ProviderVisit $visit, string $status, string $notes): void
    {
        abort_if($visit->status !== 'scheduled' || in_array($order->maintenance->status, ProviderWorkOrder::CLOSED_STATUSES, true), 409, 'الزيارة منتهية.');
        $visit->update(['status' => $status, 'notes' => $notes]);
        $order->maintenance->update(['scheduled_date' => null]);
        $this->events->record($order, 'visit_finished', $visit->reference);
    }

    public function submitQuote(ProviderWorkOrder $order, array $data): void
    {
        abort_unless($order->billing === 'quote' && $order->maintenance->status === 'open'
            && ! in_array($order->quote?->status, ['pending', 'approved'], true), 409, 'الطلب غير متاح لعرض سعر جديد.');
        $order->quote()->create($data);
        $order->update(['responded_at' => $order->responded_at ?? now()]);
        $order->maintenance->update(['status' => 'on_hold']);
        $this->events->record($order, 'quote');
    }

    public function reviewQuote(ProviderWorkOrder $order, string $decision, ?string $note, int $reviewer): void
    {
        $quote = $order->quote;
        abort_unless($quote?->status === 'pending' && $order->maintenance->status === 'on_hold', 409, 'تمت مراجعة العرض أو تغيرت حالة الطلب.');
        $quote->update(['status' => $decision, 'decision_note' => $note, 'reviewed_by' => $reviewer, 'reviewed_at' => now()]);
        $order->maintenance->update(['status' => 'open', 'estimated_cost' => $decision === 'approved' ? $quote->amount : null]);
        $this->events->record($order, $decision === 'approved' ? 'quote_approved' : 'quote_rejected', $note);
    }

    private function number(string $kind): string
    {
        $year = (int) now('Asia/Riyadh')->format('Y');
        $key = ['kind' => $kind, 'year' => $year];
        DB::table('provider_number_sequences')->insertOrIgnore($key + ['value' => 0]);
        $sequence = DB::table('provider_number_sequences')->where($key);
        $value = (int) $sequence->lockForUpdate()->value('value') + 1;
        abort_if($value > 999999, 409, 'تم استنفاد الأرقام المتاحة لهذه السنة.');
        $sequence->update(['value' => $value]);

        return sprintf('%04d%06d', $year, $value);
    }

    private function acknowledge(ProviderWorkOrder $order): string
    {
        abort_if($order->responded_at, 409, 'تمت مراجعة الطلب مسبقًا.');
        $order->update(['responded_at' => now()]);
        return 'acknowledged';
    }

    private function assertReady(ProviderWorkOrder $order): void
    {
        abort_unless($order->responded_at && ($order->billing !== 'quote' || $order->quote?->status === 'approved'),
            409, 'راجع الطلب واحصل على موافقة الجمعية على عرض السعر عند الحاجة.');
    }

    private function start(ProviderWorkOrder $order, MaintenanceRequest $maintenance): string
    {
        $this->assertReady($order);
        abort_unless($maintenance->status === 'open', 409, 'الطلب غير جاهز للتنفيذ.');
        $maintenance->update(['status' => 'in_progress']);
        return 'started';
    }

    private function complete(ProviderWorkOrder $order, MaintenanceRequest $maintenance, string $note): string
    {
        abort_unless($maintenance->status === 'in_progress' && ! $order->scheduledVisits()->exists(), 409, 'أنهِ الزيارات المجدولة قبل إكمال الطلب.');
        $maintenance->update([
            'status' => 'completed',
            'completed_date' => now('Asia/Riyadh')->toDateString(),
            'resolution_notes' => $note,
            'actual_cost' => match ($order->billing) {
                'quote' => $order->quote?->amount,
                'fixed' => $order->price,
                default => 0,
            },
        ]);
        return 'completed';
    }

    private function cancel(ProviderWorkOrder $order, MaintenanceRequest $maintenance, string $note): string
    {
        $order->scheduledVisits()->update(['status' => 'cancelled']);
        if ($order->quote?->status === 'pending') {
            $order->quote->update(['status' => 'cancelled']);
        }
        $maintenance->update(['status' => 'cancelled', 'resolution_notes' => $note, 'scheduled_date' => null]);
        return 'cancelled';
    }

    private function escalate(ProviderWorkOrder $order): string
    {
        abort_if($order->responded_at || $order->escalated_at || $order->respond_by->isFuture(), 409, 'التصعيد متاح للطلب المتأخر الذي لم تتم مراجعته.');
        $order->update(['escalated_at' => now()]);
        return 'escalated';
    }

    private function notifyMaintenance(MaintenanceRequest $maintenance, string $event): void
    {
        DB::afterCommit(fn () => Notifier::dispatch($event, [
            'subject' => $maintenance,
            'owner_id' => $maintenance->owner_id,
            'data' => $maintenance->only('id', 'title', 'priority', 'status'),
        ]));
    }
}
