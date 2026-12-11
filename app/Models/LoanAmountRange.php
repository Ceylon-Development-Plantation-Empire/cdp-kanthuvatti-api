<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoanAmountRange extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['is_active' => 'boolean'];

    public function rules()
    {
        return $this->hasMany(StageRule::class);
    }
}
