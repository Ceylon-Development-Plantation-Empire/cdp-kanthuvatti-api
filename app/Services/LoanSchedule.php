<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\LoanDueDateChange;
use App\Models\LoanInstallment;
use App\Models\User;
use App\Support\Status;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The due dates of a loan. Before payout they are kept on the loan; payout writes them on the instalments.
 * Only dates are ever changed here: no amount, balance or payment is touched.
 */
class LoanSchedule
{
    public const AUTOMATIC = 'automatic';

    public const MANUAL = 'manual';

    public const UPDATE = 'Update Loan Due Dates';

    private const SET = [self::AUTOMATIC => 'Set Automatic Loan Schedule', self::MANUAL => 'Set Manual Loan Schedule'];

    public function __construct(private readonly LoanCalculator $calculator) {}

    /** @return list<string> */
    public function generate(string $frequency, string $first, int $count): array
    {
        return $this->calculator->datesFrom($frequency, Carbon::parse($first), $count);
    }

    /**
     * The dates of a loan not yet paid out. The first time needs the permission of the method used;
     * changing saved dates needs the update permission and a reason.
     *
     * @param  array<string, mixed>  $schedule  method, and first_due_date or due_dates
     */
    public function plan(Loan $loan, array $schedule, User $user, ?string $reason = null): void
    {
        $method = $schedule['method'] ?? null;
        if (! isset(self::SET[$method])) {
            throw new RuleException('Choose automatic or manual scheduling.', 'method');
        }
        $old = $loan->planned_due_dates;
        $reason = $old === null ? null : $this->authoriseUpdate($user, $reason);
        if ($old === null && ! $user->can(self::SET[$method])) {
            throw new RuleException('You do not have permission to set this kind of schedule.', null, 403);
        }

        $count = count($loan->terms_snapshot['rows']);
        if ($method === self::AUTOMATIC) {
            $dates = $this->generate($loan->terms_snapshot['plan']['frequency'], (string) ($schedule['first_due_date'] ?? ''), $count);
        } else {
            $dates = array_values($schedule['due_dates'] ?? []);
            if (count($dates) !== $count) {
                throw new RuleException('Give a date for every instalment (:count).', 'due_dates', 422, ['count' => $count]);
            }
        }
        $today = Backdate::today();
        foreach ($dates as $i => $date) {
            if ($date < $today) {
                throw new RuleException('Due dates must be today or later.', 'due_dates');
            }
            if ($i > 0 && $date <= $dates[$i - 1]) {
                throw new RuleException('Each due date must be after the one before it.', 'due_dates');
            }
        }

        foreach ($dates as $i => $date) {
            if (($old[$i] ?? null) !== $date) {
                $this->record($loan, $i + 1, $old[$i] ?? null, $date, $reason, $user);
            }
        }
        $loan->fill(['schedule_method' => $method, 'planned_due_dates' => $dates])->save();
    }

    /** The saved dates, checked again at payout. @return list<string> */
    public function forPayout(Loan $loan): array
    {
        $dates = $loan->planned_due_dates;
        if ($dates === null) {
            throw new RuleException('Set the due dates before disbursing.', 'due_dates');
        }
        $terms = $loan->terms_snapshot;
        $stale = count($dates) !== count($terms['rows'])
            || ($loan->schedule_method === self::AUTOMATIC && $dates !== $this->generate($terms['plan']['frequency'], $dates[0], count($dates)));
        if ($stale) {
            throw new RuleException('The loan terms changed. Update the due dates before disbursing.', 'due_dates');
        }
        if ($dates[0] < Backdate::today()) {
            throw new RuleException('The first due date has passed. Update the due dates before disbursing.', 'due_dates');
        }

        return $dates;
    }

    /** Saves the dates of one loan, before or after payout. */
    public function save(Loan $loan, array $data, User $user): void
    {
        DB::transaction(function () use ($loan, $data, $user) {
            $this->apply(collect([Loan::lockForUpdate()->findOrFail($loan->id)]), $data, $user);
        });
    }

    /** One common schedule for every member loan of a group loan: all of them change, or none. */
    public function saveGroup(GroupLoan $groupLoan, array $data, User $user): void
    {
        DB::transaction(function () use ($groupLoan, $data, $user) {
            $this->apply($this->members($groupLoan, true), $data, $user);
        }, 3);
    }

