<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Territory extends Model
{
    /**
     * The levels a row of each level may sit under, as the LGD data has it. A village sits under its
     * block, or under its taluk when it has no block. Levels with no parent belong to a province.
     */
    public const PARENTS = [
        'district' => [],
        'sub_district' => ['district'],
        'block' => ['district'],
        'village' => ['block', 'sub_district'],
        'urban_local_body' => [],
    ];

    protected $fillable = ['parent_id', 'province_id', 'level', 'code', 'census_code', 'name_en', 'name_ta', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        // The API forbids this; the kit importer matches by code alone and must not do it either.
        static::updating(function (Territory $territory) {
            if ($territory->isDirty('level')) {
                throw new \App\Exceptions\RuleException("Code {$territory->code} already belongs to a {$territory->getOriginal('level')}.", 'code');
            }
        });
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function scopeSearch(Builder $query, string $search): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('name_en', 'like', "%{$search}%")
            ->orWhere('name_ta', 'like', "%{$search}%")
            ->orWhere('code', 'like', "%{$search}%"));
    }
}
