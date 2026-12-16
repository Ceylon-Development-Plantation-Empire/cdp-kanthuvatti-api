<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MemberGroup extends Model
{
    public const GENDER_POLICIES = ['female_only', 'male_only', 'mixed'];

    protected $fillable = ['centre_id', 'code', 'name', 'gender_policy', 'formed_on', 'dissolved_on', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'formed_on' => 'date:Y-m-d', 'dissolved_on' => 'date:Y-m-d'];

    public function centre()
    {
        return $this->belongsTo(Centre::class);
    }

    public function members()
    {
        return $this->hasMany(Member::class);
    }

    public function memberships()
    {
        return $this->hasMany(Membership::class);
    }

    public function customFieldValues()
    {
        return $this->hasMany(CustomFieldValue::class);
    }

    public function memberCount(?int $except = null): int
    {
        return $this->members()->whereNotIn('status', Member::GONE)->when($except, fn ($q) => $q->whereKeyNot($except))->count();
    }

    public function accepts(string $gender): bool
    {
        return match ($this->gender_policy) {
            'female_only' => $gender === 'female',
            'male_only' => $gender === 'male',
            default => true,
        };
    }
}
