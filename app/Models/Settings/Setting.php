<?php

namespace App\Models\Settings;

use App\Enums\Settings\SettingScopeType;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $fillable = [
        'scope_type',
        'scope_id',
        'key',
        'value',
        'updated_by',
    ];

    protected static function booted(): void
    {
        $forget = fn () => \Illuminate\Support\Facades\Cache::forget(\App\Services\Settings\SettingResolver::CACHE_KEY);
        static::saved($forget);
        static::deleted($forget);
    }

    protected function casts(): array
    {
        return [
            'scope_type' => SettingScopeType::class,
            'value' => 'array',
        ];
    }
}
