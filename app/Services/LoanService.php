<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\Loan;
use App\Models\LoanEvent;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\RepaymentPlan;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Entering a loan and paying it out. Amounts come only from LoanCalculator. */
class LoanService
{
    private const TERMS = ['repayment_plan_id', 'principal', 'loan_date'];

    public function __construct(
        private readonly LoanCalculator $calculator,
        private readonly NumberGenerator $numbers,
        private readonly CustomValues $custom,
        private readonly PaymentService $payments,
        private readonly ProductRules $products,
    ) {}

    /**
     * The terms as they would be saved. All pricing comes from the plan; the product only says what may be chosen.
     * With $saving the product is locked and marked as used, so call it inside a transaction.
     *
     * @return array{plan: RepaymentPlan, snapshot: array<string, mixed>, product: array<string, mixed>}
     */
    public function terms(array $data, string $loanType, ?User $user = null, bool $saving = false, bool $withProduct = true): array
    {
        $plan = RepaymentPlan::with('stages')->findOrFail($data['repayment_plan_id']);
        if (! in_array($plan->loan_type, [$loanType, 'both'], true)) {
            throw new RuleException("This plan is not for {$loanType} loans.", 'repayment_plan_id');
        }
        $product = $withProduct ? $this->products->resolve($data, $loanType, $plan, $user, $saving) : [];
        $snapshot = $this->calculator->calculate($plan, (string) $data['principal'], Carbon::parse($data['loan_date']));

        return ['plan' => $plan, 'snapshot' => $snapshot, 'product' => $product];
    }

    public function create(array $data, User $user, ?int $groupLoanId = null): Loan
    {
        return DB::transaction(function () use ($data, $user, $groupLoanId) {
            $member = Member::lockForUpdate()->findOrFail($data['member_id']);
            app(LoanCycle::class)->requireActiveMember($member);
            if ($member->hasOpenLoan()) {
                throw new RuleException("Member {$member->member_no} already has an open loan.", 'member_id');
            }
            $eligibility = app(LoanEligibility::class);
            // The group row is locked for share: a group cannot be closed while this loan is being made.
            $eligibility->assertGroupOpenForNewLoan($member->member_group_id);
            $branchId = $member->memberGroup->centre->branch_id;

            $loan = Loan::create($this->columns($data, $groupLoanId ? 'group' : 'individual', $user) + [
                'loan_no' => $this->numbers->next('loan', $branchId),
                'member_id' => $member->id,
                'member_group_id' => $member->member_group_id,
                'branch_id' => $branchId,
                'group_loan_id' => $groupLoanId,
                'purpose' => $data['purpose'],
                'place' => $data['place'] ?? null,
                'created_by' => $user->id,
            ]);
            $this->witnesses($loan, $data['witnesses'] ?? []);
            $this->custom->save('loan', $loan, $data['custom_fields'] ?? null, $user->id);
            $this->event($loan, 'created', null, $user);
            // A loan is made even when the member owes a written-off loan; it cannot be submitted until an exception is approved.
            // Someone who holds the permission may approve it in the same request.
            if (! empty($data['written_off_override']) || trim((string) ($data['written_off_override_reason'] ?? '')) !== '') {
                $eligibility->grantLocked($loan, $user, $data['written_off_override_reason'] ?? null, true, $data['written_off_override_ref'] ?? (string) Str::uuid());
            }

            return $loan;
        });
    }

