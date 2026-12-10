<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CreditScoreConfig extends Model
{
    use HasFactory;

    protected $fillable = [
        'weights',
        'thresholds',
        'is_active',
        'effective_from',
    ];

    protected $casts = [
        'weights' => 'array',
        'thresholds' => 'array',
    ];
}
