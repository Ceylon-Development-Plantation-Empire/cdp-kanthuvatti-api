<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ScoreBand extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'min_score',
        'max_score',
        'outcome',
    ];

    protected $casts = [
        'min_score' => 'integer',
        'max_score' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(LoanProduct::class);
    }
}
