<?php

namespace App\Traits;

use App\Models\Branch;
use App\Services\Access\AccessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reads are limited to the signed-in user's branches, and every save or delete needs the record's
 * own branch to be active with transactions enabled. AccessContext::runAsSystem() lifts both.
 */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope('branch_scope', function (Builder $builder) {
            if (AccessContext::isSystem()) {
                return;
            }

            $builder->whereIn($builder->getModel()->qualifyColumn('branch_id'), AccessContext::branchIds());
        });

        $guard = function (Model $model) {
            $model->branch_id ??= $model->inheritedBranchId();
            if (AccessContext::isSystem() || ! auth('api')->hasUser()) {
                return;
            }
            // Both ends of a move must be open for business.
            foreach (array_unique(array_filter([$model->getOriginal('branch_id'), $model->branch_id])) as $branchId) {
                AccessContext::assertWritable((int) $branchId);
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    /** For records whose branch comes from a parent. */
    protected function inheritedBranchId(): ?int
    {
        return null;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
