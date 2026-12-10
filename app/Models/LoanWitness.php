<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LoanWitness extends Model
{
    use HasFactory;

    protected $fillable = [
        'loan_id',
        'name',
        'phone',
        'address',
        'sort_order',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }
}
