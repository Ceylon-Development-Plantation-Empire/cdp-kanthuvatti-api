<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MemberGroupCategory extends Model
{
    protected $fillable = ['code', 'name', 'description', 'min_members', 'max_members', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'min_members' => 'integer', 'max_members' => 'integer'];

    public function memberGroups()
    {
        return $this->hasMany(MemberGroup::class, 'category_id');
    }

    /** The largest number of members any one group of this category holds now. */
    public function largestGroup(): int
    {
        return (int) $this->memberGroups()->get()->max(fn (MemberGroup $group) => $group->memberCount());
    }
}
