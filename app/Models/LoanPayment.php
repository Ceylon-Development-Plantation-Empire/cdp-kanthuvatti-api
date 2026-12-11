<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanPayment extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'float', 'paid_on' => 'date:Y-m-d'];
}
