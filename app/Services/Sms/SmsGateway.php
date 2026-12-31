<?php

namespace App\Services\Sms;

/** One text message. The driver is the setting notifications.sms_driver. */
interface SmsGateway
{
    /** @return ?string why it was not sent, or null when it was */
    public function send(string $phone, string $eventKey, string $message): ?string;
}
