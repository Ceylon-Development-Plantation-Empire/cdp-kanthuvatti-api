<?php

namespace App\Models;

use App\Support\Status;
use Illuminate\Database\Eloquent\Model;

class CollectionSheet extends Model
{
    // Status is not fillable: only CollectionSheetService changes it.
    protected $fillable = [
        'sheet_no', 'centre_id', 'collection_date', 'collected_by', 'submitted_at', 'verified_by', 'verified_at', 'remarks', 'backdate_reason',
    ];

    protected $attributes = ['status' => Status::DRAFT];

    protected $casts = ['collection_date' => 'date:Y-m-d', 'submitted_at' => 'datetime', 'verified_at' => 'datetime'];

    public function centre()
    {
        return $this->belongsTo(Centre::class);
    }

    public function collector()
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function verifier()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function lines()
    {
        return $this->hasMany(CollectionSheetLine::class)->orderBy('id');
    }
}
