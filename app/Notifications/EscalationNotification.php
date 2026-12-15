<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** In-app reminder that something has waited too long. */
class EscalationNotification extends Notification
{
    public function __construct(
        private readonly string $event,
        private readonly string $title,
        private readonly string $subject,
        private readonly string $recordKey,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'ESCALATION', 'event_key' => $this->event, 'title' => $this->title,
            'message' => "{$this->title}: {$this->subject}", 'record_key' => $this->recordKey,
        ];
    }
}
