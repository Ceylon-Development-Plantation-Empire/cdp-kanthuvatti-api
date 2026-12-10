<?php

namespace App\Rules;

use App\Models\Employee;
use App\Support\SensitiveValue;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Duplicate check on the keyed hash, since the number itself is encrypted. */
class UniqueIdNumber implements ValidationRule
{
    public function __construct(private ?int $ignoreEmployeeId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $taken = Employee::where('id_number_hash', SensitiveValue::hash((string) $value))
            ->when($this->ignoreEmployeeId, fn ($query, $id) => $query->whereKeyNot($id))
            ->exists();

        if ($taken) {
            $fail('The ID number has already been taken.');
        }
    }
}
