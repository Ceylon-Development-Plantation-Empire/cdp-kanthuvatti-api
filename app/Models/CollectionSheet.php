<?php

namespace App\Models;

use App\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class CollectionSheet extends Model
{
    use BelongsToBranch;

    protected $guarded = ['id'];

    protected $casts = ['collection_date' => 'date:Y-m-d', 'entered_at' => 'datetime', 'verified_at' => 'datetime'];

    public function lines()
    {
        return $this->hasMany(CollectionSheetLine::class)->orderBy('group_id')->orderBy('member_id')->orderBy('installment_no');
    }

    public function centre()
    {
        return $this->belongsTo(Centre::class);
    }
}
