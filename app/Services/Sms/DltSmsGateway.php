<?php

namespace App\Services\Sms;

/**
 * India DLT. No provider has been chosen, so nothing is sent and the delivery is recorded as failed, never
 * as sent. The provider call, with its registered template ids, goes here.
 */
class DltSmsGateway implements SmsGateway
{
    public function send(string $phone, string $eventKey, string $message): ?string
    {
        return 'No DLT provider is connected yet';
    }
}
