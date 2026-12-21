<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanPayment extends Model
{
    protected $fillable = [
        'loan_id', 'receipt_no', 'payment_type', 'amount', 'gst_amount', 'collected_on', 'payer_member_id', 'collection_sheet_line_id',
        'reversal_of_id', 'collected_by', 'entered_by', 'reason', 'idempotency_key',
    ];

    protected $casts = ['amount' => 'decimal:2', 'collected_on' => 'date:Y-m-d'];

    /** Money that still counts: not a reversal and not reversed. */
    public function scopeLive($query)
    {
        return $query->where('payment_type', '!=', 'reversal')->whereDoesntHave('reversal');
    }

    public function reversal()
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public function allocations()
    {
        return $this->hasMany(LoanPaymentAllocation::class);
    }
}
