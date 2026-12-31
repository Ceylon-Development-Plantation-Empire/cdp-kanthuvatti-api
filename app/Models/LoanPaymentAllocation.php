<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanPaymentAllocation extends Model
{
    protected $fillable = ['loan_payment_id', 'loan_installment_id', 'principal', 'interest', 'fee'];

    protected $casts = ['principal' => 'decimal:2', 'interest' => 'decimal:2', 'fee' => 'decimal:2'];
}
