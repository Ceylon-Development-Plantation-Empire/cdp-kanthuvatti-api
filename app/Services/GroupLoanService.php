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
    public function __construct(private LoanService $loans, private LoanCalculator $calculator) {}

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
            $groupLoan = GroupLoan::create([
                'group_id' => $group->id, 'branch_id' => $group->branch_id, 'loan_config_group_id' => $config->id,
                'repayment_plan_id' => $plan->id, 'amount_per_member' => $each, 'loan_date' => $data['loan_date'],
                'purpose' => $data['purpose'], 'created_by' => $userId,
            ]);
            foreach ($members as $member) {
                $this->loans->save($member, [
                    'config_group_id' => $config->id, 'plan_id' => $plan->id, 'principal' => $each,
                    'loan_date' => $data['loan_date'], 'purpose' => $data['purpose'],
                ], $userId, groupLoanId: $groupLoan->id);
            }

            return $groupLoan;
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
