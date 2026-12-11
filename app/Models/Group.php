<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Group extends Model
{
    use \App\Traits\BelongsToBranch;
    use HasFactory;

    protected $fillable = [
        'centre_id',
        'branch_id',
        'code',
        'name',
        'gender_policy',
        'repayment_frequency',
        'repayment_weekday',
        'repayment_month_day',
        'fixed_tenure_periods',
        'formed_on',
        'is_active',
    ];

    protected $casts = [
        'gender_policy' => 'string',
        'repayment_frequency' => 'string',
        'repayment_weekday' => 'integer',
        'repayment_month_day' => 'integer',
        'fixed_tenure_periods' => 'integer',
    ];

    public function centre()
    {
        return $this->belongsTo(Centre::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function members()
    {
        return $this->hasMany(Member::class);
    }
}
