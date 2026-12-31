<?php

namespace App\Services;

use App\Exceptions\LockOrderRetry;
use App\Exceptions\RuleException;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\LoanEligibilityOverride;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\Setting;
use App\Models\User;
use App\Traits\ActivityLogTrait;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The rules about a member who still owes a written-off loan, about members leaving service with loans
 * unfinished, and about groups with loans. Nothing else decides these things.
 *
 * Money: what a written-off loan still owes is PaymentService::total over its open instalments, the
 * same figure that caps a recovery payment. No second formula.
 *
 * Locks, always in this order: members (lowest id first), then the group row, then loan rows (lowest id
 * first). Every read that decides something is a locking read, so it sees the latest committed amounts
 * and not the older snapshot of the transaction; a payment or a reversal needs an exclusive lock on the
 * same loan and instalment rows, so it waits for the check or the check waits for it.
 */
class LoanEligibility
{
    use ActivityLogTrait;

    /** Who may approve the exception: decided by this permission only, never by a role name. */
    public const PERMISSION = 'Loan Written Off Override';

    /** The statuses of a new loan in which an exception may be approved. */
    public const OVERRIDABLE = ['forming', 'review', 'in_approval', 'approved'];

    /**
     * The earlier written-off loans of a member that still owe money, lowest id first.
     *
     * @return list<array{loan: Loan, balance: BigDecimal}>
     */
    public function owing(int $memberId, ?int $exceptLoanId = null, bool $lock = true): array
    {
        $query = Loan::where('member_id', $memberId)->where('status', 'written_off')
            ->when($exceptLoanId, fn ($q) => $q->whereKeyNot($exceptLoanId))->orderBy('id');
        $owing = [];
        foreach ($lock ? $query->sharedLock()->get() : $query->get() as $loan) {
            $rows = LoanInstallment::where('loan_id', $loan->id)->open();
            $balance = PaymentService::total($lock ? $rows->sharedLock()->get() : $rows->get());
            if ($balance->isGreaterThan(0)) {
                $owing[] = ['loan' => $loan, 'balance' => $balance];
            }
        }

        return $owing;
    }

    public static function totalOf(array $owing): BigDecimal
    {
        return array_reduce($owing, fn (BigDecimal $sum, array $o) => $sum->plus($o['balance']), PaymentService::money(0));
    }

    /**
     * Does a loan need an exception, and is it covered? Covered: every loan the member still owes on has a
     * valid approval for this loan, made for at least what is owed on it now.
     *
     * @return array{owing: list<array{loan: Loan, balance: BigDecimal}>, covered: bool, ever_approved: bool}
     */
    public function assess(Loan $loan, bool $lock = true): array
    {
        $owing = $this->owing($loan->member_id, $loan->id, $lock);
        $rows = LoanEligibilityOverride::where('loan_id', $loan->id);
        $ever = (clone $rows)->exists();
        $valid = $lock ? $rows->where('status', 'valid')->sharedLock()->get() : $rows->where('status', 'valid')->get();
        $covered = collect($owing)->every(fn (array $o) => $valid->contains(
            fn (LoanEligibilityOverride $row) => $row->written_off_loan_id === $o['loan']->id
                && BigDecimal::of((string) $row->balance_at_approval)->isGreaterThanOrEqualTo($o['balance'])
        ));

        return ['owing' => $owing, 'covered' => $covered, 'ever_approved' => $ever];
    }

    /** At every stage after creation: submit, review, approve, disburse. Call with the loan locked. */
    public function assertLoanMayProceed(Loan $loan): void
    {
        $this->assertGroupOpenForProgress($loan);
        $assessment = $this->assess($loan);
        if ($assessment['owing'] && ! $assessment['covered']) {
            $amount = (string) self::totalOf($assessment['owing']);
            throw $assessment['ever_approved']
                ? new RuleException("The override approved for this loan no longer covers the member's written-off balance of ₹:amount. Approve the override again.", null, 422, ['amount' => $amount])
                : new RuleException('This member has an outstanding written-off loan balance of ₹:amount. A new loan requires an authorised override.', null, 422, ['amount' => $amount]);
        }
    }

    // ---- ending an approval --------------------------------------------------------------------

