<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\Centre;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\Membership;
use Illuminate\Support\Facades\DB;

/** Who led a group or centre, from when to when. A term is closed, never deleted. */
class LeadershipService
{
    public function terms(MemberGroup|Centre $body): array
    {
        return $body->memberships()->where('role', '!=', 'member')->with('member')
            ->orderByDesc('from_date')->orderByDesc('id')->get()
            ->map(fn (Membership $term) => [
                'id' => $term->id, 'role' => $term->role, 'member_id' => $term->member_id,
                'member_no' => $term->member->member_no, 'name_ta' => $term->member->name_ta, 'name_en' => $term->member->name_en,
                'from_date' => $term->from_date->toDateString(), 'to_date' => $term->to_date?->toDateString(),
                'reason' => $term->reason, 'current' => $term->to_date === null,
            ])->all();
    }

    public function change(MemberGroup|Centre $body, Member $member, string $role, string $from, string $reason, int $userId): void
    {
        $inside = $body instanceof MemberGroup
            ? $member->member_group_id === $body->id
            : (int) $member->memberGroup->centre_id === $body->id;
        if (! $inside || $member->status !== 'active') {
            throw new RuleException('The new leader must be an active member of this group or centre.', 'member_id');
        }

        DB::transaction(function () use ($body, $member, $role, $from, $reason, $userId) {
            $current = $body->memberships()->where('role', $role)->whereNull('to_date')->lockForUpdate()->first();
            if ($current?->member_id === $member->id) {
                throw new RuleException('This member already holds the role.', 'member_id');
            }
            if ($current && $from < $current->from_date->toDateString()) {
                throw new RuleException('The new term cannot start before the current one.', 'from_date');
            }
            $current?->update(['to_date' => $from]);
            $body->memberships()->create([
                'member_id' => $member->id, 'role' => $role, 'from_date' => $from, 'reason' => $reason, 'changed_by' => $userId,
            ]);
        });
    }

    /** Ends every open spell of a member who leaves: the membership and any leader term. */
    public function endAll(Member $member, string $on, string $reason): void
    {
        $member->memberships()->whereNull('to_date')->get()->each(fn (Membership $term) => $term->update([
            'to_date' => max($on, $term->from_date->toDateString()), 'reason' => $term->reason ?? $reason,
        ]));
    }
}
