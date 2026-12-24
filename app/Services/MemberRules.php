<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\Country;
use App\Models\Member;
use App\Models\MemberEvent;
use App\Models\MemberGroup;
use App\Models\Setting;
use App\Support\SensitiveValue;
use Carbon\Carbon;

/** What must hold whenever a member is saved, whether from a screen or from the kit importer. */
class MemberRules
{
    public function __construct(private readonly LeadershipService $leadership) {}

    public function check(Member $member): void
    {
        $this->marital($member);
        $this->identity($member);
        if ($member->exists && ! $member->isDirty(['member_group_id', 'gender'])) {
            return;
        }
        $group = MemberGroup::with('centre')->find($member->member_group_id);
        if (! $group) {
            throw new RuleException('Choose a group.', 'member_group_id');
        }
        if (! $group->accepts((string) $member->gender)) {
            throw new RuleException('This group does not take members of this gender.', 'gender');
        }
        if ($member->exists && ! $member->isDirty('member_group_id')) {
            return;
        }
        if ($member->exists && $member->hasOpenLoan()) {
            throw new RuleException('A member with an open loan cannot move to another group.', 'member_group_id');
        }
        if ($member->exists) {
            // A written-off balance is not open, but it is still owed.
            app(LoanEligibility::class)->assertCanLeaveService($member, 'transfer');
        }
        if (! $group->is_active || $group->dissolved_on) {
            throw new RuleException('This group is closed.', 'member_group_id');
        }
        $branch = $group->centre->branch_id;
        if ($group->memberCount($member->id) >= $group->limits($branch)[1]) {
            throw new RuleException('This group is full.', 'member_group_id');
        }
        if ($group->centre->memberCount($member->id) >= (int) Setting::get('centre.max_members', $branch)) {
            throw new RuleException('This centre is full.', 'member_group_id');
        }
        if ($member->exists && ! $member->isDirty('joined_group_on')) {
            $member->joined_group_on = now('Asia/Kolkata')->toDateString();
        }
    }

    /** The husband's name is asked for only when the marital status needs it; otherwise it is empty, never a filler. */
    private function marital(Member $member): void
    {
        if ($member->exists && ! $member->isDirty(['marital_status', 'husband_name_ta', 'husband_name_en'])) {
            return;
        }
        if (! in_array($member->marital_status, (array) Setting::get('lookup.marital_statuses'), true)) {
            throw new RuleException('Choose the marital status.', 'marital_status');
        }
        if (in_array($member->marital_status, (array) Setting::get('member.husband_required_for'), true)) {
            if (! filled($member->husband_name_ta)) {
                throw new RuleException("Enter the husband's name.", 'husband_name_ta');
            }

            return;
        }
        $member->husband_name_ta = null;
        $member->husband_name_en = null;
    }

    /** Spec section 5D: nationality decides which identity numbers are asked for. */
    private function identity(Member $member): void
    {
        $columns = ['nationality_country_id', 'aadhaar_hash', 'pan_hash', 'foreign_id_type', 'foreign_id_enc', 'nominee_aadhaar_enc'];
        if ($member->exists && ! $member->isDirty($columns)) {
            return;
        }
        $country = Country::find($member->nationality_country_id);
        if (! $country) {
            throw new RuleException('Choose a nationality.', 'nationality_country_id');
        }
        $home = $country->code === Setting::get('kyc.home_country_code');

        // A number sent for the wrong nationality is refused; one left from before is cleared.
        $foreign = ['foreign_id_number' => 'foreign_id_enc', 'foreign_id_type' => 'foreign_id_type'];
        // The nominee's Aadhaar follows the member's nationality: Indians only.
        $unwanted = $home ? $foreign : ['aadhaar' => 'aadhaar_enc', 'pan' => 'pan_enc', 'nominee_aadhaar' => 'nominee_aadhaar_enc'];
        foreach ($unwanted as $field => $column) {
            if ($member->getAttributes()[$column] ?? null) {
                if ($member->isDirty($column)) {
                    throw new RuleException('This identity is not accepted for this nationality.', $field);
                }
                foreach ($column === 'foreign_id_type' ? [$column] : [$column, str_replace('_enc', '_hash', $column), str_replace('_enc', '_last4', $column)] as $stale) {
                    $member->setAttribute($stale, null);
                }
            }
        }

        if ($home) {
            $types = (array) Setting::get('kyc.home_id_types');
            if (! collect($types)->contains(fn (string $type) => ! empty($member->getAttributes()["{$type}_hash"]))) {
                throw new RuleException('Enter at least one of: :types.', $types[0], 422, ['types' => implode(', ', $types)]);
            }
        } else {
            if (! in_array($member->foreign_id_type, (array) Setting::get('kyc.foreign_id_types'), true)) {
                throw new RuleException('Choose the type of foreign ID.', 'foreign_id_type');
            }
            $enc = $member->getAttributes()['foreign_id_enc'] ?? null;
            if (! $enc) {
                throw new RuleException('Enter the foreign ID number.', 'foreign_id_number');
            }
            $member->setAttribute('foreign_id_hash', SensitiveValue::hash($country->id.':'.SensitiveValue::decrypt($enc)));
        }
        $this->oneLiveRecord($member);
    }

    private function oneLiveRecord(Member $member): void
    {
        $others = $member->samePerson()->get();
        if ($live = $others->first(fn (Member $other) => ! in_array($other->status, Member::GONE, true))) {
            $field = collect(Member::IDENTITY_HASHES)->search(fn (string $column) => $member->$column && $live->$column === $member->$column);
            $status = $live->trashed() ? 'deleted' : $live->status;
            throw new RuleException("This person already has a record: {$live->member_no} ({$status}).", $field ?: null);
        }

        $wait = (int) Setting::get('workflow.reapply_after_days');
        if ($member->exists || $wait === 0) {
            return;
        }
        $last = MemberEvent::whereIn('member_id', $others->pluck('id'))->whereIn('event', ['rejected', 'auto_rejected'])->max('occurred_at');
        if ($last && Carbon::parse($last)->timezone('Asia/Kolkata')->startOfDay()->diffInDays(Carbon::now('Asia/Kolkata')->startOfDay()) < $wait) {
            throw new RuleException("A new application is allowed {$wait} days after a rejection.");
        }
    }

    /** A restored member gets a membership spell again. */
    public function rejoin(Member $member): void
    {
        $member->joined_group_on = now('Asia/Kolkata')->toDateString();
        $member->save();
        $this->join($member);
    }

    /** A new member: the first event and the first membership spell. */
    public function opened(Member $member): void
    {
        $member->events()->create([
            'event' => 'created', 'to_status' => $member->status,
            'user_id' => auth('api')->id(), 'occurred_at' => now(),
        ]);
        $this->join($member);
    }

    /** A change of group closes the old spell and any leader term; history is never removed. */
    public function moved(Member $member): void
    {
        if (! $member->wasChanged('member_group_id')) {
            return;
        }
        $this->leadership->endAll($member, $member->joined_group_on->toDateString(), 'Moved to another group');
        $this->join($member);
    }

    private function join(Member $member): void
    {
        $member->memberships()->create([
            'member_group_id' => $member->member_group_id, 'role' => 'member',
            'from_date' => $member->joined_group_on, 'changed_by' => auth('api')->id(),
        ]);
    }
}
