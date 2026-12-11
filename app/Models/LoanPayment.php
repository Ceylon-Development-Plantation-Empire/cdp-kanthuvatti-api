<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/** Append-only: a wrong payment is corrected by a reversal row with a negative amount. */
class LoanPayment extends Model
{
    use BelongsToBranch;

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'float', 'collected_on' => 'date:Y-m-d', 'entered_at' => 'datetime'];

    protected function inheritedBranchId(): ?int
    {
        return Loan::withoutGlobalScope('branch_scope')->whereKey($this->loan_id)->value('branch_id');
    }
}
