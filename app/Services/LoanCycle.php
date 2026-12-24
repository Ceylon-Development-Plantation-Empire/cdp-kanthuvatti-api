<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\Member;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Loans: the shared cycle, then cancel. Disbursement is LoanService's. */
class LoanCycle extends ApprovalCycle
{
    protected function label(): string
    {
        return 'Loan';
    }

    protected function model(): string
    {
        return Loan::class;
    }

    protected function approvedStatus(): string
    {
        return 'approved';
    }

    /** A level applies when the principal is inside its range; no bound means no limit. */
    protected function levels(Model $record): Builder
    {
        return parent::levels($record)
            ->where(fn (Builder $q) => $q->whereNull('min_amount')->orWhere('min_amount', '<=', $record->principal))
            ->where(fn (Builder $q) => $q->whereNull('max_amount')->orWhere('max_amount', '>=', $record->principal));
    }

    protected function requirements(Model $record, string $step): void
    {
        $this->requireActiveMember($record->member);
        // Every step, under the loan's lock: the written-off balance and the group are read again each time.
        app(LoanEligibility::class)->assertLoanMayProceed($record);
        if ($step === 'submit') {
            $this->requireWitnesses($record);
            $this->requireSignedForm($record, mustBeVerified: (bool) Setting::get('loan.submit_requires_verified_copy', $record->branch_id));
            $this->requireLoanDocuments($record);
        }
        if ($step === 'review') {
            $this->requireSignedForm($record, mustBeVerified: true);
        }
    }

    /** Every paper the plan marks as required must be on file and verified before the loan is submitted. */
    private function requireLoanDocuments(Loan $loan): void
    {
        $missing = LoanDocuments::missingRequired($loan);
        if ($missing) {
            throw new RuleException('Upload and verify these loan documents before submitting: :documents.', 'documents', 422, ['documents' => implode(', ', $missing)]);
        }
    }

    /** The latest form printed for signing must have its scan, checked when asked. */
    private function requireSignedForm(Loan $loan, bool $mustBeVerified): void
    {
        $form = GeneratedDocument::where('loan_id', $loan->id)->where('signed_status', '!=', 'not_required')->orderByDesc('id')->first();
        if (! $form) {
            throw new RuleException('Print the loan application, have it signed and upload the signed copy.', 'signed_copy');
        }
        if ($loan->events()->where('event', 'updated')->where('from_status', 'forming')->where('occurred_at', '>', $form->created_at)->exists()) {
            throw new RuleException('The loan was changed after its form was printed: print and sign it again.', 'signed_copy');
        }
        if (! in_array($form->signed_status, $mustBeVerified ? ['verified'] : ['uploaded', 'verified'], true)) {
            $need = $mustBeVerified ? 'verified' : 'uploaded';
            throw new RuleException("The signed copy of {$form->document_no} must be {$need} first.", 'signed_copy');
        }
    }

    private function requireWitnesses(Loan $loan): void
    {
        $min = (int) Setting::get('loan.witnesses_min', $loan->branch_id);
        $max = (int) Setting::get('loan.witnesses_max', $loan->branch_id);
        $count = $loan->witnesses()->count();
        if ($count < $min || $count > $max) {
            throw new RuleException("This loan has {$count} witnesses; it needs {$min} to {$max}.", 'witnesses');
        }
    }

    public function requireActiveMember(Member $member): void
    {
        if ($member->trashed() || $member->status !== 'active') {
            throw new RuleException('Only an active member can have a loan.', 'member_id');
        }
    }

    /** A risk flag on the member has to be acknowledged by whoever approves. */
    public function approve(Model $record, User $user, array $extra = []): Model
    {
        $acknowledged = (bool) ($extra['risk_acknowledged'] ?? false);
        if ($record->status === 'in_approval' && $record->member->risk_flag && ! $acknowledged) {
            throw new RuleException("This member is flagged \"{$record->member->risk_flag}\". Acknowledge the risk to approve.", 'risk_acknowledged');
        }

        return parent::approve($record, $user, ['risk_acknowledged' => $record->member->risk_flag !== null && $acknowledged]);
    }

    public function cancel(Loan $loan, User $user, string $reason): Loan
    {
        return $this->step($loan, function (Loan $loan) use ($user, $reason) {
            $this->expect($loan, ['forming'], 'cancelled');
            $this->record($loan, 'cancelled', 'cancelled', $user, $reason);

            return 'Loan cancelled';
        }, $user);
    }
}
