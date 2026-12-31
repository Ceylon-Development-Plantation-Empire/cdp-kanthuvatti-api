<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GroupLoan extends Model
{
    protected $fillable = [
        'group_loan_no', 'member_group_id', 'branch_id', 'structure', 'repayment_plan_id', 'amount_per_member', 'interest_rate',
        'fee_rate', 'loan_date', 'purpose', 'place', 'created_by',
        'loan_type_id', 'loan_product_id', 'product_snapshot',
    ];

    protected $casts = ['amount_per_member' => 'decimal:2', 'interest_rate' => 'decimal:6', 'fee_rate' => 'decimal:6', 'loan_date' => 'date:Y-m-d', 'product_snapshot' => 'array'];

    public function loans()
    {
        return $this->hasMany(Loan::class)->orderBy('id');
    }

    public function memberGroup()
    {
        return $this->belongsTo(MemberGroup::class);
    }

    public function plan()
    {
        return $this->belongsTo(RepaymentPlan::class, 'repayment_plan_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
