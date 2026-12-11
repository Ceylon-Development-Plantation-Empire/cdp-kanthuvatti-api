<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\LoanConfigGroup;
use App\Models\LoanPayment;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Models\RepaymentPlan;
use App\Services\Collection\PaymentService;
use App\Services\Collection\RepaymentRecordService;
use App\Services\Settings\SettingResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class LoanService
{
    public function __construct(
        private SchedulePreview $schedule,
        private LoanCalculator $calculator,
        private NumberGenerator $numbers,
        private ApprovalService $approvals,
        private SettingResolver $settings,
        private PaymentService $payments,
        private RepaymentRecordService $records,
    ) {}

    /**
     * An application that is filled in but not stored, so the form can be previewed while typing.
     *
     * @param  array<string, mixed>  $data  validated input
     */
    public function draft(Member $member, array $data, ?Loan $loan = null): Loan
    {
        $config = LoanConfigGroup::findOrFail($data['config_group_id']);
        $plan = RepaymentPlan::findOrFail($data['plan_id']);
        $start = Carbon::parse($data['loan_date']);
        $result = $this->calculator->calculate($config, $plan, $data['principal'], $start);
        $loan ??= new Loan(['status' => 'draft', 'applied_on' => today()]);

        $loan->fill([
            'member_id' => $member->id,
            'branch_id' => $member->branch_id,
            'group_id' => $member->group_id,
            'centre_id' => $member->group?->centre_id,
            'loan_config_group_id' => $config->id,
            'repayment_plan_id' => $plan->id,
            'config_version' => $config->version,
            'config_snapshot' => $result,
            'principal' => $result['principal'],
            'tenure_periods' => $result['installments'],
            'repayment_frequency' => $plan->frequency,
            'total_interest' => $result['total_interest'],
            'total_payable' => $result['total_repayment'],
            'documentation_fee' => $result['documentation_fee'],
            'loan_date' => $start,
            'maturity_on' => SchedulePreview::dueDate($start, $plan->frequency, $result['installments']),
            'purpose_text' => $data['purpose'] ?? null,
            'amount_words' => $data['amount_words'] ?? null,
            'place' => $data['place'] ?? null,
        ]);
        $loan->setRelation('member', $member);
        $loan->setRelation('witnesses', collect(['witness_1', 'witness_2'])
            ->map(fn (string $key) => new \App\Models\LoanWitness(['name' => $data[$key] ?? '']))
            ->filter(fn ($witness) => $witness->name !== null && $witness->name !== '')
            ->values());

        return $loan;
    }

    public function save(Member $member, array $data, int $userId, ?Loan $loan = null, ?int $groupLoanId = null, ?string $loanNo = null): Loan
    {
        if ($loan?->group_loan_id) {
            throw new BusinessException('A group loan keeps the same terms for every member. Cancel this loan instead of editing it.');
        }
        if (! $groupLoanId && LoanConfigGroup::whereKey($data['config_group_id'])->value('loan_type') !== 'individual') {
            throw new BusinessException('Choose a loan scheme made for individual loans.', 422);
        }
        if ($loan && $loan->status !== 'draft') {
            throw new BusinessException('Only a draft application can be edited.');
        }
        if ($member->status !== 'ACTIVE') {
            throw new BusinessException('Only an active member can apply for a loan.', 422);
        }
        $open = Loan::withoutGlobalScope('branch_scope')->where('member_id', $member->id)->whereNotNull('active_key')->when($loan, fn ($q) => $q->whereKeyNot($loan->id));
        if ($open->exists()) {
            throw new BusinessException($groupLoanId ? __(':name already has an open loan.', ['name' => \App\Support\Localized::name($member)]) : 'This member already has an open loan.');
        }

        return DB::transaction(function () use ($member, $data, $userId, $loan, $groupLoanId, $loanNo) {
            $isNew = $loan === null;
            $draft = $this->draft($member, $data, $loan);
            $witnesses = $draft->witnesses;
            if ($isNew) {
                $draft->loan_no = $loanNo ?? $this->numbers->next('loan', (int) $draft->branch_id);
                $draft->created_by = $userId;
                $draft->group_loan_id = $groupLoanId;
            }
            // Force a new updated_at: a form printed before this edit is no longer valid.
            $draft->updated_at = now();
            $draft->save();
            if ($isNew) {
                $this->history($draft, 'draft', 'draft', $userId, 'Application created');
            }

            $draft->witnesses()->delete();
            foreach ($witnesses as $order => $witness) {
                $draft->witnesses()->create(['name' => $witness->name, 'sort_order' => $order]);
            }

            return $draft->load(['witnesses']);
        });
    }

    /** The latest printed form, if it still matches the application. */
    public function currentForm(Loan $loan): ?GeneratedDocument
    {
        $form = GeneratedDocument::where(['documentable_type' => Loan::class, 'documentable_id' => $loan->id])->latest('id')->first();

        return $form && Carbon::parse($form->generated_at)->gte($loan->updated_at->startOfSecond()) ? $form : null;
    }

    public function submit(Loan $loan, int $userId): Loan
    {
        return $this->transition($loan, ['draft'], function (Loan $locked) use ($userId) {
            $form = $this->currentForm($locked);
            $verifiedOnly = $this->settings->get('loan.submit_requires_verified_copy', ['branch_id' => $locked->branch_id]);
            if (! $form || ! in_array($form->signed_status, $verifiedOnly ? ['verified'] : ['uploaded', 'verified'], true)) {
                throw new BusinessException($verifiedOnly
                    ? 'Print the form, get it signed, upload it and have the signed copy verified first.'
                    : 'Print the form, get it signed and upload the signed copy first.');
            }
            $locked->approved_levels = 0;

            return $this->move($locked, 'in_approval', $userId, 'Submitted for approval');
        });
    }

    public function approve(Loan $loan, int $userId, ?string $remarks, bool $acknowledged = false): Loan
    {
        return $this->transition($loan, ['in_approval'], function (Loan $locked) use ($userId, $remarks, $acknowledged) {
            if ((int) $locked->created_by === $userId) {
                throw new BusinessException('You cannot approve an application you created.', 403);
            }
            if ($this->approvedBy($locked, $userId)) {
                throw new BusinessException('You have already approved this application.', 403);
            }
            $level = $this->approvals->levelFor($locked, $userId);
            $risky = $this->records->for((int) $locked->member_id)['status'] !== 'GOOD';
            if ($risky && $this->settings->get('loan.require_risk_acknowledgement', ['branch_id' => $locked->branch_id]) && (! $acknowledged || ! $remarks)) {
                throw new BusinessException('Read the member\'s repayment record, tick the acknowledgement and write remarks before approving.', 422);
            }
            $this->decide($locked, $userId, $level->level_no, 'approved', $remarks, $risky && $acknowledged);
            $locked->approved_levels++;

            if ($this->approvals->next($locked)) {
                $locked->timestamps = false;
                $locked->save();
                $this->history($locked, 'in_approval', 'in_approval', $userId, "Approved at {$level->name}");

                return $locked;
            }
            $locked->approved_on = today();

            return $this->move($locked, 'approved', $userId, 'Final approval');
        });
    }

    public function reject(Loan $loan, int $userId, string $remarks): Loan
    {
        return $this->transition($loan, ['in_approval'], function (Loan $locked) use ($userId, $remarks) {
            $this->decide($locked, $userId, $this->approvals->levelFor($locked, $userId)->level_no, 'rejected', $remarks);

            return $this->move($locked, 'rejected', $userId, $remarks);
        });
    }

    public function sendBack(Loan $loan, int $userId, string $remarks): Loan
    {
        return $this->transition($loan, ['in_approval'], function (Loan $locked) use ($userId, $remarks) {
            $this->decide($locked, $userId, $this->approvals->levelFor($locked, $userId)->level_no, 'returned', $remarks);
            $locked->approved_levels = 0;

            return $this->move($locked, 'draft', $userId, 'Sent back: '.$remarks);
        });
    }

    public function cancel(Loan $loan, int $userId, string $remarks): Loan
    {
        return $this->transition($loan, ['draft', 'in_approval', 'approved'], fn (Loan $locked) => $this->move($locked, 'cancelled', $userId, $remarks));
    }

    public function disburse(Loan $loan, int $userId, string $date, string $payoutMode, string $payoutReference): Loan
    {
        return $this->transition($loan, ['approved'], function (Loan $locked) use ($userId, $date, $payoutMode, $payoutReference) {
            $this->assertMayDisburse($locked, $userId);
            $locked->forceFill(['payout_mode' => $payoutMode, 'payout_reference' => $payoutReference, 'disbursed_by' => $userId]);
            $start = Carbon::parse($date);
            // The figures agreed at application are used; only the due dates follow the pay-out date.
            $rows = $locked->config_snapshot['rows'] ?? $this->legacyRows($locked);

            $this->open($locked, $start, $rows, $userId);

            return $this->move($locked, 'disbursed', $userId, 'Disbursed');
        });
    }

    /** Instalments and the up-front fee of a loan whose money goes, or went, out on $start. */
    private function open(Loan $loan, Carbon $start, array $rows, int $userId): void
    {
        foreach ($rows as $row) {
            $loan->installments()->create([
                'installment_no' => $row['installment_no'],
                'due_date' => SchedulePreview::dueDate($start, $loan->repayment_frequency, $row['installment_no']),
                'stage_name' => $row['stage'] ?? null,
                'principal_due' => $row['principal'],
                'interest_due' => $row['interest'],
                'fee_due' => $row['fee'] ?? 0,
                'total_due' => $row['total'],
                'status' => 'due',
            ]);
        }
        // An up-front fee is collected before pay-out, so paying out records it as received.
        $fee = PaymentService::money($loan->getRawOriginal('documentation_fee'));
        $loan->disbursed_on = $start;
        if (($loan->config_snapshot['fee_collect'] ?? null) === 'upfront' && $fee->isGreaterThan(0)) {
            $this->payments->record($loan, $fee, [
                'payment_type' => 'upfront_fee', 'collected_on' => $start->toDateString(), 'collected_by' => $userId,
                'entered_by' => $userId, 'payer_member_id' => $loan->member_id,
            ]);
        }
        $loan->first_due_on = SchedulePreview::dueDate($start, $loan->repayment_frequency, 1);
        $loan->maturity_on = SchedulePreview::dueDate($start, $loan->repayment_frequency, $loan->tenure_periods);
    }

    /**
     * A loan that was given out on paper, before this system. It skips the form and approvals, never
     * the scheme limits or the one-open-loan rule. A closed one is settled by one payment.
     *
     * @param  array<string, mixed>  $data
     */
    public function importHistoric(Member $member, array $data, int $userId): Loan
    {
        $loans = fn () => Loan::withoutGlobalScope('branch_scope');
        if ($loans()->where('legacy_no', $data['loan_ref'])->exists()) {
            throw new BusinessException('A loan with this reference was already imported.');
        }
        if ($member->status !== 'ACTIVE') {
            throw new BusinessException('Only an active member can have a loan.', 422);
        }
        if ($loans()->where('member_id', $member->id)->whereNotNull('active_key')->exists()) {
            throw new BusinessException('This member already has an open loan.');
        }

        return DB::transaction(function () use ($member, $data, $userId) {
            $loan = $this->draft($member, $data);
            $loan->unsetRelation('witnesses');
            $start = Carbon::parse($data['disbursed_on']);
            $loan->loan_no = $this->numbers->next('loan', (int) $loan->branch_id, $start);
            $loan->forceFill(['legacy_no' => $data['loan_ref'], 'created_by' => $userId, 'disbursed_by' => $userId]);
            $loan->save();
            $this->open($loan, $start, $loan->config_snapshot['rows'], $userId);
            $loan->forceFill(['status' => 'disbursed', 'approved_on' => $start])->save();
            $this->history($loan, 'draft', 'disbursed', $userId, 'Imported from paper records');

            if (! empty($data['closed_on'])) {
                $owed = $loan->installments()->get()->reduce(fn ($sum, $row) => $sum->plus($this->payments->outstanding($row)), PaymentService::money(0));
                $this->payments->record($loan, $owed, [
                    'payment_type' => 'repayment', 'collected_on' => $data['closed_on'], 'collected_by' => $userId,
                    'entered_by' => $userId, 'payer_member_id' => $member->id,
                ]);
                $this->payments->closeIfRepaid($loan, $data['closed_on'], $userId);
            }

            return $loan;
        });
    }

    /** Everything that was true at approval must still be true when the money goes out. */
    private function assertMayDisburse(Loan $loan, int $userId): void
    {
        if ((int) $loan->created_by === $userId && ! $this->settings->get('loan.creator_may_disburse', ['branch_id' => $loan->branch_id])) {
            throw new BusinessException('You cannot pay out an application you created.', 403);
        }
        if (! Member::where('status', 'ACTIVE')->whereKey($loan->member_id)->exists()) {
            throw new BusinessException('The member is no longer active.');
        }
        if ($loan->loan_config_group_id) {
            $scheme = LoanConfigGroup::find($loan->loan_config_group_id);
            $expired = $scheme?->effective_to && substr((string) $scheme->effective_to, 0, 10) < today()->toDateString();
            if (! $scheme?->is_active || $expired) {
                throw new BusinessException('The loan scheme is no longer valid.');
            }
        }
        if ($this->currentForm($loan)?->signed_status !== 'verified') {
            throw new BusinessException('The signed copy of the current form is not verified.');
        }
    }

    /** A payment typed in directly, outside a collection sheet. The same key never records twice. */
    public function pay(Loan $loan, string $amount, string $date, int $userId, string $key): Loan
    {
        $key = "direct:{$key}";
        if ($first = LoanPayment::where('idempotency_key', $key)->first()) {
            if ((int) $first->loan_id !== $loan->id) {
                throw new BusinessException('This idempotency key was used for another loan.');
            }

            return $loan->refresh();
        }

        return $this->transition($loan, ['disbursed'], function (Loan $locked) use ($amount, $date, $userId, $key) {
            $this->payments->record($locked, PaymentService::money($amount), [
                'payment_type' => 'repayment', 'collected_on' => $date, 'collected_by' => $userId, 'entered_by' => $userId,
                'payer_member_id' => $locked->member_id, 'idempotency_key' => $key,
            ]);
            $this->payments->closeIfRepaid($locked, $date, $userId);
            $this->records->refresh([$locked->member_id]);

            return $locked;
        });
    }

    /** Loans made from the old loan products. */
    private function legacyRows(Loan $loan): array
    {
        $product = (new LoanProduct)->forceFill($loan->product_snapshot);

        return array_map(fn (array $r) => [
            'installment_no' => $r['period'], 'principal' => $r['principal'], 'interest' => $r['interest'], 'total' => $r['installment'],
        ], $this->schedule->build($product, $loan->principal, $loan->tenure_periods)['rows']);
    }

    /** Approvals since the last time the application was sent back. */
    public function approvedBy(Loan $loan, int $userId): bool
    {
        $lastReturn = (int) $loan->approvals()->where('decision', 'returned')->max('id');

        return $loan->approvals()->where('id', '>', $lastReturn)->where('decision', 'approved')->where('approver_user_id', $userId)->exists();
    }

    /** @param  list<string>  $from */
    private function transition(Loan $loan, array $from, \Closure $action): Loan
    {
        return DB::transaction(function () use ($loan, $from, $action) {
            // Locked so two people cannot act on the same level at once.
            $locked = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, $from, true)) {
                throw new BusinessException(__('This action is not allowed while the loan is :status.', ['status' => __(str_replace('_', ' ', $locked->status))]));
            }

            return $action($locked);
        });
    }

    private function decide(Loan $loan, int $userId, int $level, string $decision, ?string $remarks, bool $acknowledged = false): void
    {
        $loan->approvals()->create([
            'level' => $level,
            'approver_user_id' => $userId,
            'decision' => $decision,
            'remarks' => $remarks,
            'risk_acknowledged' => $acknowledged,
            'decided_at' => now(),
        ]);
    }

    private function move(Loan $loan, string $to, int $userId, string $reason): Loan
    {
        $from = $loan->status;
        $loan->status = $to;
        // Status changes must not make the printed form look outdated.
        $loan->timestamps = $to === 'draft';
        $loan->save();
        $loan->timestamps = true;
        $this->history($loan, $from, $to, $userId, $reason);

        return $loan;
    }

    private function history(Loan $loan, string $from, string $to, int $userId, string $reason): void
    {
        DB::table('loan_status_history')->insert([
            'loan_id' => $loan->id, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason,
            'changed_by' => $userId, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
