<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Nobody reports to themselves, directly or around a loop. */
class ReportingManager implements ValidationRule
{
    public function __construct(private ?int $userId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $seen = [];
        for ($id = (int) $value; $id; $id = (int) User::whereKey($id)->value('reporting_manager_id')) {
            if ($id === $this->userId || isset($seen[$id])) {
                $fail('The reporting manager would create a loop.');

                return;
            }
            $seen[$id] = true;
        }
    }
}
