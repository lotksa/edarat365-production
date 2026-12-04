<?php

namespace App\Support;

use App\Models\Association;
use App\Models\Contract;
use App\Models\ProviderEvent;
use App\Models\ProviderService;
use App\Models\ProviderVisit;
use App\Models\ProviderWorkOrder;
use App\Models\ServiceProviderAssignment;
use App\Services\ProviderEvents;

final class ProviderData
{
    public const ORDER_RELATIONS = ['assignment.association', 'maintenance.unit', 'maintenance.property', 'service', 'contract', 'quote'];

    public static function association(Association $association): array
    {
        return $association->only('id', 'association_number', 'name', 'name_en', 'status', 'city');
    }

    public static function grant(ServiceProviderAssignment $assignment): array
    {
        return self::association($assignment->association) + [
            'assignment_id' => $assignment->id,
            'permissions' => $assignment->permissions,
        ];
    }

    public static function contract(?Contract $contract): ?array
    {
        return $contract?->only('id', 'contract_number', 'contract_name', 'status', 'association_id', 'start_date', 'end_date');
    }

    public static function service(ProviderService $service): array
    {
        return $service->only(
            'id', 'name', 'category', 'billing', 'price', 'billing_unit', 'response_hours', 'target_hours',
            'scope', 'acceptance', 'exclusions', 'frequency', 'is_active', 'assignment_id', 'contract_id',
        ) + [
            'association' => self::association($service->assignment->association),
            'contract' => self::contract($service->contract),
        ];
    }

    public static function order(ProviderWorkOrder $order, bool $owner = false): array
    {
        $item = $order->maintenance;
        $scheduled = $order->scheduled_visits_exists ?? $order->scheduledVisits()->exists();
        $status = match ($item->status) {
            'completed', 'closed' => 'completed',
            'in_progress' => 'progress',
            'cancelled' => 'cancelled',
            default => match (true) {
                $order->quote?->status === 'pending' => 'awaiting',
                $order->responded_at === null => 'new',
                $scheduled => 'scheduled',
                default => 'ready',
            },
        };

        $data = $order->only('id', 'reference', 'assignment_id', 'billing', 'price', 'respond_by', 'due_at', 'responded_at', 'escalated_at', 'created_at') + [
            'status' => $status,
            'title' => $item->title,
            'description' => $item->description,
            'priority' => $item->priority,
            'location' => $item->location,
            'property' => $item->property?->name,
            'unit' => $item->unit?->unit_number,
            'scheduled_date' => $item->scheduled_date,
            'resolution_notes' => $item->resolution_notes,
            'association' => self::association($order->assignment->association),
            'service' => $order->service->only('id', 'name', 'category', 'billing_unit'),
            'quote' => $order->quote?->only('amount', 'scope', 'status', 'decision_note', 'reviewed_at'),
        ];
        if (! $owner) {
            $data += [
                'maintenance_id' => $item->id,
                'contract' => self::contract($order->contract),
                'overdue' => $status === 'new' && $order->respond_by->isPast(),
            ];
        }
        return $data;
    }

    public static function visit(ProviderVisit $visit): array
    {
        return $visit->only('id', 'reference', 'scheduled_at', 'team', 'status', 'notes') + [
            'request_id' => $visit->provider_work_order_id,
            'request_reference' => $visit->workOrder->reference,
            'title' => $visit->workOrder->maintenance->title,
            'association' => self::association($visit->workOrder->assignment->association),
        ];
    }

    public static function event(ProviderEvent $event): array
    {
        return $event->only('id', 'event', 'note', 'read_at', 'mail_status', 'mail_recipient', 'mailed_at', 'created_at') + [
            'title' => ProviderEvents::LABELS[$event->event],
            'request_id' => $event->provider_work_order_id,
            'reference' => $event->workOrder->reference,
        ];
    }
}
