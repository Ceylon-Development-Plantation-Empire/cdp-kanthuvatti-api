<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GroupLoan extends Model
{
    use \App\Traits\BelongsToBranch;

    protected $guarded = ['id'];

    protected $casts = ['amount_per_member' => 'float', 'loan_date' => 'date:Y-m-d'];

    public function loans()
    {
        return $this->hasMany(Loan::class)->orderBy('id');
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }
}
