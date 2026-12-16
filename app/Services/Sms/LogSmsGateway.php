<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/** For development and tests: the message goes to the log and nowhere else. */
class LogSmsGateway implements SmsGateway
{
    public function send(string $phone, string $eventKey, string $message): ?string
    {
        Log::info('SMS (log driver)', ['event' => $eventKey, 'phone_last4' => substr($phone, -4), 'message' => $message]);

        return null;
    }
}
