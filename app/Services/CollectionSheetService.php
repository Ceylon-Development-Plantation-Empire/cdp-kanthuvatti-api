<?php

namespace App\Services;

use App\Exceptions\LockOrderRetry;
use App\Exceptions\RuleException;
use App\Models\Centre;
use App\Models\CollectionSheet;
use App\Models\CollectionSheetLine;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\LoanPayment;
use App\Models\Member;
use App\Models\Setting;
use App\Models\User;
use App\Support\Status;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One centre's collection of one day. Submitting posts the payments, all or none. Verifying confirms
 * them. Sending back reverses them and opens the sheet again.
 */
class CollectionSheetService
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly NumberGenerator $numbers,
    ) {}

    /** The sheet of that centre and day, made or refreshed from what is due. */
    public function open(Centre $centre, ?string $date, User $user): CollectionSheet
    {
        $date ??= Backdate::today();
        if ($date > Backdate::today()) {
            throw new RuleException('A collection sheet cannot be for a future date.', 'collection_date');
        }

        return DB::transaction(function () use ($centre, $date, $user) {
            // Two people opening the same day wait for each other here.
            Centre::whereKey($centre->id)->lockForUpdate()->first();
            $sheet = CollectionSheet::where('centre_id', $centre->id)->whereDate('collection_date', $date)->first()
                ?? CollectionSheet::create([
                    'sheet_no' => $this->numbers->next('collection_sheet', $centre->branch_id),
                    'centre_id' => $centre->id, 'collection_date' => $date, 'collected_by' => $user->id,
                ]);
            if ($sheet->status === Status::DRAFT) {
                $this->build($sheet);
            }

            return $sheet;
        });
    }

    /**
     * @param  array{lines: list<array{line_id:int, received?:?string, covers?: list<array{member_id:int, amount:string}>}>,
     *     collected_by?:?int, remarks?:?string, backdate_reason?:?string}  $data
     */
    public function submit(CollectionSheet $sheet, array $data, User $user): CollectionSheet
    {
        $shared = $this->sharedGroupsOf($sheet);
        // Read before the transaction, like the groups: the borrowers of the lines, and whoever covers for one.
        $members = DB::table('collection_sheet_lines as l')->join('loan_installments as i', 'i.id', '=', 'l.loan_installment_id')
            ->join('loans', 'loans.id', '=', 'i.loan_id')->where('l.collection_sheet_id', $sheet->id)->pluck('loans.member_id')
            ->merge(collect($data['lines'])->flatMap(fn (array $line) => array_column($line['covers'] ?? [], 'member_id')));

        return DB::transaction(function () use ($sheet, $data, $user, $shared, $members) {
            $sheet = CollectionSheet::lockForUpdate()->findOrFail($sheet->id);
            if ($sheet->status !== Status::DRAFT) {
                throw new RuleException('This sheet has already been submitted.');
            }
            PaymentService::lockMembers($members);
            array_map(SharedShares::lock(...), $shared);
            $branchId = $sheet->centre->branch_id;
            $date = $sheet->collection_date->toDateString();
            $this->requireWindow($sheet, $user, $data['backdate_reason'] ?? null, $branchId);

            $lines = $sheet->lines()->with('installment')->get()->keyBy('id');
            $entries = collect($data['lines'])->keyBy('line_id');
            if ($entries->count() !== count($data['lines']) || $entries->keys()->diff($lines->keys())->isNotEmpty()) {
                throw new RuleException('A line does not belong to this sheet or appears twice.', 'lines');
            }
            $collectedBy = $data['collected_by'] ?? $sheet->collected_by;

            // Loan by loan, oldest instalment first: a later week takes money only once the earlier ones are full.
            $byLoan = $lines->sortBy('installment.installment_no')->groupBy('installment.loan_id');
            // All the loans at once, lowest id first, the order a send-back uses. Posting goes by how far behind a loan is.
            Loan::whereIn('id', $byLoan->keys())->orderBy('id')->lockForUpdate()->get(['id']);
            foreach ($byLoan as $loanId => $loanLines) {
                $loan = Loan::lockForUpdate()->findOrFail($loanId);
                $short = false;
                foreach ($loanLines as $line) {
                    $short = $this->post($loan, $line, $entries->get($line->id, []), $short, [
                        'collected_on' => $date, 'collected_by' => $collectedBy, 'entered_by' => $user->id,
                    ]);
                }
                $this->payments->closeIfPaid($loan, $user, $date);
            }
            if (! LoanPayment::live()->whereIn('collection_sheet_line_id', $lines->keys())->exists()) {
                throw new RuleException('Enter what was collected: every line is empty.', 'lines');
            }

            $sheet->fill([
                'collected_by' => $collectedBy, 'submitted_at' => now(),
                'remarks' => $data['remarks'] ?? null, 'backdate_reason' => $data['backdate_reason'] ?? null,
            ]);
            $sheet->status = 'submitted';
            $sheet->save();

            return $sheet;
        });
    }

    public function verify(CollectionSheet $sheet, User $user): CollectionSheet
    {
        return DB::transaction(function () use ($sheet, $user) {
            $sheet = CollectionSheet::lockForUpdate()->findOrFail($sheet->id);
            if ($sheet->status !== 'submitted') {
                throw new RuleException('Only a submitted sheet can be verified.');
            }
            $sheet->fill(['verified_by' => $user->id, 'verified_at' => now()]);
            $sheet->status = 'verified';
            $sheet->save();

            return $sheet;
        });
    }

    /** A verified sheet is only corrected by reversing single payments. */
    public function sendBack(CollectionSheet $sheet, string $reason, User $user): CollectionSheet
    {
        // Normally one pass. A pass is run again, with a longer list of loans to lock first, only when it found that a loan
        // with an approval had not been locked before the loans it reverses. It was rolled back whole, so nothing is done twice.
        $alsoLockFirst = [];
        for ($pass = 1; ; $pass++) {
            try {
                return $this->sendBackOnce($sheet, $reason, $user, $alsoLockFirst);
            } catch (LockOrderRetry $retry) {
                if ($pass >= 3) {
                    throw $retry;
                }
                $alsoLockFirst = $retry->loanIds;
            }
        }
    }

    /** @param  list<int>  $alsoLockFirst */
    private function sendBackOnce(CollectionSheet $sheet, string $reason, User $user, array $alsoLockFirst): CollectionSheet
    {
        // A deadlock victim is run again here, as a whole, up to three times: this is the outermost transaction, and none of it was kept.
        // The single reversals inside are not run again on their own: they would still hold the locks of the ones before.
        $shared = $this->sharedGroupsOf($sheet);

        return DB::transaction(function () use ($sheet, $reason, $user, $alsoLockFirst, $shared) {
            $sheet = CollectionSheet::lockForUpdate()->findOrFail($sheet->id);
            if ($sheet->status !== 'submitted') {
                throw new RuleException('Only a submitted sheet can be sent back.');
            }
            $lineIds = $sheet->lines()->pluck('id');
            // Members first, as in the lock order of LoanEligibility: each reversal row refers to its payer, and saving it
            // locks that member. Taking the member after the loan deadlocks with whoever holds the member and wants the loan.
            $posted = LoanPayment::live()->whereIn('collection_sheet_line_id', $lineIds)->get(['loan_id', 'payer_member_id']);
            $members = Loan::whereIn('id', $posted->pluck('loan_id'))->pluck('member_id')->merge($posted->pluck('payer_member_id'));
            PaymentService::lockMembers($members);
            array_map(SharedShares::lock(...), $shared);
            $this->lockLoansInOrder(LoanPayment::live()->whereIn('collection_sheet_line_id', $lineIds)->get(), $alsoLockFirst);
            // Read again under the locks: a payment of this sheet reversed on its own a moment ago is not reversed twice.
            $payments = LoanPayment::live()->whereIn('collection_sheet_line_id', $lineIds)->orderByDesc('id')->lockForUpdate()->get();
            $payments->each(fn (LoanPayment $payment) => $this->payments->reverse($payment, $reason, $user));
            $sheet->status = Status::DRAFT;
            $sheet->fill(['submitted_at' => null, 'remarks' => $reason])->save();
            $this->build($sheet);

            return $sheet;
        }, 3);
    }

    /**
     * The shared group loans with a line on this sheet, to be locked before any loan. Read before the
     * transaction starts (see SharedShares::lockable); a sheet without one adds no query inside it.
     *
     * @return list<int>
     */
    private function sharedGroupsOf(CollectionSheet $sheet): array
    {
        return DB::table('collection_sheet_lines as l')->join('loan_installments as i', 'i.id', '=', 'l.loan_installment_id')
            ->join('loans', 'loans.id', '=', 'i.loan_id')->join('group_loans as g', 'g.id', '=', 'loans.group_loan_id')
            ->where('l.collection_sheet_id', $sheet->id)->where('g.structure', 'shared')
            ->distinct()->orderBy('g.id')->pluck('g.id')->all();
    }

    /**
     * LOCK ORDER of a send-back. It reverses payments of several loans in one transaction and keeps every lock to the end,
     * so the loans are locked here, all at once, in the same order everything else uses (see LoanEligibility::loansApprovedAgainst):
     * first the new loans that hold an approval against a written-off loan being reversed, lowest id first, then the loans
     * of the payments, lowest id first. The reversals that follow find every lock already held.
     */
    public function lockLoansInOrder(Collection $payments, array $alsoLockFirst): void
    {
        if ($payments->isEmpty()) {
            return;
        }
        $eligibility = app(LoanEligibility::class);
        $loanIds = $payments->pluck('loan_id')->unique()->sort()->values();
        $writtenOff = Loan::whereIn('id', $loanIds)->where('status', 'written_off')->pluck('id');
        $first = collect($alsoLockFirst);
        foreach ($writtenOff as $id) {
            $first = $first->merge($eligibility->loansApprovedAgainst($id));
        }
        $eligibility->lockLoansFirst($first->unique()->sort()->values()->all());
        $locked = Loan::whereIn('id', $loanIds)->orderBy('id')->lockForUpdate()->get(['id', 'status']);
        // Read under the lock, so it is the status now: a loan written off since the list above was made needs its approvals locked first.
        if ($locked->where('status', 'written_off')->pluck('id')->diff($writtenOff)->isNotEmpty()) {
            throw new LockOrderRetry($first->unique()->sort()->values()->all());
        }
    }

    /** The sheet with its lines, each showing who owes what and what has been paid into it. */
    public function present(CollectionSheet $sheet): CollectionSheet
    {
        $sheet->load(['centre:id,branch_id,code,name', 'collector:id,name', 'verifier:id,name', 'lines.installment.loan.member', 'lines.payments' => fn ($q) => $q->live()]);
        $sheet->lines->each(function (CollectionSheetLine $line) {
            $loan = $line->installment->loan;
            $sum = fn (string $type) => (string) $line->payments->where('payment_type', $type)
                ->reduce(fn ($total, $p) => $total->plus($p->amount), PaymentService::money(0));
            $line->setAttribute('loan_id', $loan->id)->setAttribute('loan_no', $loan->loan_no)
                ->setAttribute('member_id', $loan->member_id)->setAttribute('member_no', $loan->member->member_no)
                ->setAttribute('name_ta', $loan->member->name_ta)->setAttribute('member_group_id', $loan->member_group_id)
                ->setAttribute('installment_no', $line->installment->installment_no)
                ->setAttribute('due_date', $line->installment->due_date->toDateString())
                ->setAttribute('received', $sum('repayment'))->setAttribute('covered', $sum('group_cover'));
            $line->unsetRelation('installment');
        });

        return $sheet;
    }

    /** Every unpaid instalment of the centre's running loans that has fallen due by that day. */
    private function build(CollectionSheet $sheet): void
    {
        $date = $sheet->collection_date->toDateString();
        $due = LoanInstallment::open()->whereDate('due_date', '<=', $date)
            ->whereHas('loan', fn ($q) => $q->where('status', Status::DISBURSED)
                ->whereHas('memberGroup', fn ($g) => $g->where('centre_id', $sheet->centre_id))
                ->whereHas('events', fn ($e) => $e->where('event', 'disbursed')->whereDate('effective_on', '<=', $date)))
            ->orderBy('loan_id')->orderBy('installment_no')->get()->keyBy('id');

        foreach ($sheet->lines()->get() as $line) {
            if ($row = $due->pull($line->loan_installment_id)) {
                $line->update(['expected_amount' => (string) PaymentService::outstanding($row)]);
            } elseif ($line->payments()->exists()) {
                $line->update(['expected_amount' => '0']); // kept: reversed payments still point at it
            } else {
                $line->delete();
            }
        }
        foreach ($due as $row) {
            $sheet->lines()->create(['loan_installment_id' => $row->id, 'expected_amount' => (string) PaymentService::outstanding($row)]);
        }
    }

    /** Posts one line. Returns whether this loan is now short, so that nothing may go to a later week. */
    private function post(Loan $loan, CollectionSheetLine $line, array $entry, bool $short, array $common): bool
    {
        $owed = PaymentService::outstanding($line->installment->refresh());
        $parts = [['repayment', $loan->member_id, PaymentService::money($entry['received'] ?? '0')]];
        foreach ($entry['covers'] ?? [] as $cover) {
            $payer = (int) $cover['member_id'];
            if ($payer === $loan->member_id || ! Member::whereKey($payer)->where('member_group_id', $loan->member_group_id)->exists()) {
                throw new RuleException('Only another member of the same group can cover a payment.', 'lines');
            }
            $parts[] = ['group_cover', $payer, PaymentService::money($cover['amount'])];
        }
        $total = array_reduce($parts, fn ($sum, array $part) => $sum->plus($part[2]), PaymentService::money(0));
        if ($total->isZero()) {
            return $short || ! $owed->isZero();
        }

        $who = "Loan {$loan->loan_no}, instalment {$line->installment->installment_no}";
        if ($short) {
            throw new RuleException("{$who}: an earlier instalment of this loan is not fully paid.", 'lines');
        }
        if ($total->isGreaterThan($owed)) {
            throw new RuleException("{$who}: only {$owed} is owed.", 'lines');
        }
        if ($total->isLessThan($owed) && ! Setting::get('collection.allow_partial', $loan->branch_id)) {
            throw new RuleException("{$who}: part payments are not allowed, {$owed} is owed.", 'lines');
        }
        foreach ($parts as [$type, $payer, $amount]) {
            if (! $amount->isZero()) {
                $this->payments->record($loan, $amount, $common + [
                    'payment_type' => $type, 'payer_member_id' => $payer, 'collection_sheet_line_id' => $line->id,
                ], $line->installment->refresh());
            }
        }

        return $total->isLessThan($owed);
    }

    /** Entry later than the window of working days needs a permission and a written reason. */
    private function requireWindow(CollectionSheet $sheet, User $user, ?string $reason, int $branchId): void
    {
        $window = (int) Setting::get('collection.entry_window_working_days', $branchId);
        $weekend = Setting::get('working.weekend_days', $branchId);
        $day = Carbon::parse($sheet->collection_date->toDateString());
        $today = Carbon::parse(Backdate::today());
        $late = 0;
        while ($day->lt($today) && $late <= $window) {
            $late += in_array($day->addDay()->dayOfWeek, $weekend, true) ? 0 : 1;
        }
        if ($late <= $window) {
            return;
        }
        if (! $user->can('Collection Backdate')) {
            throw new RuleException("The entry window of {$window} working days has passed.", null, 403);
        }
        // Layer 2 (spec 5F): a late entry needs the permission and the Super Admin role.
        if (! $user->hasRole('Super Admin')) {
            throw new RuleException('Only Super Admin can enter a sheet after its entry window.', null, 403);
        }
        if (trim((string) $reason) === '') {
            throw new RuleException('Give the reason for the late entry.', 'backdate_reason');
        }
    }
}
