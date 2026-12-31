<?php

namespace App\Services;

use App\Exceptions\RuleException;
use App\Models\ExtensionPlan;
use App\Models\GroupLoan;
use App\Models\Loan;
use App\Models\LoanExtension;
use App\Models\LoanInstallment;
use App\Models\Setting;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Extending a running loan: more instalments and additional interest, on the same loan. A request records
 * the schedule as it is and as it would be; approval applies exactly that, or refuses if the loan has
 * changed since. Paid amounts stay on their rows, so earlier payments can still be reversed.
 */
class ExtensionService
{
    private const PARTS = ['principal', 'interest', 'fee'];

    public function __construct(
        private readonly PaymentService $payments,
        private readonly LoanCalculator $calculator,
    ) {}

    /**
     * The additional interest of one extension, in the loan's rounding unit. A percentage is charged once on
     * the basis amount. A weekly amount is meant for the reference (original) principal, so it is scaled to the
     * basis before it is multiplied by the number of weekly instalments.
     */
    public static function interest(
        string $method, BigDecimal $basis, BigDecimal $reference, ?string $rate, ?string $weekly, int $installments, BigDecimal $unit,
    ): BigDecimal {
        $exact = $method === 'percentage'
            ? BigRational::of($basis)->multipliedBy((string) $rate)->dividedBy(100)
            : BigRational::of((string) $weekly)->multipliedBy($basis)->dividedBy($reference)->multipliedBy($installments);

        return $exact->dividedBy($unit)->toScale(0, RoundingMode::HALF_UP)->multipliedBy($unit)->toScale(2);
    }

    /**
     * One part spread over the instalments: each takes the amount rounded down to the unit, or the given
     * amount, and the last takes what is left.
     *
     * @return list<BigDecimal>
     */
    private static function split(BigDecimal $total, BigDecimal $unit, int $count, ?BigDecimal $each = null): array
    {
        $size = $total->dividedBy($unit->multipliedBy($count), 0, RoundingMode::DOWN)->multipliedBy($unit)->toScale(2);
        if ($each) {
            if (! $each->remainder($unit)->isZero() || $each->multipliedBy($count - 1)->isGreaterThanOrEqualTo($total)) {
                throw new RuleException('The principal in each instalment does not fit this number of instalments.', 'principal_each');
            }
            $size = $each;
        }
        $shares = array_fill(0, $count, $size);
        $shares[$count - 1] = $total->minus($size->multipliedBy($count - 1));

        return $shares;
    }

    /**
     * The figures of a plan for sample balances, by the same interest and spreading rules as a request.
     * There is no loan, so nothing is missed or carried and no earlier unpaid interest is in the instalments.
     */
    public function estimate(array $data): array
    {
        $count = (int) $data['installment_count'];
        $unit = BigDecimal::of((string) ($data['rounding_unit'] ?? 1));
        $original = PaymentService::money($data['original_principal']);
        $outstanding = PaymentService::money($data['outstanding_principal']);
        $basis = $data['interest_basis'] === 'original' ? $original : $outstanding;
        $method = $data['interest_method'];
        $interest = self::interest(
            $method, $basis, $original,
            $method === 'percentage' ? (string) $data['interest_rate'] : null,
            $method === 'weekly' ? (string) $data['weekly_amount'] : null,
            $count, $unit,
        );
        $each = isset($data['principal_each']) ? PaymentService::money($data['principal_each']) : null;
        $principalShare = self::split($outstanding, $unit, $count, $each)[0];
        $interestShare = self::split($interest, $unit, $count)[0];

        return [
            'basis_amount' => (string) $basis->toScale(2),
            'interest_amount' => (string) $interest,
            'per_installment_principal' => (string) $principalShare->toScale(2),
            'per_installment_interest' => (string) $interestShare->toScale(2),
            'per_installment_total' => (string) $principalShare->plus($interestShare)->toScale(2),
            'total_payable' => (string) $outstanding->plus($interest)->toScale(2),
        ];
    }

    /** What a request would do, without saving it. */
    public function preview(Loan $loan, array $data): array
    {
        return $this->propose($loan, $this->fromPlan(collect([$loan]), $data, false), BigDecimal::of((string) $loan->principal));
    }

