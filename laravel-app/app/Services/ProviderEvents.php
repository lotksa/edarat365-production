<?php

namespace App\Services;

use App\Models\ProviderEvent;
use App\Models\ProviderWorkOrder;
use App\Models\Setting;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class ProviderEvents
{
    public const LABELS = [
        'incoming' => ['طلب خدمة جديد', 'New service request'],
        'acknowledged' => ['تمت مراجعة الطلب', 'Request acknowledged'],
        'visit' => ['تم تحديث موعد الزيارة', 'Site visit updated'],
        'visit_finished' => ['تم تحديث نتيجة الزيارة', 'Site visit result updated'],
        'quote' => ['عرض سعر بانتظار الموافقة', 'Quote awaiting approval'],
        'quote_approved' => ['تم اعتماد عرض السعر', 'Quote approved'],
        'quote_rejected' => ['تم رفض عرض السعر', 'Quote rejected'],
        'started' => ['بدأ تنفيذ الطلب', 'Work started'],
        'completed' => ['اكتمل تنفيذ الطلب', 'Work completed'],
        'cancelled' => ['ألغي الطلب', 'Request cancelled'],
        'escalated' => ['تصعيد تأخر الاستجابة', 'Response deadline escalation'],
        'note' => ['ملاحظة داخلية', 'Internal request note'],
        'shared_note' => ['تحديث لصاحب الطلب', 'Update shared with requester'],
        'attachment' => ['أضيف مرفق للطلب', 'Request attachment added'],
    ];

    public const MAIL_EVENTS = [
        'incoming' => 'incoming',
        'visit' => 'visit',
        'quote' => 'quote',
        'quote_approved' => 'quote',
        'quote_rejected' => 'quote',
        'escalated' => 'priority',
        'completed' => 'closed',
        'cancelled' => 'closed',
    ];

    public const PREFERENCES = ['incoming', 'visit', 'quote', 'priority', 'closed'];

    public function record(ProviderWorkOrder $order, string $event, ?string $note = null): void
    {
        $provider = $order->assignment->provider;
        $mail = self::MAIL_EVENTS[$event] ?? null;
        $prefs = $provider->email_events ?? self::PREFERENCES;
        $recipient = $mail && in_array($mail, $prefs, true) ? ($provider->contact_email ?: $provider->user->email) : null;
        $entry = $order->events()->create([
            'event' => $event,
            'note' => $note,
            'mail_status' => $recipient ? 'pending' : 'disabled',
            'mail_recipient' => $recipient,
        ]);

        if ($recipient) {
            DB::afterCommit(fn () => $this->deliver($entry->id, $provider->id, $order->id));
        }
    }

    private function deliver(int $id, int $providerId, int $orderId): void
    {
        $entry = ProviderEvent::findOrFail($id);
        $order = ProviderWorkOrder::accessible($providerId)->find($orderId);
        if (! $order) {
            $entry->update(['mail_status' => 'disabled', 'mail_recipient' => null]);
            return;
        }
        $title = self::LABELS[$entry->event][0];
        $login = rtrim(config('services.provider_portal.origin'), '/').'/login';
        $body = "{$title}\nرقم الطلب {$order->reference}\nتابع التفاصيل في بوابة مقدمي الخدمات\n{$login}";

        try {
            $accepted = $this->mailer()->raw($body, fn ($message) => $message->to($entry->mail_recipient)->subject($title));
            $entry->update(['mail_status' => $accepted ? 'accepted' : 'failed', 'mailed_at' => $accepted ? now() : null]);
        } catch (Throwable $exception) {
            Log::warning('Provider notification email failed.', ['event_id' => $entry->id, 'exception' => $exception::class]);
            $entry->update(['mail_status' => 'failed']);
        }
    }

    private function mailer(): Mailer
    {
        $settings = Setting::getByKey('mail');
        if (empty($settings['smtp_host'])) {
            return Mail::mailer();
        }

        $encryption = $settings['smtp_encryption'] ?? 'tls';
        $mailer = Mail::build([
            'transport' => 'smtp',
            'scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
            'host' => $settings['smtp_host'],
            'port' => (int) ($settings['smtp_port'] ?? 587),
            'username' => ($settings['smtp_username'] ?? null) ?: null,
            'password' => ($settings['smtp_password'] ?? null) ?: null,
            'auto_tls' => $encryption !== 'none',
            'require_tls' => $encryption === 'tls',
            'timeout' => 10,
        ]);
        $mailer->alwaysFrom(
            ($settings['from_address'] ?? null) ?: config('mail.from.address'),
            ($settings['from_name'] ?? null) ?: config('mail.from.name'),
        );

        return $mailer;
    }
}