    /** Terms can change while forming; afterwards only the custom fields, until the review is done. */
    public function update(Loan $loan, array $data, User $user): Loan
    {
        return DB::transaction(function () use ($loan, $data, $user) {
            $loan = Loan::lockForUpdate()->findOrFail($loan->id);
            $custom = $data['custom_fields'] ?? null;
            $others = array_diff_key($data, ['custom_fields' => 1]);

            if (! in_array($loan->status, ['forming', 'review'], true)) {
                throw new RuleException("A {$loan->status} loan cannot be changed.");
            }
            if ($others) {
                if ($loan->status !== 'forming') {
                    throw new RuleException('Only custom fields can change once a loan is in review.');
                }
                if ($loan->group_loan_id) {
                    throw new RuleException('The terms of a group loan belong to the group loan.');
                }
                $current = [
                    'repayment_plan_id' => $loan->repayment_plan_id, 'principal' => $loan->principal,
                    'loan_date' => $loan->loan_date->toDateString(), 'loan_product_id' => $loan->loan_product_id,
                ];
                // The recorded product stays as it was unless the product or the plan is changed: an edit of the
                // amount or the date must not fail because the product has since been switched off.
                $reproduct = (array_key_exists('loan_product_id', $others) && (int) $others['loan_product_id'] !== (int) $loan->loan_product_id)
                    || (isset($others['repayment_plan_id']) && (int) $others['repayment_plan_id'] !== (int) $loan->repayment_plan_id);
                $changes = $reproduct || array_intersect_key($others, array_flip(self::TERMS))
                    ? $this->columns(array_merge($current, $others), 'individual', $user, $reproduct)
                    : [];
                // The reason of an override can be corrected on its own, by someone who may override.
                $reason = trim((string) ($others['override_reason'] ?? ''));
                $recorded = $loan->product_snapshot;
                if (! $reproduct && ($recorded['overridden'] ?? false) && $reason !== '' && $reason !== $recorded['override_reason']) {
                    if (! $user->can(ProductRules::OVERRIDE)) {
                        throw new RuleException('You do not have permission to use a plan other than the product default.', 'override_reason', 403);
                    }
                    $changes['product_snapshot'] = ['override_reason' => $reason, 'override_by' => ['id' => $user->id, 'name' => $user->name]] + $recorded;
                }
                $loan->update($changes + array_intersect_key($others, ['purpose' => 1, 'place' => 1]));
                if (array_key_exists('witnesses', $others)) {
                    $loan->witnesses()->delete();
                    $this->witnesses($loan, $others['witnesses'] ?? []);
                }
            }
            $this->custom->save('loan', $loan, $custom, $user->id);
            $this->event($loan, 'updated', $loan->status, $user);

            return $loan;
        });
    }

    /** The fee of an upfront plan, collected before the money goes out. */
    public function collectFee(Loan $loan, User $user, ?string $date = null, ?string $backdateReason = null, ?string $key = null): Loan
    {
        return DB::transaction(function () use ($loan, $user, $date, $backdateReason, $key) {
            $loan = Loan::lockForUpdate()->findOrFail($loan->id);
            // The same request sent twice finds the fee the first one took.
            if ($key && $same = LoanPayment::where('idempotency_key', $key)->first()) {
                if ($same->loan_id !== $loan->id || $same->payment_type !== 'fee') {
                    throw new RuleException('This key was used for another payment.', 'idempotency_key');
                }

                return $loan;
            }
            if ($loan->terms_snapshot['fee_collect'] !== 'upfront') {
                throw new RuleException('This plan does not collect the fee upfront.');
            }
            if ($loan->status !== 'approved') {
                throw new RuleException('The fee is collected on an approved loan.');
            }
            if ($loan->payments()->live()->where('payment_type', 'fee')->exists()) {
                throw new RuleException('The fee has already been collected.');
            }
            $date = Backdate::resolve($date, $backdateReason, $user, $loan->branch_id, $this->lastStep($loan), 'collected_on');
            $this->payFee($loan, $user, $date, $backdateReason, $key);

            return $loan;
        });
    }

