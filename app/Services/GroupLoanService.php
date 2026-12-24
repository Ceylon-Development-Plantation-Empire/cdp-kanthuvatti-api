<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
            $data['written_off_override_ref'] = (string) Str::uuid();
            $branchId = $group->centre->branch_id;
            $amounts = $this->amounts($data);
            $shared = ($data['structure'] ?? 'separate') === 'shared';
            // The plan and product are the same for everyone; the header takes its rates from the first share.
            ['plan' => $plan, 'snapshot' => $terms, 'product' => $product] = $this->loans->terms(['principal' => $amounts[$data['member_ids'][0]]] + $data, 'group', $user, true);
            $groupLoan = GroupLoan::create($product + [
                'group_loan_no' => $this->numbers->next('group_loan', $branchId),
                'member_group_id' => $group->id,
                'branch_id' => $branchId,
                'repayment_plan_id' => $plan->id,
                'structure' => $shared ? 'shared' : 'separate',
                'amount_per_member' => $shared ? null : $terms['principal'],
                'interest_rate' => $terms['interest_rate'],
                'fee_rate' => $terms['fee_rate'],
                'loan_date' => $data['loan_date'],
                'purpose' => $data['purpose'],
                'place' => $data['place'] ?? null,
                'created_by' => $user->id,
            ]);
            foreach ($data['member_ids'] as $memberId) {
                $this->loans->create(['member_id' => $memberId, 'principal' => $amounts[$memberId]] + $data, $user, $groupLoan->id);
            }

            return $groupLoan;
        });
    }

    /**
     * What each member borrows. Fixed when the loan is made and never worked out again from who is in the group.
     *
     * @return array<int, string> by member id
     */
    public function amounts(array $data): array
    {
        if (($data['structure'] ?? 'separate') !== 'shared') {
            return array_fill_keys($data['member_ids'], (string) $data['amount_per_member']);
        }
        $amounts = array_column($data['shares'], 'amount', 'member_id');
        if (count($amounts) !== count($data['member_ids']) || array_diff($data['member_ids'], array_keys($amounts))) {
            throw new RuleException('Give a share for each chosen member, and for no one else.', 'shares');
        }

        return array_map('strval', $amounts);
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
        [$min, $max] = $group->limits($group->centre->branch_id);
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
