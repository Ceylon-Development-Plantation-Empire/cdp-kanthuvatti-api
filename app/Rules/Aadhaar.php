<?php

namespace App\Rules;

use App\Support\Verhoeff;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class Aadhaar implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = preg_replace('/\s+/', '', (string) $value);

        if (! preg_match('/^[2-9][0-9]{11}$/', $digits) || ! Verhoeff::isValid($digits)) {
            $fail('The :attribute must be a valid 12-digit Aadhaar number.');
        }
    }
}
