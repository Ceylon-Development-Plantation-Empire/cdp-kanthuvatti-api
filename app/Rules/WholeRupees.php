<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * "980" and "980.00" are rupees, "980.50" is not. Money entered by a person is always whole rupees,
 * whatever a plan's rounding unit is.
 */
class WholeRupees implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_numeric($value) && ! preg_match('/^-?\d+(\.0*)?$/', (string) $value)) {
            $fail(__('Enter the amount in whole rupees.'));
        }
    }
}
