<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ApprovalLevel extends Model
{
    protected $fillable = ['level_no', 'name', 'permission_name', 'target_days', 'is_active'];

    protected $casts = ['level_no' => 'integer', 'target_days' => 'integer', 'is_active' => 'boolean'];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('level_no');
    }
}
