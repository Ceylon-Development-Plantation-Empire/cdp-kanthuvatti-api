<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanPayment extends Model
{
    use \App\Traits\BelongsToBranch;

    protected $guarded = ['id'];

    protected function inheritedBranchId(): ?int
    {
        return Loan::withoutGlobalScope('branch_scope')->whereKey($this->loan_id)->value('branch_id');
    }

    protected $casts = ['amount' => 'float', 'paid_on' => 'date:Y-m-d'];
}
