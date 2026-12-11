<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\ApprovalLevel;
use App\Models\Loan;
use App\Models\User;

/** Approval levels come from the approval_levels table; only permissions are checked, never roles. */
class ApprovalService
{
    /** The level this loan waits at, or null when every active level has approved. */
    public function next(Loan $loan): ?ApprovalLevel
    {
        $lastReturn = (int) $loan->approvals()->where('decision', 'returned')->max('id');
        $done = (int) $loan->approvals()->where('id', '>', $lastReturn)->where('decision', 'approved')->max('level');

        return ApprovalLevel::active()->where('level_no', '>', $done)->first();
    }

    /** The waiting level, if this user holds its permission. */
    public function mayDecide(Loan $loan, User $user): ?ApprovalLevel
    {
        $level = $this->next($loan);

        return $level && $user->can($level->permission_name) ? $level : null;
    }

    public function levelFor(Loan $loan, int $userId): ApprovalLevel
    {
        return $this->mayDecide($loan, User::findOrFail($userId))
            ?? throw new BusinessException('You cannot decide at this approval level.', 403);
    }
}
