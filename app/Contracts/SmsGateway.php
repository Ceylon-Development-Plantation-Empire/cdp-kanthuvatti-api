<?php

namespace App\Contracts;

interface SmsGateway
{
    /**
     * Send an SMS using a DLT-registered template.
     *
     * @param  array<string, string|int>  $variables
     */
    public function send(string $phone, string $templateId, array $variables = []): bool;
}
