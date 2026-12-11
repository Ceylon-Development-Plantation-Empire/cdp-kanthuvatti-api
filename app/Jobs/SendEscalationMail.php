<?php

namespace App\Jobs;

use App\Mail\EscalationMail;
use App\Models\NotificationDelivery;
use App\Services\Settings\SettingResolver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendEscalationMail implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $deliveryId, public string $title, public string $record) {}

    public function handle(SettingResolver $settings): void
    {
        $delivery = NotificationDelivery::findOrFail($this->deliveryId);
        $locale = $settings->get('notifications.mail_language');

        try {
            Mail::to($delivery->recipient)->send(new EscalationMail($this->title, $this->record, $locale === 'both' ? ['en', 'ta'] : [$locale]));
            $delivery->update(['status' => 'sent', 'sent_at' => now()]);
        } catch (Throwable $e) {
            // Only the kind of failure is kept: the full message can carry server details.
            $delivery->update(['status' => 'failed', 'error' => class_basename($e)]);
            report($e);
        }
    }
}
