<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Centre;
use App\Models\Group;
use App\Models\Member;
use App\Services\Access\AccessContext;
use App\Support\Localized;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Who led a group or centre, from when to when. A term is closed, never deleted. */
class LeadershipService
{
    /** @return Collection<int, object> newest first; with $asOf only the terms running on that day */
    public function terms(Group|Centre $body, ?Carbon $asOf = null): Collection
    {
        return $this->query()
            ->where(['leadable_type' => $body::class, 'leadable_id' => $body->id])
            ->when($asOf, fn ($q) => $q->whereDate('effective_from', '<=', $asOf)
                ->where(fn ($w) => $w->whereNull('effective_to')->orWhereDate('effective_to', '>', $asOf)))
            ->get()->map(fn ($row) => $this->present($row));
    }

    /** Every term a member has held, for their profile. */
    public function ofMember(int $memberId): Collection
    {
        return $this->query()->where('t.member_id', $memberId)->get()->map(fn ($row) => $this->present($row));
    }

    public function leaderName(Group|Centre $body, Carbon $on, string $locale): string
    {
        $term = $this->terms($body, $on)->firstWhere('role', 'leader');
        if (! $term) {
            return '';
        }

        return ($locale === 'ta' ? ($term->name_ta ?: $term->name_en) : ($term->name_en ?: $term->name_ta)) ?? '';
    }

    public function change(Group|Centre $body, Member $member, string $role, Carbon $from, string $reason, int $userId): void
    {
        AccessContext::assertWritable((int) $body->branch_id);
        $inside = $body instanceof Group
            ? (int) $member->group_id === (int) $body->id
            : (int) $member->group?->centre_id === (int) $body->id;
        if (! $inside || $member->status !== 'ACTIVE') {
            throw new BusinessException('The new leader must be an active member of this group or centre.', 422);
        }

        DB::transaction(function () use ($body, $member, $role, $from, $reason, $userId) {
            $key = ['leadable_type' => $body::class, 'leadable_id' => $body->id, 'role' => $role];
            $current = DB::table('leadership_terms')->where($key)->whereNull('effective_to')->lockForUpdate()->first();
            if ($current) {
                if ((int) $current->member_id === (int) $member->id) {
                    throw new BusinessException('This member already holds the role.');
                }
                if ($from->toDateString() < substr($current->effective_from, 0, 10)) {
                    throw new BusinessException('The new term cannot start before the current one.', 422);
                }
                $this->close($current->id, $from);
            }
            DB::table('leadership_terms')->insert($key + [
                'member_id' => $member->id, 'effective_from' => $from->toDateString(), 'reason' => $reason,
                'changed_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /** Ends whatever a member still leads, for instance when leaving. */
    public function endAll(int $memberId, Carbon $on): void
    {
        DB::table('leadership_terms')->where('member_id', $memberId)->whereNull('effective_to')
            ->pluck('id')->each(fn ($id) => $this->close($id, $on));
    }

    private function close(int $id, Carbon $on): void
    {
        DB::table('leadership_terms')->where('id', $id)->update(['effective_to' => $on->toDateString(), 'updated_at' => now()]);
    }

    private function query()
    {
        return DB::table('leadership_terms as t')->join('members as m', 'm.id', '=', 't.member_id')
            ->orderByDesc('t.effective_from')->orderByDesc('t.id')
            ->select('t.id', 't.leadable_type', 't.leadable_id', 't.member_id', 't.role', 't.effective_from', 't.effective_to', 't.reason', 'm.member_no', 'm.name_ta', 'm.name_en');
    }

    private function present(object $row): object
    {
        $row->leads = class_basename($row->leadable_type);
        $row->name = Localized::name(new Member(['name_ta' => $row->name_ta, 'name_en' => $row->name_en]));
        $row->current = $row->effective_to === null;
        unset($row->leadable_type);

        return $row;
    }
}
