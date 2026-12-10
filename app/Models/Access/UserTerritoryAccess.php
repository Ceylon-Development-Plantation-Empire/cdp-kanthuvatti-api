<?php

namespace App\Models\Access;

use App\Enums\Access\TerritoryScopeType;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserTerritoryAccess extends Model
{
    protected $table = 'user_territory_access';

    protected $fillable = [
        'user_id',
        'scope_type',
        'scope_id',
        'is_enabled',
        'granted_by',
        'granted_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'scope_type' => TerritoryScopeType::class,
            'is_enabled' => 'boolean',
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_enabled', true)->whereNull('revoked_at');
    }
}
