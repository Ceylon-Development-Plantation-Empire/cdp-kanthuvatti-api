<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** One header and a loan per member. They are saved together and move together. */
class GroupLoanService
{
    public function __construct(
        private readonly LoanService $loans,
        private readonly LoanCycle $cycle,
        private readonly NumberGenerator $numbers,
    ) {}

    public function create(array $data, User $user): GroupLoan
    {
        $group = $this->group($data);

        return DB::transaction(function () use ($data, $user, $group) {
            // Members are locked lowest id first, then the group row, whatever order they were chosen in. The
            // loans below are still made in the order chosen, so loan numbers run as before.
            Member::whereIn('id', $data['member_ids'])->orderBy('id')->lockForUpdate()->get();
            app(LoanEligibility::class)->assertGroupOpenForNewLoan($group->id);
            // One approval for the whole group loan.
            $data['written_off_override_ref'] = (string) \Illuminate\Support\Str::uuid();
            $branchId = $group->centre->branch_id;
            ['plan' => $plan, 'snapshot' => $terms] = $this->loans->terms(['principal' => $data['amount_per_member']] + $data, 'group');
            $groupLoan = GroupLoan::create([
                'group_loan_no' => $this->numbers->next('group_loan', $branchId),
                'member_group_id' => $group->id,
                'branch_id' => $branchId,
                'repayment_plan_id' => $plan->id,
                'amount_per_member' => $terms['principal'],
                'interest_rate' => $terms['interest_rate'],
                'fee_rate' => $terms['fee_rate'],
                'loan_date' => $data['loan_date'],
                'purpose' => $data['purpose'],
                'place' => $data['place'] ?? null,
                'created_by' => $user->id,
            ]);
            foreach ($data['member_ids'] as $memberId) {
                $this->loans->create(['member_id' => $memberId, 'principal' => $data['amount_per_member']] + $data, $user, $groupLoan->id);
            }

            return $groupLoan;
        });
    }

    /** The members named must be this group's, and as many as the settings ask. */
    public function group(array $data): MemberGroup
    {
        $group = MemberGroup::with('centre')->findOrFail($data['member_group_id']);
        if (LoanEligibility::closed($group)) {
            throw new RuleException('New loans cannot be created through a closed group.', 'member_group_id');
        }
        $ids = $data['member_ids'];
        if ($group->members()->whereKey($ids)->count() !== count($ids)) {
            throw new RuleException('Every member must belong to this group.', 'member_ids');
        }
        $min = (int) Setting::get('group.min_members', $group->centre->branch_id);
        $max = (int) Setting::get('group.max_members', $group->centre->branch_id);
        if (count($ids) < $min || count($ids) > $max) {
            throw new RuleException("A group loan needs {$min} to {$max} members.", 'member_ids');
        }

        return $group;
    }

    /** Runs one step on every member loan in one transaction: all of them, or none. */
    public function each(GroupLoan $groupLoan, User $actor, \Closure $step): void
    {
        $this->cycle->notifications = false;
        $last = DB::transaction(function () use ($groupLoan, $step) {
            $last = null;
            foreach (Loan::where('group_loan_id', $groupLoan->id)->lockForUpdate()->orderBy('id')->get() as $loan) {
                $last = $step($loan);
            }

            return $last;
        }, 3); // a deadlock victim is run again, whole: nothing was kept, and the notice below is sent only after the commit
        $this->cycle->notifications = true;
        if (! $last) {
            throw new RuleException('This group loan has no member loans.');
        }
        $this->notify($last, $actor);
    }

    /** One notice for the whole group loan, not one for each member. */
    private function notify(Loan $loan, User $actor): void
    {
        $event = $loan->events()->reorder('id', 'desc')->first();
        $this->cycle->notify($loan, $actor, 'Group loan '.str_replace('_', ' ', $event->event));
    }
}
