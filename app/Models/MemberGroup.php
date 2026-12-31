<?php

namespace App\Models;

use App\Services\LoanEligibility;
use Illuminate\Database\Eloquent\Model;

class MemberGroup extends Model
{
    public const GENDER_POLICIES = ['female_only', 'male_only', 'mixed'];

    protected $fillable = ['centre_id', 'category_id', 'code', 'name', 'gender_policy', 'formed_on', 'dissolved_on', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'formed_on' => 'date:Y-m-d', 'dissolved_on' => 'date:Y-m-d'];

    /**
     * Every save that closes a group goes through here: the toggle, the edit form and the import all use
     * Eloquent. It takes the group's row lock itself, so the caller only has to be inside a transaction.
     */
    protected static function booted(): void
    {
        static::saving(function (self $group) {
            if (! $group->exists) {
                return;
            }
            $wasClosed = ! $group->getOriginal('is_active') || $group->getOriginal('dissolved_on') !== null;
            if ($wasClosed || ! LoanEligibility::closed($group)) {
                return;
            }
            self::whereKey($group->id)->lockForUpdate()->first(['id']);
            app(LoanEligibility::class)->assertGroupMayClose($group);
        });
    }

    /**
     * Holds the group and then its centre until the transaction ends, so two people joining at once cannot
     * both take the last place. Call it before the transaction reads anything else, so the count is current.
     */
    public static function holdForJoin(int $id): void
    {
        $centre = self::whereKey($id)->lockForUpdate()->value('centre_id');
        Centre::whereKey($centre)->lockForUpdate()->value('id');
    }

    public function category()
    {
        return $this->belongsTo(MemberGroupCategory::class, 'category_id');
    }

    /**
     * The fewest and most members of this group: its category's limits, or the settings for a group
     * that has no category.
     *
     * @return array{0: int, 1: int}
     */
    public function limits(int $branchId): array
    {
        return $this->category
            ? [$this->category->min_members, $this->category->max_members]
            : [(int) Setting::get('group.min_members', $branchId), (int) Setting::get('group.max_members', $branchId)];
    }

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
