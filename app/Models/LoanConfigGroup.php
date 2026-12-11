<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanConfigGroup extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean', 'effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d'];

    public function plans()
    {
        return $this->belongsToMany(RepaymentPlan::class, 'config_group_plan');
    }

    public function ranges()
    {
        return $this->hasMany(LoanAmountRange::class)->orderBy('min_amount');
    }

    public function fees()
    {
        return $this->hasMany(DocumentationFee::class);
    }
}
