<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Centre extends Model
{
    use \App\Traits\BelongsToBranch;
    use HasFactory;

    protected $fillable = [
        'branch_id',
        'code',
        'name',
        'village',
        'default_meeting_day',
        'meeting_place',
        'field_officer_user_id',
        'formed_on',
        'is_active',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function groups()
    {
        return $this->hasMany(Group::class);
    }
}
