<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfigVersion extends Model
{
    protected $guarded = ['id'];

    const UPDATED_AT = null;

    protected $casts = ['snapshot' => 'array'];
}
