<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Loan extends Model
{
    use \App\Traits\BelongsToBranch;

    /** The paper form has boxes for three approvers. */
    public const APPROVAL_LEVELS = 3;

    protected $guarded = ['id', 'active_key'];

    protected $casts = [
        'product_snapshot' => 'array',
        'config_snapshot' => 'array',
        'documentation_fee' => 'float',
        'principal' => 'float',
        'total_interest' => 'float',
        'total_payable' => 'float',
        'applied_on' => 'date',
        'loan_date' => 'date',
        'approved_on' => 'date',
        'disbursed_on' => 'date',
        'first_due_on' => 'date',
        'maturity_on' => 'date',
    ];

    public function member()
    {
        // The loan's own branch decides visibility; its member stays readable.
        return $this->belongsTo(Member::class)->withTrashed()->withoutGlobalScope('branch_scope');
    }

    public function product()
    {
        return $this->belongsTo(LoanProduct::class, 'product_id');
    }

    public function witnesses()
    {
        return $this->hasMany(LoanWitness::class)->orderBy('sort_order');
    }

    public function installments()
    {
        return $this->hasMany(LoanInstallment::class)->orderBy('installment_no');
    }

    public function approvals()
    {
        return $this->hasMany(LoanApproval::class)->orderBy('id');
    }
}
