<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What one payment, or its reversal, did to one member's share of a shared group loan. */
class GroupShareEntry extends Model
{
    protected $fillable = [
        'batch', 'group_loan_id', 'loan_id', 'member_id', 'loan_payment_id', 'allocation', 'amount',
        'member_before', 'member_after', 'group_before', 'group_after', 'idempotency_key',
    ];

    protected $casts = [
        'amount' => 'decimal:2', 'member_before' => 'decimal:2', 'member_after' => 'decimal:2',
        'group_before' => 'decimal:2', 'group_after' => 'decimal:2',
    ];

    protected $hidden = ['idempotency_key'];

    public function payment()
    {
        return $this->belongsTo(LoanPayment::class, 'loan_payment_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class);
    }
}
