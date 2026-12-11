<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentationFee extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['is_enabled' => 'boolean', 'effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d'];
}
