<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CollectionSheetLine extends Model
{
    protected $fillable = ['collection_sheet_id', 'loan_installment_id', 'expected_amount'];

    protected $casts = ['expected_amount' => 'decimal:2'];

    public function installment()
    {
        return $this->belongsTo(LoanInstallment::class, 'loan_installment_id');
    }

    public function payments()
    {
        return $this->hasMany(LoanPayment::class)->orderBy('id');
    }
}
