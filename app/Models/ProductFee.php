<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductFee extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'name_en',
        'name_ta',
        'calc_type',
        'value',
        'gst_percent',
        'collect_mode',
        'is_active',
    ];

    protected $casts = [
        'gst_percent' => 'decimal:5,2',
    ];
}
