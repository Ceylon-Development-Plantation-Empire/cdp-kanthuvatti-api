<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CreditScoreSnapshot extends Model
{
    use HasFactory;

    protected $fillable = [
        'member_id',
        'loan_id',
        'score',
        'components',
        'config_version',
        'calculated_at',
    ];

    protected $casts = [
        'components' => 'array',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }
}