    /** The member loans a common schedule covers: once paid out, only the running ones. @return Collection<int, Loan> */
    public function members(GroupLoan $groupLoan, bool $lock = false): Collection
    {
        $loans = Loan::where('group_loan_id', $groupLoan->id)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()
            ->reject(fn (Loan $loan) => in_array($loan->status, Status::LOAN_NOT_PAID_OUT, true));
        $running = $loans->where('status', 'disbursed');

        return ($running->isNotEmpty() ? $running : $loans)->values();
    }

    /** @param  Collection<int, Loan>  $loans  locked */
    private function apply(Collection $loans, array $data, User $user): void
    {
        if ($loans->isEmpty()) {
            throw new RuleException('There is no loan whose due dates can be changed.');
        }
        $paidOut = $loans->filter(fn (Loan $loan) => $loan->installments()->exists());
        if ($paidOut->isEmpty()) {
            $loans->each(fn (Loan $loan) => $this->plan($loan, $data, $user, $data['reason'] ?? null));

            return;
        }
        if ($paidOut->count() !== $loans->count() || $loans->contains(fn (Loan $loan) => $loan->status !== 'disbursed')) {
            throw new RuleException('Due dates can be changed only on a running loan.');
        }
        $reason = $this->authoriseUpdate($user, $data['reason'] ?? null);
        $changes = array_column($data['changes'] ?? [], 'due_date', 'installment_no');
        if (! $changes) {
            throw new RuleException('Change at least one date.', 'changes');
        }

        $common = [];
        foreach ($loans as $loan) {
            $rows = $loan->installments()->lockForUpdate()->get()->keyBy('installment_no');
            $moved = [];
            foreach ($changes as $no => $date) {
                $row = $rows->get($no);
                if (! $row) {
                    throw new RuleException('Instalment :no does not exist.', 'changes', 422, ['no' => $no]);
                }
                $old = $row->due_date->toDateString();
                if (($common[$no] ??= $old) !== $old) {
                    throw new RuleException('The member loans no longer share the date of instalment :no.', 'changes', 422, ['no' => $no]);
                }
                if ($old === $date) {
                    continue;
                }
                if (! $this->untouched($row)) {
                    throw new RuleException('Instalment :no is paid or part paid; its date cannot change.', 'changes', 422, ['no' => $no]);
                }
                if ($date < Backdate::today()) {
                    throw new RuleException('Due dates must be today or later.', 'changes');
                }
                $row->due_date = $date;
                $moved[$no] = $old;
            }
            // Only the neighbours of a moved date are checked: older rows may have waived lines between them.
            $previous = null;
            foreach ($rows->where('status', '!=', 'waived')->sortKeys() as $row) {
                if ($previous && (isset($moved[$row->installment_no]) || isset($moved[$previous->installment_no]))
                    && $row->due_date->toDateString() <= $previous->due_date->toDateString()) {
                    throw new RuleException('Each due date must be after the one before it.', 'changes');
                }
                $previous = $row;
            }
            foreach ($moved as $no => $old) {
                $rows[$no]->save();
                $this->record($loan, $no, $old, $rows[$no]->due_date->toDateString(), $reason, $user);
            }
        }
    }

    public function untouched(LoanInstallment $row): bool
    {
        return $row->status === 'due' && ! (float) $row->principal_paid && ! (float) $row->interest_paid && ! (float) $row->fee_paid;
    }

    private function authoriseUpdate(User $user, ?string $reason): string
    {
        if (! $user->can(self::UPDATE)) {
            throw new RuleException('You do not have permission to change saved due dates.', null, 403);
        }
        if (trim((string) $reason) === '') {
            throw new RuleException('Give the reason for changing the due dates.', 'reason');
        }

        return trim($reason);
    }

    private function record(Loan $loan, int $no, ?string $old, string $new, ?string $reason, User $user): void
    {
        LoanDueDateChange::create([
            'loan_id' => $loan->id, 'installment_no' => $no, 'old_date' => $old, 'new_date' => $new, 'reason' => $reason, 'user_id' => $user->id,
        ]);
    }
}
