<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LoanInstallment extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'loan_id',
        'installment_no',
        'due_date',
        'principal_due',
        'interest_due',
        'total_due',
        'principal_paid',
        'interest_paid',
        'status',
        'settled_on',
        'days_late',
        'stage_name',
        'fee_due',
        'fee_paid',
    ];

    protected $casts = [
        'principal_due' => 'float',
        'interest_due' => 'float',
        'total_due' => 'float',
        'principal_paid' => 'float',
        'interest_paid' => 'float',
        'days_late' => 'integer',
        'fee_due' => 'float',
        'fee_paid' => 'float',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }
}
