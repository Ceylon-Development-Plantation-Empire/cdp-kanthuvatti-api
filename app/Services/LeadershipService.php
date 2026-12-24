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
    /** @param  bool  $history  past terms as well as the current holders */
    public function terms(MemberGroup|Centre $body, bool $history = true): array
    {
        $terms = $body->memberships()->where('role', '!=', 'member')->with(['member', 'changer:id,name', 'ender:id,name'])
            ->orderByDesc('from_date')->orderByDesc('id')->get();

        return $terms->filter(fn (Membership $term) => $history || $term->to_date === null)
            ->map(function (Membership $term) use ($terms, $history) {
                $before = $history ? $terms->first(fn (Membership $old) => $old->role === $term->role && $old->id < $term->id) : null;

                return [
                    'id' => $term->id, 'member_group_id' => $term->member_group_id, 'role' => $term->role, 'member_id' => $term->member_id,
                    'member_no' => $term->member->member_no, 'name_ta' => $term->member->name_ta, 'name_en' => $term->member->name_en,
                    'from_date' => $term->from_date->toDateString(), 'to_date' => $term->to_date?->toDateString(),
                    'reason' => $term->reason, 'current' => $term->to_date === null,
                    'previous_member_no' => $before?->member->member_no, 'previous_name_ta' => $before?->member->name_ta,
                    'previous_name_en' => $before?->member->name_en,
                    'changed_by_name' => $term->changer?->name, 'changed_at' => $term->created_at?->toIso8601String(),
                    'ended_by_name' => $term->ender?->name, 'end_reason' => $term->end_reason,
                ];
            })->values()->all();
    }

    /** @param  \Closure|null  $authorize  told whether someone already holds the role; throws to refuse */
    public function change(MemberGroup|Centre $body, Member $member, string $role, string $from, string $reason, int $userId, ?\Closure $authorize = null): void
    {
        DB::transaction(function () use ($body, $member, $role, $from, $reason, $userId, $authorize) {
            // Held first, so two changes to one body cannot pass each other. Then the member, so a transfer
            // or an exit cannot move them while they are being appointed.
            $body->newQuery()->whereKey($body->getKey())->lockForUpdate()->first(['id']);
            $member = Member::lockForUpdate()->findOrFail($member->id);
            $inside = $body instanceof MemberGroup
                ? $member->member_group_id === $body->id
                : (int) $member->memberGroup?->centre_id === $body->id;
            if (! $inside || $member->status !== 'active') {
                throw new RuleException('The new leader must be an active member of this group or centre.', 'member_id');
            }
            $current = $body->memberships()->where('role', $role)->whereNull('to_date')->lockForUpdate()->first();
            if ($authorize) {
                $authorize($current !== null);
            }
            // The leader and the vice leader are always two different members.
            $other = ['leader' => 'vice_leader', 'vice_leader' => 'leader'][$role] ?? null;
            if ($other && $body->memberships()->where('role', $other)->whereNull('to_date')->where('member_id', $member->id)->lockForUpdate()->exists()) {
                throw new RuleException('The leader and the vice leader must be different members.', 'member_id');
            }
            if ($current?->member_id === $member->id) {
                throw new RuleException('This member already holds the role.', 'member_id');
            }
            if ($current && $from < $current->from_date->toDateString()) {
                throw new RuleException('The new term cannot start before the current one.', 'from_date');
            }
            $current?->update(['to_date' => $from, 'ended_by' => $userId, 'end_reason' => $reason]);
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
            'ended_by' => auth()->id(), 'end_reason' => $reason,
        ]));
    }
}
