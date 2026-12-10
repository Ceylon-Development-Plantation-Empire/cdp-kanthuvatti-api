<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LoanCoSigner extends Model
{
    use HasFactory;

    protected $fillable = [
        'loan_id',
        'member_relation_id',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }

    public function memberRelation()
    {
        return $this->belongsTo(MemberRelation::class);
    }
}
