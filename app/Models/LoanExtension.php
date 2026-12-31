<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A request to extend a running loan, and what was decided. Its figures and schedules are never changed. */
class LoanExtension extends Model
{
    protected $fillable = [
        'loan_id', 'extension_plan_id', 'plan_snapshot', 'group_loan_id', 'group_ref', 'status', 'cycle_no', 'open_marker', 'basis', 'method', 'missed_method', 'rate', 'weekly_amount',
        'installments', 'principal_each', 'first_due_date', 'reference_principal', 'outstanding_principal', 'basis_amount', 'interest_amount',
        'before_rows', 'after_rows', 'schedule_hash', 'reason', 'idempotency_key', 'requested_by', 'decided_by', 'decided_at', 'decision_reason',
    ];

    protected $casts = [
        'first_due_date' => 'date:Y-m-d', 'decided_at' => 'datetime', 'before_rows' => 'array', 'after_rows' => 'array', 'plan_snapshot' => 'array',
        'rate' => 'decimal:4', 'weekly_amount' => 'decimal:2', 'principal_each' => 'decimal:2', 'reference_principal' => 'decimal:2',
        'outstanding_principal' => 'decimal:2', 'basis_amount' => 'decimal:2', 'interest_amount' => 'decimal:2',
    ];

    protected $hidden = ['schedule_hash', 'idempotency_key', 'open_marker'];

    public function events()
    {
        return $this->hasMany(LoanExtensionEvent::class)->orderBy('id');
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function groupLoan()
    {
        return $this->belongsTo(GroupLoan::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
