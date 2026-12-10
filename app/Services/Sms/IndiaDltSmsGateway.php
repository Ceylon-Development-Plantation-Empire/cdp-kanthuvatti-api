<?php

namespace App\Services\Sms;

use App\Contracts\SmsGateway;
use Illuminate\Support\Facades\Log;

class IndiaDltSmsGateway implements SmsGateway
{
    public function send(string $phone, string $templateId, array $variables = []): bool
    {
        if (blank(config('services.sms.api_key'))) {
            Log::info('SMS skipped (gateway not configured)', [
                'template_id' => $templateId,
                'phone_last4' => substr($phone, -4),
            ]);

            return true;
        }

        // DLT provider HTTP integration goes here when credentials are provisioned.
        return true;
    }
}
