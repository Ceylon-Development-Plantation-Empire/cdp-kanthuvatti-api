<?php

namespace App\Traits;

use App\Models\Branch;
use App\Services\Access\AccessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope('branch_scope', function (Builder $builder) {
            if (AccessContext::isSystem()) {
                return;
            }

            $branchIds = AccessContext::branchIds();
            if ($branchIds === []) {
                $builder->whereRaw('1 = 0');

                return;
            }

            $builder->whereIn($builder->getModel()->qualifyColumn('branch_id'), $branchIds);
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
