<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Centre extends Model
{
    protected $fillable = ['branch_id', 'territory_id', 'code', 'name', 'meeting_day', 'meeting_place', 'field_officer_id', 'formed_on', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'meeting_day' => 'integer', 'formed_on' => 'date:Y-m-d'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function territory()
    {
        return $this->belongsTo(Territory::class);
    }

    public function fieldOfficer()
    {
        return $this->belongsTo(Employee::class, 'field_officer_id');
    }

    public function memberGroups()
    {
        return $this->hasMany(MemberGroup::class);
    }

    public function memberships()
    {
        return $this->hasMany(Membership::class);
    }

    public function customFieldValues()
    {
        return $this->hasMany(CustomFieldValue::class);
    }

    /** Members who count against the centre's size: everyone who has not left or been refused. */
    public function memberCount(?int $except = null): int
    {
        return Member::whereIn('member_group_id', $this->memberGroups()->select('id'))
            ->whereNotIn('status', Member::GONE)->when($except, fn ($q) => $q->whereKeyNot($except))->count();
    }
}
