<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DocumentTemplate extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'version',
        'paper',
        'orientation',
        'requires_signed_copy',
        'is_active',
        'effective_from',
        'status',
        'layout',
    ];

    protected $casts = [
        'paper' => 'string',
        'orientation' => 'string',
        'requires_signed_copy' => 'boolean',
        'layout' => 'array',
    ];
}
