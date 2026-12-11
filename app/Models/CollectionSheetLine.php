<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CollectionSheetLine extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    public function covers()
    {
        return $this->hasMany(CollectionSheetCover::class);
    }

    public function member()
    {
        return $this->belongsTo(Member::class)->withTrashed()->withoutGlobalScope('branch_scope');
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class);
    }
}
