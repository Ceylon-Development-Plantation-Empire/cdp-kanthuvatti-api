<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Membership extends Model
{
    protected $fillable = ['member_id', 'member_group_id', 'centre_id', 'role', 'from_date', 'to_date', 'reason', 'changed_by'];

    protected $casts = ['from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d'];

    public function member()
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }
}
