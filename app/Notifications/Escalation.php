<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class Escalation extends Notification
{
    public function __construct(private string $event, private string $title, private string $subject, private string $recordKey) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['event' => $this->event, 'title' => $this->title, 'message' => $this->subject, 'record' => $this->recordKey];
    }
}
