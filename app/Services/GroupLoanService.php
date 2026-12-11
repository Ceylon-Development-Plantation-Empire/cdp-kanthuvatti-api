<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Group;
use App\Models\GroupLoan;
use App\Models\LoanConfigGroup;
use App\Models\Member;
use App\Models\RepaymentPlan;
use App\Support\Localized;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Every member of a group loan borrows the same amount on the same terms, as a loan of their own. */
class GroupLoanService
{
    public function __construct(private LoanService $loans, private LoanCalculator $calculator, private NumberGenerator $numbers) {}

    /** @return array<string, mixed> */
    public function preview(Group $group, array $data): array
    {
        [$config, $plan, $members, $each] = $this->prepare($group, $data);
        $calculation = $this->calculator->calculate($config, $plan, $each, Carbon::parse($data['loan_date']));
        $total = fn (string $key) => (string) BigDecimal::of($calculation[$key])->multipliedBy($members->count());

        return [
            'group_name' => $group->name ?: $group->code,
            'amount_per_member' => $each,
            'members' => $members->map(fn (Member $m) => ['id' => $m->id, 'member_no' => $m->member_no, 'name' => Localized::name($m)])->values(),
            // Identical terms give identical figures, so one calculation stands for each member.
            'calculation' => $calculation,
            'totals' => [
                'members' => $members->count(),
                'principal' => $total('principal'), 'interest' => $total('total_interest'),
                'documentation_fee' => $total('documentation_fee'), 'payable' => $total('final_payable'),
            ],
        ];
    }

    public function create(Group $group, array $data, int $userId): GroupLoan
    {
        return DB::transaction(function () use ($group, $data, $userId) {
            [$config, $plan, $members, $each] = $this->prepare($group, $data);
            $form = collect($data)->only(['amount_words', 'place', 'witness_1', 'witness_2'])->all();
            $groupLoan = GroupLoan::create($form + [
                'group_loan_no' => $this->numbers->next('group_loan', (int) $group->branch_id),
                'group_id' => $group->id, 'branch_id' => $group->branch_id, 'loan_config_group_id' => $config->id,
                'repayment_plan_id' => $plan->id, 'amount_per_member' => $each, 'loan_date' => $data['loan_date'],
                'purpose' => $data['purpose'], 'created_by' => $userId,
            ]);
            foreach ($members->values() as $seat => $member) {
                // Witnesses, place and amount in words print on every member's form.
                $this->loans->save($member, $form + [
                    'config_group_id' => $config->id, 'plan_id' => $plan->id, 'principal' => $each,
                    'loan_date' => $data['loan_date'], 'purpose' => $data['purpose'],
                ], $userId, groupLoanId: $groupLoan->id, loanNo: $this->numbers->member($groupLoan->group_loan_no, $seat + 1));
            }

            return $groupLoan;
        });
    }

    /**
     * Approve, reject or send back every member loan at once. Each gets its own approval record under
     * the same rules, and if one of them is refused none changes.
     */
    public function decide(GroupLoan $groupLoan, string $action, int $userId, ?string $remarks, bool $acknowledged = false): void
    {
        DB::transaction(function () use ($groupLoan, $action, $userId, $remarks, $acknowledged) {
            $loans = $groupLoan->loans()->whereNotIn('status', ['rejected', 'cancelled'])->lockForUpdate()->get();
            if ($loans->isEmpty() || $loans->contains(fn ($loan) => $loan->status !== 'in_approval') || $loans->unique('approved_levels')->count() !== 1) {
                throw new BusinessException('Every member loan must be waiting at the same approval level.');
            }
            foreach ($loans as $loan) {
                $this->loans->{$action}($loan, $userId, $remarks, ...($action === 'approve' ? [$acknowledged] : []));
            }
        });
    }

    private function prepare(Group $group, array $data): array
    {
        $config = LoanConfigGroup::findOrFail($data['config_group_id']);
        if ($config->loan_type !== 'group') {
            throw new BusinessException('Choose a loan scheme made for group loans.', 422);
        }
        $members = Member::with('group.centre')->where('group_id', $group->id)->where('status', 'ACTIVE')->orderBy('member_no')->get();
        if ($members->isEmpty()) {
            throw new BusinessException('This group has no active members.', 422);
        }

        $each = BigDecimal::of((string) $data['amount']);
        if ($data['allocation'] === 'total') {
            $total = $each;
            $each = $total->dividedBy($members->count(), 2, RoundingMode::DOWN);
            if (! $each->multipliedBy($members->count())->isEqualTo($total)) {
                throw new BusinessException(__(':total cannot be divided equally among :count members.', ['total' => (string) $total, 'count' => $members->count()]), 422);
            }
        }

        return [$config, RepaymentPlan::findOrFail($data['plan_id']), $members, (string) $each->toScale(2)];
    }
}