    /** @return list<array> one proposal for each member share that still owes principal */
    public function previewGroup(GroupLoan $groupLoan, array $data): array
    {
        [$loans, $reference] = $this->shares($groupLoan, false);

        $data = $this->fromPlan($loans, $data, true);

        return $loans->map(fn (Loan $loan) => $this->propose($loan, $data, $reference))->values()->all();
    }

    public function request(Loan $loan, array $data, User $user): LoanExtension
    {
        $shared = SharedShares::lockable($loan->group_loan_id);
        $new = null;

        $extension = DB::transaction(function () use ($loan, $data, $user, $shared, &$new) {
            SharedShares::lock($shared);
            $loan = Loan::lockForUpdate()->findOrFail($loan->id);
            $key = $data['idempotency_key'] ?? null;
            if ($key && $same = LoanExtension::where('idempotency_key', $key)->lockForUpdate()->first()) {
                if ($same->loan_id !== $loan->id) {
                    throw new RuleException('This key was used for another request.', 'idempotency_key');
                }

                return $same;
            }

            $data = $this->fromPlan(collect([$loan]), $data, false);

            return $new = $this->submitted($this->save($loan, $data, $user, BigDecimal::of((string) $loan->principal), $key), $user);
        }, 3);
        $this->announce($new, $user);

        return $extension;
    }

    /** @return Collection<int, LoanExtension> */
    public function requestGroup(GroupLoan $groupLoan, array $data, User $user): Collection
    {
        $new = null;
        $extensions = DB::transaction(function () use ($groupLoan, $data, $user, &$new) {
            SharedShares::lock($groupLoan->id);
            [$loans, $reference] = $this->shares($groupLoan, true);
            $key = $data['idempotency_key'] ?? null;
            if ($key && $same = LoanExtension::where('idempotency_key', $key)->lockForUpdate()->first()) {
                if ($same->group_loan_id !== $groupLoan->id) {
                    throw new RuleException('This key was used for another request.', 'idempotency_key');
                }

                return LoanExtension::where('group_ref', $same->group_ref)->orderBy('id')->get();
            }
            $ref = (string) Str::uuid();
            $data = $this->fromPlan($loans, $data, true);

            $rows = $loans->values()->map(function (Loan $loan) use ($data, $user, $reference, $ref, $groupLoan, &$key) {
                $extension = $this->save($loan, $data, $user, $reference, $key, ['group_loan_id' => $groupLoan->id, 'group_ref' => $ref]);
                $key = null;

                return $extension;
            });

            $rows = $rows->map(fn (LoanExtension $extension) => $this->submitted($extension, $user));
            $new = $rows->first();

            return $rows;
        }, 3);
        // One decision for the whole group, so one notice.
        $this->announce($new, $user);

        return $extensions;
    }

