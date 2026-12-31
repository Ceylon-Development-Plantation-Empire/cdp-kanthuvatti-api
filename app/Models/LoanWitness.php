<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanWitness extends Model
{
    protected $fillable = ['loan_id', 'witness_no', 'name', 'phone', 'address'];
}
