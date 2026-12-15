<?php

namespace App\Models;

use App\Support\Status;
use Illuminate\Database\Eloquent\Model;

class Loan extends Model
{
    // Status is not fillable: only the approval cycle changes it, together with an event row.
    protected $fillable = [
        'loan_no', 'member_id', 'branch_id', 'member_group_id', 'group_loan_id', 'repayment_plan_id', 'plan_version',
        'terms_snapshot', 'principal', 'interest_rate', 'fee_rate', 'loan_date', 'purpose', 'place',
        'rate_override_reason', 'rate_override_by', 'payout_mode', 'payout_reference', 'created_by',
    ];

    protected $hidden = ['open_marker'];

    protected $attributes = ['status' => Status::FORMING];

    protected $casts = [
        'terms_snapshot' => 'array', 'principal' => 'decimal:2', 'interest_rate' => 'decimal:4',
        'fee_rate' => 'decimal:4', 'loan_date' => 'date:Y-m-d',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function memberGroup()
    {
        return $this->belongsTo(MemberGroup::class);
    }

    public function groupLoan()
    {
        return $this->belongsTo(GroupLoan::class);
    }

    public function plan()
    {
        return $this->belongsTo(RepaymentPlan::class, 'repayment_plan_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function rateOverrider()
    {
        return $this->belongsTo(User::class, 'rate_override_by');
    }

    /** Papers kept for this loan (member documents with this loan_id), every version. */
    public function documents()
    {
        return $this->hasMany(MemberDocument::class);
    }

    public function witnesses()
    {
        return $this->hasMany(LoanWitness::class)->orderBy('witness_no');
    }

    public function installments()
    {
        return $this->hasMany(LoanInstallment::class)->orderBy('installment_no');
    }

    public function payments()
    {
        return $this->hasMany(LoanPayment::class)->orderBy('id');
    }

    public function events()
    {
        return $this->hasMany(LoanEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function customFieldValues()
    {
        return $this->hasMany(CustomFieldValue::class);
    }
}