    /**
     * A payment on a written-off loan was reversed, so the loan owes more. Called by the reversal itself, inside its
     * transaction and with the written-off loan row locked: it commits or rolls back with the reversal. An approval
     * made for less than is now owed is ended for good; one that still covers it is left alone.
     */
    public function invalidateAfterReversal(Loan $writtenOff, LoanPayment $reversal, User $user, ?array $lockedFirst = null): void
    {
        // A locking read: a reversal that committed while this transaction waited is not in its snapshot.
        $balance = PaymentService::total($writtenOff->installments()->open()->lockForUpdate()->get());
        $rows = $this->openApprovals(LoanEligibilityOverride::where('written_off_loan_id', $writtenOff->id), $lockedFirst);
        foreach ($rows as $row) {
            $approved = BigDecimal::of((string) $row->balance_at_approval);
            if ($approved->isLessThan($balance)) {
                $this->invalidate($row, 'payment_reversed', "A payment on written-off loan {$writtenOff->loan_no} was reversed (receipt {$reversal->receipt_no}). "
                    ."The balance owed is now ₹{$balance}, more than the ₹{$approved} this approval covered.", $user, $balance, payment: $reversal);
            }
        }
    }

    /**
     * A loan of the member was written off. The approvals the member's other loans already hold were made without it,
     * so they do not cover the new debt: they are ended, and a new approval has to name every loan owed.
     * Called by the write-off, inside its transaction and with the written-off loan row locked.
     */
    public function invalidateAfterWriteOff(Loan $writtenOff, User $user, ?array $lockedFirst = null): void
    {
        $balance = PaymentService::total($writtenOff->installments()->open()->get());
        if (! $balance->isGreaterThan(0)) {
            return;
        }
        $rows = LoanEligibilityOverride::where('member_id', $writtenOff->member_id)->where('loan_id', '!=', $writtenOff->id)
            ->where('written_off_loan_id', '!=', $writtenOff->id);
        foreach ($this->openApprovals($rows, $lockedFirst) as $row) {
            $this->invalidate($row, 'loan_written_off', "Loan {$writtenOff->loan_no} of the member was written off with ₹{$balance} unpaid. This approval was made without it and does not cover it.",
                $user, $balance, loan: $writtenOff);
        }
    }

    /**
     * The valid approvals of loans that have not been paid out yet, locked, lowest id first. A paid-out loan keeps its
     * approval as it was: it was valid when the loan went out.
     *
     * The rows are read with a lock, which reads what is committed now, not the snapshot this transaction began with:
     * an approval made a moment ago is seen, or the approval waits for this transaction.
     * The loans' statuses are read without a lock, so that no lock is taken on a loan after the approval rows
     * (an approval locks its loan first): a loan paid out in that instant keeps a correct record of why its approval ended.
     *
     * @return Collection<int, LoanEligibilityOverride>
     */
    private function openApprovals($query, ?array $lockedFirst = null): Collection
    {
        $rows = (clone $query)->where('status', 'valid')->whereNotNull('loan_id')->orderBy('id')->lockForUpdate()->get();
        if ($rows->isEmpty()) {
            return $rows;
        }
        $open = Loan::whereIn('id', $rows->pluck('loan_id')->unique())->whereIn('status', self::OVERRIDABLE)->pluck('id');
        $rows = $rows->whereIn('loan_id', $open)->values();

        // Ending an approval makes the database look at the approved loan's row (its foreign key). That loan has to be
        // locked already, before the written-off loan was: an approval made since the list was read is found only now.
        if ($lockedFirst !== null) {
            $missing = $rows->pluck('loan_id')->unique()->diff($lockedFirst);
            if ($missing->isNotEmpty()) {
                throw new LockOrderRetry(collect($lockedFirst)->merge($rows->pluck('loan_id'))->unique()->sort()->values()->all());
            }
        }

        return $rows;
    }

    /**
     * LOCK ORDER. A step on a new loan locks that loan, then reads the member's written-off loans. A reversal or a write-off
     * must therefore lock the new loans that hold an approval first, lowest id first, and the written-off loan after them.
     * These two read (without a lock) which loans those are, and lock them.
     *
     * @return list<int>
     */
    public function loansApprovedAgainst(int $writtenOffLoanId): array
    {
        return $this->pendingLoansOf(LoanEligibilityOverride::where('written_off_loan_id', $writtenOffLoanId));
    }

