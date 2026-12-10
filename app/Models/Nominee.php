<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Nominee extends Model
{
    protected $fillable = ['member_id', 'relationship_id', 'name_ta', 'name_en', 'mobile', 'address'];

    public function relationship()
    {
        return $this->belongsTo(Relationship::class);
    }
}
