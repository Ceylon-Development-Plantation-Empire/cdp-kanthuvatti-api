<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RateCard extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'principal_amount',
        'tenure_periods',
        'interest_amount',
        'is_active',
    ];
}
