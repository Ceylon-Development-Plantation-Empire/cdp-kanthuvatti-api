<?php

namespace App\Services\Access;

use App\Models\Branch;
use App\Models\User;

/** Which branches the signed-in user may read and write. */
class BranchScope
{
    public function __construct(private BranchAccessResolver $resolver) {}

    /** @return list<int> */
    public function ids(?User $user = null): array
    {
        $user ??= request()->user();

        if ($user->hasRole('Super Admin')) {
            return Branch::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $own = $user->employee?->branch_id;

        return array_values(array_unique(array_filter([...$this->resolver->branchIdsFor($user), $own === null ? null : (int) $own])));
    }

    /** Records of another branch are reported as missing, not forbidden. */
    public function ensure(?int $branchId): void
    {
        abort_unless($branchId !== null && in_array($branchId, $this->ids(), true), 404, 'Record not found');
    }
}
