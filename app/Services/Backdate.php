<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;

/** The date money moved: today, unless the user may enter an earlier one. */
class Backdate
{
    public static function today(): string
    {
        return Carbon::now('Asia/Kolkata')->toDateString();
    }

    /** @param  ?string  $notBefore  the date of the step before this one on the same loan */
    public static function resolve(?string $date, ?string $reason, User $user, int $branchId, ?string $notBefore, string $field): string
    {
        $today = self::today();
        if ($date === null || $date === $today) {
            return $today;
        }
        if ($date > $today) {
            throw new RuleException('The date cannot be in the future.', $field);
        }
        if (! $user->can('Loan Backdate')) {
            throw new RuleException('You may not enter an earlier date.', null, 403);
        }
        // Layer 2 (spec 5F): backdating needs the permission and the Super Admin role.
        if (! $user->hasRole('Super Admin')) {
            throw new RuleException('Only Super Admin can enter an earlier date.', null, 403);
        }
        $max = (int) Setting::get('loan.backdate_max_days', $branchId);
        if (Carbon::parse($date)->diffInDays(Carbon::parse($today)) > $max) {
            throw new RuleException($max ? "The date can be at most {$max} days back." : 'Backdating is switched off.', $field);
        }
        if (trim((string) $reason) === '') {
            throw new RuleException('Give the reason for the earlier date.', 'backdate_reason');
        }
        if ($notBefore !== null && $date < $notBefore) {
            throw new RuleException("The date cannot be earlier than {$notBefore}, the step before this one.", $field);
        }

        return $date;
    }
}