    /** @return list<int> */
    public function loansApprovedForMember(int $memberId, int $exceptLoanId): array
    {
        return $this->pendingLoansOf(LoanEligibilityOverride::where('member_id', $memberId)->where('loan_id', '!=', $exceptLoanId)->where('written_off_loan_id', '!=', $exceptLoanId));
    }

    /** @return list<int> */
    private function pendingLoansOf($query): array
    {
        $ids = (clone $query)->where('status', 'valid')->whereNotNull('loan_id')->distinct()->pluck('loan_id');
        if ($ids->isEmpty()) {
            return [];
        }

        return Loan::whereIn('id', $ids)->whereIn('status', self::OVERRIDABLE)->orderBy('id')->pluck('id')->all();
    }

    /** Locks these loans, lowest id first. Call before the written-off loan is locked. */
    public function lockLoansFirst(array $loanIds): void
    {
        if ($loanIds) {
            Loan::whereIn('id', $loanIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    private function invalidate(LoanEligibilityOverride $row, string $event, string $reason, User $user, BigDecimal $balance, ?LoanPayment $payment = null, ?Loan $loan = null): void
    {
        $row->update([
            'status' => 'invalidated', 'invalidated_at' => now(), 'invalidation_reason' => $reason, 'invalidation_event' => $event,
            'invalidating_payment_id' => $payment?->id, 'invalidating_receipt_no' => $payment?->receipt_no,
            'invalidating_loan_id' => $loan?->id, 'invalidating_loan_no' => $loan?->loan_no,
            'balance_at_invalidation' => (string) $balance, 'invalidated_by' => $user->id,
        ]);
        $this->logActivity('OVERRIDE_INVALIDATED', 'Loan', "Written-off loan override ended for loan {$row->loan_no}", [
            'override_id' => $row->id, 'loan_id' => $row->loan_id, 'member_id' => $row->member_id, 'written_off_loan_id' => $row->written_off_loan_id,
            'event' => $event, 'payment_id' => $payment?->id, 'invalidating_loan_id' => $loan?->id,
            'approved_balance' => (string) $row->balance_at_approval, 'balance' => (string) $balance, 'reason' => $reason,
        ], 'warning');
    }

    /** What a screen shows about one loan. Not a decision, so nothing is locked. */
    public function summary(Loan $loan, ?User $viewer): array
    {
        $open = in_array($loan->status, self::OVERRIDABLE, true);
        $assessment = $open ? $this->assess($loan, false) : ['owing' => [], 'covered' => true, 'ever_approved' => false];
        $latest = LoanEligibilityOverride::where('loan_id', $loan->id)->where('status', 'valid')->with('approver:id,name')->orderByDesc('id')->get();
        $mayOverride = $viewer?->can(self::PERMISSION) ?? false;
        $first = $latest->first();

        return [
            'requires_override' => $open && $assessment['owing'] && ! $assessment['covered'],
            'written_off_balance' => (string) self::totalOf($assessment['owing']),
            'written_off_loans' => array_map(fn (array $o) => ['id' => $o['loan']->id, 'loan_no' => $o['loan']->loan_no, 'balance' => (string) $o['balance']], $assessment['owing']),
            'can_override' => $mayOverride && $open,
            // An earlier approval of this loan was ended by an event (a reversal or a write-off) and has not been replaced.
            'override_ended' => $open && ! $first && LoanEligibilityOverride::where('loan_id', $loan->id)->where('status', 'invalidated')->exists(),
            // Everyone who can see the loan sees that an exception exists; only an approver sees who and why.
            'override' => $first ? [
                'approved' => true,
                'covers_current_balance' => $open ? $assessment['covered'] : true,
                'approved_at' => $first->approved_at->toIso8601String(),
            ] + ($mayOverride ? ['approved_by' => $first->approver?->name, 'reason' => $first->reason] : []) : null,
        ];
    }

    /** What a form shows about members before a loan is made: the same figures the stages will use. */
    public function forMembers(array $memberIds, ?User $viewer): array
    {
        return Member::with('memberGroup:id,is_active,dissolved_on')->whereIn('id', $memberIds)->orderBy('id')->get()->map(function (Member $member) use ($viewer) {
            $owing = $this->owing($member->id, null, false);

            return [
                'member_id' => $member->id,
                'has_open_loan' => $member->hasOpenLoan(),
                'written_off_balance' => (string) self::totalOf($owing),
                'written_off_loans' => array_map(fn (array $o) => ['id' => $o['loan']->id, 'loan_no' => $o['loan']->loan_no, 'balance' => (string) $o['balance']], $owing),
                'group_open' => $member->memberGroup ? ! self::closed($member->memberGroup) : false,
                'can_override' => $viewer?->can(self::PERMISSION) ?? false,
            ];
        })->all();
    }

    // ---- the exception ------------------------------------------------------------------------

    /**
     * Approve the exception for one loan. Runs inside the caller's transaction; the loan row is locked
     * here first. The permission, the reason, the status and the debts are all taken from the server.
     *
     * @return Collection<int, LoanEligibilityOverride> the rows written
     */
    public function grant(Loan $loan, User $user, ?string $reason): Collection
    {
        $loan = Loan::lockForUpdate()->findOrFail($loan->id);

        return $this->grantLocked($loan, $user, $reason, false, (string) Str::uuid());
    }

    /** One reason for a whole group loan: a row for each member and each earlier loan, all under one reference. */
    public function grantGroup(GroupLoan $groupLoan, User $user, ?string $reason): Collection
    {
        $this->requirePermission($user);
        $loans = Loan::where('group_loan_id', $groupLoan->id)->orderBy('id')->lockForUpdate()->get();
        if ($loans->isEmpty()) {
            throw new RuleException('This group loan has no member loans.');
        }
        $ref = (string) Str::uuid();
        $rows = collect();
        $needed = false;
        foreach ($loans as $loan) {
            $assessment = $this->assess($loan);
            if ($assessment['owing'] && ! $assessment['covered']) {
                $needed = true;
                $rows = $rows->merge($this->grantLocked($loan, $user, $reason, false, $ref));
            }
        }
        if (! $needed) {
            throw new RuleException($loans->every(fn (Loan $l) => $this->assess($l)['owing'] === [])
                ? 'This member has no written-off balance, so no override is needed.'
                : 'This loan already has a valid written-off override.');
        }

        return $rows;
    }

    /** With the loan row already locked (or just made, when $creating). */
    public function grantLocked(Loan $loan, User $user, ?string $reason, bool $creating, string $ref): Collection
    {
        $this->requirePermission($user);
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new RuleException('A reason is required to approve this loan eligibility override.', 'reason');
        }
        if (mb_strlen($reason) > 500) {
            throw new RuleException('The reason may not be greater than 500 characters.', 'reason');
        }
        if (Setting::get('workflow.separate_users') && $loan->created_by === $user->id) {
            throw new RuleException('Each step needs a different person.', null, 403);
        }
        if (! in_array($loan->status, self::OVERRIDABLE, true)) {
            throw new RuleException(in_array($loan->status, ['disbursed', 'closed', 'written_off'], true)
                ? 'An override can be approved only for a loan that has not been disbursed.'
                : 'An override can be approved only while the loan is forming, in review, in approval or approved.');
        }

        $assessment = $this->assess($loan);
        if (! $assessment['owing']) {
            if ($creating) {
                return collect();
            }
            throw new RuleException('This member has no written-off balance, so no override is needed.');
        }
        if ($assessment['covered']) {
            throw new RuleException('This loan already has a valid written-off override.');
        }

        // Older approvals of this loan are closed first (the database allows one valid row for each pair), then linked to the new ones.
        $old = LoanEligibilityOverride::where('loan_id', $loan->id)->where('status', 'valid')->lockForUpdate()->get();
        foreach ($old as $row) {
            $row->update(['status' => 'superseded', 'invalidated_at' => now(), 'invalidation_reason' => 'Replaced by a new approval because the written-off balance changed or a new written-off loan appeared.']);
        }
        $now = now();
        $rows = collect($assessment['owing'])->map(fn (array $o) => LoanEligibilityOverride::create([
            'approval_ref' => $ref, 'loan_id' => $loan->id, 'loan_no' => $loan->loan_no, 'group_loan_id' => $loan->group_loan_id,
            'member_id' => $loan->member_id, 'written_off_loan_id' => $o['loan']->id, 'written_off_loan_no' => $o['loan']->loan_no,
            'granted_at_status' => $loan->status, 'balance_at_approval' => (string) $o['balance'], 'reason' => $reason,
            'approved_by' => $user->id, 'approved_at' => $now, 'status' => 'valid',
        ]));
        if ($old->isNotEmpty()) {
            foreach ($old as $row) {
                $row->update(['superseded_by_id' => $rows->first()->id]);
            }
        }
        // Approvals of this loan that were ended by an event stay as they are; they are only linked to the one that replaces them.
        $ended = LoanEligibilityOverride::where('loan_id', $loan->id)->where('status', 'invalidated')->whereNull('superseded_by_id')->lockForUpdate()->get();
        foreach ($ended as $row) {
            $row->update(['superseded_by_id' => ($rows->firstWhere('written_off_loan_id', $row->written_off_loan_id) ?? $rows->first())->id]);
        }
        $this->logActivity('OVERRIDE', 'Loan', "Written-off loan override approved for loan {$loan->loan_no}", [
            'loan_id' => $loan->id, 'member_id' => $loan->member_id, 'group_loan_id' => $loan->group_loan_id,
            'written_off_loans' => $rows->map(fn ($r) => ['loan_id' => $r->written_off_loan_id, 'balance' => (string) $r->balance_at_approval])->all(),
            'approval_ref' => $ref, 'reason' => $reason, 'status_at_approval' => $loan->status,
        ], 'warning');

        return $rows;
    }

    private function requirePermission(User $user): void
    {
        if (! $user->can(self::PERMISSION)) {
            throw new RuleException('You do not have permission to override written-off loan eligibility.', null, 403);
        }
    }

    // ---- groups -------------------------------------------------------------------------------

    public static function closed(MemberGroup $group): bool
    {
        return ! $group->is_active || $group->dissolved_on !== null;
    }

    /** A new loan: the group row is locked for share, so a group cannot be closed while the loan is made. */
    public function assertGroupOpenForNewLoan(?int $groupId): void
    {
        $group = $groupId ? MemberGroup::whereKey($groupId)->sharedLock()->first() : null;
        if ($group && self::closed($group)) {
            throw new RuleException('New loans cannot be created through a closed group.', 'member_group_id');
        }
    }

    /** A loan already made, going on to its next step. */
    public function assertGroupOpenForProgress(Loan $loan): void
    {
        $group = $loan->member_group_id ? MemberGroup::whereKey($loan->member_group_id)->sharedLock()->first() : null;
        if ($group && self::closed($group)) {
            throw new RuleException('This loan cannot go further because its group is closed.');
        }
    }

    /** Opening to closed only; call with the group row locked and inside a transaction. */
    public function assertGroupMayClose(MemberGroup $group): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('A group is closed inside a transaction, with its row locked.');
        }
        $open = Loan::where('member_group_id', $group->id)->whereNotNull('open_marker')->sharedLock()->first(['id']);
        $owing = $open ? [] : $this->owingInGroup($group->id);
        if ($open || $owing) {
            throw new RuleException('This group cannot be closed because its members have outstanding loan obligations.');
        }
    }

    private function owingInGroup(int $groupId): array
    {
        $owing = [];
        foreach (Loan::where('member_group_id', $groupId)->where('status', 'written_off')->orderBy('id')->sharedLock()->get() as $loan) {
            if (PaymentService::total(LoanInstallment::where('loan_id', $loan->id)->open()->sharedLock()->get())->isGreaterThan(0)) {
                $owing[] = $loan;
            }
        }

        return $owing;
    }

    // ---- members ------------------------------------------------------------------------------

    /** @param  'deactivate'|'delete'|'exit'|'transfer'  $action  call with the member row locked */
    public function assertCanLeaveService(Member $member, string $action): void
    {
        $open = Loan::where('member_id', $member->id)->whereNotNull('open_marker')->sharedLock()->first(['id']);
        if ($open || $this->owing($member->id)) {
            throw new RuleException(match ($action) {
                'delete' => 'This member cannot be deleted while outstanding loan obligations exist.',
                'exit' => 'This member cannot exit the group while outstanding loan obligations exist.',
                'transfer' => 'This member cannot move to another group while outstanding loan obligations exist.',
                default => 'This member cannot be deactivated because they have an unfinished loan or an outstanding written-off loan balance.',
            });
        }
    }
}