    /**
     * One step of the shared approval cycle on a request, or on every row of a group request: all of them,
     * or none. Locks the group, then the loans, then the requests, as a new request does.
     *
     * @param  string  $action  review, approve, hold, requestReopen, acceptReopen, refuseReopen or reject
     */
    public function step(Collection $extensions, string $action, User $user, ?string $reason = null): Collection
    {
        $ids = $extensions->pluck('id');
        $loanIds = $extensions->pluck('loan_id')->sort()->values();
        $groupLoanId = SharedShares::lockable($extensions->first()->group_loan_id ?? Loan::whereKey($loanIds->first())->value('group_loan_id'));

        $stepped = DB::transaction(function () use ($ids, $loanIds, $groupLoanId, $action, $user, $reason) {
            SharedShares::lock($groupLoanId);
            Loan::whereIn('id', $loanIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $rows = LoanExtension::whereKey($ids)->orderBy('loan_id')->lockForUpdate()->get();
            $cycle = app(ExtensionCycle::class);
            $cycle->notifications = false; // told once, after the whole step is kept
            foreach ($rows as $row) {
                $cycle->{$action}($row, $user, ...($reason === null ? [] : [$reason]));
            }

            return $rows->map->fresh();
        }, 3);
        $this->announce($stepped->first(), $user);

        return $stepped;
    }

    /** Tells the notification rules about the last thing that happened to a request. Call after the commit. */
    private function announce(?LoanExtension $extension, User $user): void
    {
        if (! $extension) {
            return;
        }
        $title = match ($extension->events()->reorder('id', 'desc')->value('event')) {
            'submitted' => 'Loan ready for review',
            'reviewed' => 'Loan waiting for approval',
            'approved' => $extension->status === 'approved' ? 'Loan approved' : 'Loan waiting for approval',
            'put_on_hold' => 'Loan put on hold',
            'reopen_requested' => 'Loan reopen requested',
            'reopen_accepted' => 'Loan reopened',
            'reopen_refused' => 'Loan reopen refused',
            default => 'Loan rejected',
        };
        app(ExtensionCycle::class)->notify($extension, $user, $title);
    }

    /** Refuses when the loan would no longer give the schedule the request recorded. */
    public function assertUnchanged(LoanExtension $extension): void
    {
        $this->proposalFor($extension, Loan::findOrFail($extension->loan_id));
    }

    /** Writes the approved extension onto the loan and returns its cycle number. Call with the loan locked. */
    public function activate(LoanExtension $extension, User $user): int
    {
        $loan = Loan::lockForUpdate()->findOrFail($extension->loan_id);
        $this->apply($loan, $this->proposalFor($extension, $loan));
        $loan->events()->create([
            'event' => 'extended', 'from_status' => $loan->status, 'to_status' => $loan->status,
            'reason' => $extension->reason, 'user_id' => $user->id, 'occurred_at' => now(),
        ]);

        return LoanExtension::where('loan_id', $loan->id)->where('status', 'approved')->count() + 1;
    }

    private function proposalFor(LoanExtension $extension, Loan $loan): array
    {
        $data = $extension->only(['basis', 'method', 'missed_method', 'installments', 'reason']) + [
            'rate' => $extension->rate, 'weekly_amount' => $extension->weekly_amount,
            'principal_each' => $extension->principal_each, 'first_due_date' => $extension->first_due_date->toDateString(),
        ];
        $proposal = $this->propose($loan, $data, BigDecimal::of((string) $extension->reference_principal));
        if ($proposal['schedule_hash'] !== $extension->schedule_hash) {
            throw new RuleException('The loan has changed since this extension was asked for. Reject it and ask again.');
        }

        return $proposal;
    }

    /** The member shares a group extension covers, and the principal a weekly amount is meant for. */
    private function shares(GroupLoan $groupLoan, bool $lock): array
    {
        if ($groupLoan->structure !== 'shared') {
            throw new RuleException('This is not a shared group loan.');
        }
        $query = Loan::where('group_loan_id', $groupLoan->id)->orderBy('id');
        $all = $lock ? $query->lockForUpdate()->get() : $query->get();
        $loans = $all->filter(fn (Loan $loan) => $loan->status === 'disbursed'
            && PaymentService::total($loan->installments()->open()->get(), ['principal'])->isPositive());
        if ($loans->isEmpty()) {
            throw new RuleException('There is no unpaid principal to extend.');
        }
        $reference = $all->reduce(fn (BigDecimal $sum, Loan $loan) => $sum->plus((string) $loan->principal), PaymentService::money(0));

        return [$loans, $reference];
    }

    /**
     * The request with the chosen plan's terms in place of typed ones. The plan row is held, so it cannot
     * be edited or switched off while the request is being written.
     */
    private function fromPlan(Collection $loans, array $data, bool $wholeGroup): array
    {
        $plan = ExtensionPlan::whereKey($data['extension_plan_id'])->sharedLock()->first();
        if (! $plan || ! $loans->every(fn (Loan $loan) => $plan->appliesTo($loan, $wholeGroup))) {
            throw new RuleException('This extension plan is switched off or does not fit this loan.', 'extension_plan_id');
        }
        $terms = $plan->only(ExtensionPlan::TERMS);

        return array_filter($terms, fn ($value) => $value !== null) + [
            'first_due_date' => $data['first_due_date'], 'reason' => $data['reason'] ?? null,
            'extension_plan_id' => $plan->id,
            'plan_snapshot' => $plan->only(['id', 'code', 'name', 'used_for', 'frequency', ...ExtensionPlan::TERMS]),
        ];
    }

    private function save(Loan $loan, array $data, User $user, BigDecimal $reference, ?string $key, array $extra = []): LoanExtension
    {
        if (LoanExtension::where('loan_id', $loan->id)->whereNotNull('open_marker')->lockForUpdate()->exists()) {
            throw new RuleException('This loan already has an extension request waiting for a decision.');
        }
        $proposal = $this->propose($loan, $data, $reference);

        return LoanExtension::create($extra + [
            'loan_id' => $loan->id, 'status' => 'forming', 'open_marker' => 1,
            'extension_plan_id' => $data['extension_plan_id'], 'plan_snapshot' => $data['plan_snapshot'],
            'basis' => $proposal['basis'], 'method' => $proposal['method'], 'missed_method' => $proposal['missed_method'],
            'rate' => $proposal['rate'], 'weekly_amount' => $proposal['weekly_amount'], 'installments' => $proposal['installments'],
            'principal_each' => $proposal['principal_each'], 'first_due_date' => $proposal['first_due_date'],
            'reference_principal' => $proposal['reference_principal'], 'outstanding_principal' => $proposal['outstanding_principal'],
            'basis_amount' => $proposal['basis_amount'], 'interest_amount' => $proposal['interest_amount'],
            'before_rows' => $proposal['before'], 'after_rows' => $proposal['after'], 'schedule_hash' => $proposal['schedule_hash'],
            'reason' => $data['reason'], 'idempotency_key' => $key, 'requested_by' => $user->id,
        ]);
    }

    /** Asking is entering and submitting in one: the request then waits for review. */
    private function submitted(LoanExtension $extension, User $user): LoanExtension
    {
        $extension->events()->create([
            'event' => 'created', 'to_status' => $extension->status, 'user_id' => $user->id, 'occurred_at' => now(),
        ]);
        $cycle = app(ExtensionCycle::class);
        $cycle->notifications = false;
        $cycle->submit($extension, $user);

        return $extension->fresh();
    }

    private function propose(Loan $loan, array $data, BigDecimal $reference): array
    {
        if ($loan->status !== 'disbursed') {
            throw new RuleException('Only a running loan can be extended.');
        }
        $max = (int) Setting::get('extension.max_cycles', $loan->branch_id);
        if ($max && LoanExtension::where('loan_id', $loan->id)->where('status', 'approved')->count() >= $max) {
            throw new RuleException('This loan has already had the most extensions allowed.');
        }
        $rows = $loan->installments()->get();
        $open = $rows->whereIn('status', ['due', 'partial']);
        $outstanding = PaymentService::total($open, ['principal']);
        if (! $outstanding->isPositive()) {
            throw new RuleException('There is no unpaid principal to extend.');
        }
        $count = (int) $data['installments'];
        $frequency = $loan->terms_snapshot['plan']['frequency'];
        $method = $data['method'];
        if ($method === 'weekly' && $frequency !== 'weekly') {
            throw new RuleException('A fixed weekly amount needs a loan with weekly instalments.', 'method');
        }
        $today = Backdate::today();
        $first = $data['first_due_date'];
        $settled = $rows->where('status', 'paid')->max(fn (LoanInstallment $row) => $row->due_date->toDateString());
        if ($first < $today || ($settled && $first <= $settled)) {
            throw new RuleException('The new date must be today or later, and after the last paid instalment.', 'first_due_date');
        }

        $missedMethod = $data['missed_method'] ?? Setting::get('extension.missed_payment_method', $loan->branch_id);
        $missed = $open->filter(fn (LoanInstallment $row) => $row->due_date->toDateString() < $today);
        $ahead = $open->diffUsing($missed, fn ($a, $b) => $a->id <=> $b->id);
        $pool = $missedMethod === 'recalculate' ? $open : $ahead; // spread evenly over the new instalments
        $carried = $missedMethod === 'carry_forward' ? $missed : $open->take(0); // added to the first one
        // With "overdue" and every instalment already late the new rows carry the additional interest only.

        $unit = BigDecimal::of((string) ($loan->rounding_unit ?? 1));
        $basis = $data['basis'] === 'original' ? PaymentService::money($loan->principal) : $outstanding;
        $rate = $method === 'percentage' ? (string) $data['rate'] : null;
        $weekly = $method === 'weekly' ? (string) $data['weekly_amount'] : null;
        $interest = self::interest($method, $basis, $reference, $rate, $weekly, $count, $unit);

        $each = isset($data['principal_each']) ? PaymentService::money($data['principal_each']) : null;
        $shares = [];
        foreach (self::PARTS as $part) {
            $total = PaymentService::total($pool, [$part]);
            if ($part === 'interest') {
                $total = $total->plus($interest);
            }
            $shares[$part] = self::split($total, $unit, $count, $part === 'principal' ? $each : null);
            $shares[$part][0] = $shares[$part][0]->plus(PaymentService::total($carried, [$part]));
        }

        $moved = $pool->merge($carried)->pluck('id')->flip();
        $line = fn (LoanInstallment $row) => [
            'id' => $row->id, 'installment_no' => $row->installment_no, 'due_date' => $row->due_date->toDateString(),
        ] + collect(self::PARTS)->flatMap(fn ($part) => [
            "{$part}_due" => (string) PaymentService::money($row->{"{$part}_due"}),
            "{$part}_paid" => (string) PaymentService::money($row->{"{$part}_paid"}),
        ])->all() + ['status' => $row->status];
        $before = $rows->map($line)->values()->all();
        $after = array_map(function (array $row) use ($moved) {
            if (! $moved->has($row['id'])) {
                return $row + ['change' => 'unchanged'];
            }
            foreach (self::PARTS as $part) {
                $row["{$part}_due"] = $row["{$part}_paid"];
            }

            return ['status' => 'moved', 'change' => 'moved'] + $row;
        }, $before);

        $number = (int) $rows->max('installment_no');
        foreach ($this->calculator->datesFrom($frequency, Carbon::parse($first), $count) as $i => $date) {
            $new = ['id' => null, 'installment_no' => ++$number, 'due_date' => $date];
            foreach (self::PARTS as $part) {
                $new["{$part}_due"] = (string) $shares[$part][$i];
                $new["{$part}_paid"] = '0.00';
            }
            $after[] = $new + ['status' => 'due', 'change' => 'new'];
        }

        $proposal = [
            'loan_id' => $loan->id, 'loan_no' => $loan->loan_no, 'member_id' => $loan->member_id,
            'basis' => $data['basis'], 'method' => $method, 'missed_method' => $missedMethod,
            'rate' => $rate, 'weekly_amount' => $weekly, 'installments' => $count,
            'principal_each' => $each ? (string) $each : null, 'first_due_date' => $first,
            'reference_principal' => (string) $reference->toScale(2), 'outstanding_principal' => (string) $outstanding,
            'basis_amount' => (string) $basis, 'interest_amount' => (string) $interest,
            'before' => $before, 'after' => $after,
        ];

        return $proposal + ['schedule_hash' => hash('sha256', json_encode([$before, $after]))];
    }

    /** Writes an approved proposal onto the instalments. Call with the loan locked. */
    private function apply(Loan $loan, array $proposal): void
    {
        $rows = $loan->installments()->lockForUpdate()->get()->keyBy('id');
        $stage = $rows->max('stage_no');
        foreach ($proposal['after'] as $line) {
            if ($line['change'] === 'unchanged') {
                continue;
            }
            $due = [];
            foreach (self::PARTS as $part) {
                $due["{$part}_due"] = $line["{$part}_due"];
            }
            if ($line['change'] === 'moved') {
                // Not settle(): a row left with nothing owed here was not paid.
                $rows[$line['id']]->update($due + ['status' => 'moved', 'settled_on' => null]);

                continue;
            }
            $row = $loan->installments()->create($due + [
                'installment_no' => $line['installment_no'], 'stage_no' => $stage, 'due_date' => $line['due_date'],
                'principal_paid' => 0, 'interest_paid' => 0, 'fee_paid' => 0, 'status' => 'due',
            ]);
            $this->payments->settle($row, Backdate::today());
        }
        $loan->restateBalances();
    }
}
