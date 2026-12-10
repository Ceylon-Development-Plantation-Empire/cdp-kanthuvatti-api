<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RateCardSlab extends Model
{
    use HasFactory;

    protected $fillable = [
        'rate_card_id',
        'from_period',
        'to_period',
        'installment_amount',
    ];
}
