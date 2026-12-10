<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LoanFee extends Model
{
    use HasFactory;

    protected $fillable = [
        'loan_id',
        'product_fee_id',
        'amount',
        'gst_amount',
        'collect_mode',
        'receipt_no',
        'collected_at',
        'collected_by',
    ];

    protected $casts = [
        'amount' => 'decimal:14,2',
        'gst_amount' => 'decimal:14,2',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function productFee()
    {
        return $this->belongsTo(ProductFee::class);
    }

    public function collector()
    {
        return $this->belongsTo(User::class, 'collected_by');
    }
}