    public function disburse(Loan $loan, User $user, string $mode, ?string $reference, ?string $date = null, ?string $backdateReason = null, ?string $key = null): Loan
    {
        return DB::transaction(function () use ($loan, $user, $mode, $reference, $date, $backdateReason, $key) {
            $loan = Loan::lockForUpdate()->findOrFail($loan->id);
            // The same request sent twice finds the payout the first one made.
            if ($key && $same = LoanEvent::where('idempotency_key', $key)->first()) {
                if ($same->loan_id !== $loan->id) {
                    throw new RuleException('This key was used for another loan.', 'idempotency_key');
                }

                return $loan;
            }
            if ($loan->status !== 'approved') {
                throw new RuleException("A {$loan->status} loan cannot be disbursed.");
            }
            app(LoanCycle::class)->requireActiveMember($loan->member);
            app(LoanEligibility::class)->assertLoanMayProceed($loan);
            $terms = $loan->terms_snapshot;

            $fee = $loan->payments()->live()->where('payment_type', 'fee')->first();
            if ($terms['fee_collect'] === 'upfront' && ! $fee) {
                throw new RuleException('Collect the fee before disbursing.');
            }
            $date = Backdate::resolve($date, $backdateReason, $user, $loan->branch_id, max($this->lastStep($loan), $fee?->collected_on->toDateString()), 'disbursed_on');
            if ($terms['fee_collect'] === 'deduct' && (float) $terms['total_charges'] > 0) {
                $this->payFee($loan, $user, $date, $backdateReason);
            }

            $dates = $this->calculator->dueDates(
                $terms['plan']['frequency'],
                Carbon::parse($date),
                $loan->memberGroup->centre->meeting_day,
                count($terms['rows']),
                (int) Setting::get('loan.first_due_after_days', $loan->branch_id),
            );
            $balances = $this->calculator->running($terms, $terms['rows']);
            foreach ($terms['rows'] as $i => $row) {
                $loan->installments()->create([
                    'opening_principal' => $balances[$i]['opening'], 'closing_principal' => $balances[$i]['closing'],
                    'installment_no' => $row['installment_no'], 'stage_no' => $row['stage_no'], 'due_date' => $dates[$i],
                    'principal_due' => $row['principal'], 'interest_due' => $row['interest'], 'fee_due' => $row['fee'],
                ]);
            }

            // A loan entered before the totals were columns gets them now, from the terms it was agreed on.
            if ($loan->total_customer_cost === null) {
                $loan->fill(Loan::totals($terms, $loan->plan));
            }
            $loan->fill(['payout_mode' => $mode, 'payout_reference' => $reference]);
            $this->payments->move($loan, 'disbursed', 'disbursed', $user, $backdateReason, $date, $key);

            return $loan;
        });
    }

    /** @return array<string, mixed> the loan's terms columns */
    private function columns(array $data, string $loanType, User $user, bool $withProduct = true): array
    {
        ['plan' => $plan, 'snapshot' => $snapshot, 'product' => $product] = $this->terms($data, $loanType, $user, true, $withProduct);

        return [
            'repayment_plan_id' => $plan->id,
            'plan_version' => $plan->version,
            'terms_snapshot' => $snapshot,
            'principal' => $snapshot['principal'],
            'interest_rate' => $snapshot['interest_rate'],
            'fee_rate' => $snapshot['fee_rate'],
            'loan_date' => $data['loan_date'],
        ] + $product + Loan::totals($snapshot, $plan);
    }

    private function witnesses(Loan $loan, array $witnesses): void
    {
        foreach (array_values($witnesses) as $i => $witness) {
            $loan->witnesses()->create(['witness_no' => $i + 1] + $witness);
        }
    }

    /** The day of the latest thing done to the loan: nothing after it may be dated earlier. */
    private function lastStep(Loan $loan): string
    {
        return $loan->events()->reorder('id', 'desc')->first()->occurred_at->timezone('Asia/Kolkata')->toDateString();
    }

    private function payFee(Loan $loan, User $user, string $date, ?string $reason, ?string $key = null): void
    {
        $loan->payments()->create([
            'receipt_no' => $this->numbers->next('receipt', $loan->branch_id),
            'payment_type' => 'fee',
            'amount' => $loan->terms_snapshot['total_charges'],
            'gst_amount' => $loan->terms_snapshot['gst'],
            'collected_on' => $date,
            'reason' => $reason,
            'payer_member_id' => $loan->member_id,
            'collected_by' => $user->id,
            'entered_by' => $user->id,
            'idempotency_key' => $key,
        ]);
    }

    private function event(Loan $loan, string $event, ?string $from, User $user): void
    {
        $loan->events()->create([
            'event' => $event, 'from_status' => $from, 'to_status' => $loan->status,
            'user_id' => $user->id, 'occurred_at' => now(),
        ]);
    }
}
