<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanInstallment extends Model
{
    protected $fillable = [
        'loan_id', 'installment_no', 'stage_no', 'due_date', 'principal_due', 'interest_due', 'fee_due',
        'principal_paid', 'interest_paid', 'fee_paid', 'status', 'settled_on',
    ];

    protected $casts = [
        'due_date' => 'date:Y-m-d', 'settled_on' => 'date:Y-m-d',
        'principal_due' => 'decimal:2', 'interest_due' => 'decimal:2', 'fee_due' => 'decimal:2',
        'principal_paid' => 'decimal:2', 'interest_paid' => 'decimal:2', 'fee_paid' => 'decimal:2',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    /** Still to be paid: neither settled nor waived. */
    public function scopeOpen($query)
    {
        return $query->whereIn('status', ['due', 'partial']);
    }
}
