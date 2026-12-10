<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class Pan implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $normalized = strtoupper(preg_replace('/\s+/', '', (string) $value));

        if (! preg_match('/^[A-Z]{3}P[A-Z][0-9]{4}[A-Z]$/', $normalized)) {
            $fail('The :attribute must be a valid individual PAN.');
        }
    }
}
