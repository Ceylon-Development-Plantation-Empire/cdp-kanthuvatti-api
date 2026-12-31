<?php

namespace App\Services\Reports;

use App\Models\Member;
use App\Models\Setting;
use App\Services\PaymentService;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every figure comes from the loan, instalment, payment and event rows: nothing is stored or estimated.
 * Arrears and portfolio are worked out as they stood at the end of the "to" date.
 */
class ReportService
{
    /** name in the URL => the word in its permissions ("{word} Report Index"). */
    public const REPORTS = [
        'disbursements' => 'Disbursement', 'collections' => 'Collection', 'arrears' => 'Arrears', 'portfolio' => 'Portfolio',
        'fees' => 'Fee', 'write-offs' => 'Write Off', 'rejections' => 'Rejection',
        'member-groups' => 'Member Group',
        'memberships' => 'Member Group', 'transfers' => 'Member Group',
    ];

    private const PARTS = ['principal', 'interest', 'fee'];

    /** @return array{report: string, filters: array, columns: list<string>, rows: list<array>, totals: array} */
    public function run(string $name, ReportFilters $filters): array
    {
        [$columns, $rows, $sums] = match ($name) {
            'disbursements' => $this->disbursements($filters),
            'collections' => $this->collections($filters),
            'arrears' => $this->arrears($filters),
            'portfolio' => $this->portfolio($filters),
            'fees' => $this->fees($filters),
            'write-offs' => $this->writeOffs($filters),
            'rejections' => $this->rejections($filters),
            'member-groups' => $this->memberGroups($filters),
            'memberships' => $this->memberships($filters),
            'transfers' => $this->transfers($filters),
        };
        $totals = ['rows' => count($rows)];
        foreach ($sums as $column) {
            $totals[$column] = (string) $this->sum(array_column($rows, $column));
        }

        return ['report' => $name, 'filters' => $filters->toArray(), 'columns' => $columns, 'rows' => $rows, 'totals' => $totals];
    }

    private function disbursements(ReportFilters $filters): array
    {
        $rows = $this->loans($filters)->join('loan_events as e', fn ($j) => $j->on('e.loan_id', '=', 'l.id')->where('e.event', 'disbursed'))
            ->whereBetween('e.effective_on', [$filters->from, $filters->to])->orderBy('e.effective_on')->orderBy('l.id')
            ->get(['l.loan_no', 'm.member_no', 'm.name_ta as member_name', 'c.code as centre', 'g.code as group', 'e.effective_on as disbursed_on', 'l.principal', 'l.terms_snapshot'])
            ->map(function (object $row) {
                $terms = json_decode($row->terms_snapshot, true);
                unset($row->terms_snapshot);

                $gst = $terms['gst'] ?? '0';

                return (array) $row + [
                    'fee' => $this->money($terms['fee']), 'gst' => $this->money($gst), 'total_charges' => $this->money($terms['total_charges'] ?? $terms['fee']),
                    'net_disbursement' => $this->money($terms['net_disbursement']),
                ];
            })->all();

        // The GST columns are only there when some loan in the report was charged GST.
        [$rows, $charges] = $this->withoutEmptyGst($rows, ['fee', 'gst', 'total_charges'], ['fee']);

        return [['loan_no', 'member_no', 'member_name', 'centre', 'group', 'disbursed_on', 'principal', ...$charges, 'net_disbursement'], $rows, ['principal', ...$charges, 'net_disbursement']];
    }

    /** What fell due in the period against what has been paid on it, and the money taken in the period. */
    private function collections(ReportFilters $filters): array
    {
        $where = ['c.code as centre', 'g.code as group', 'g.id as group_id'];
        $dues = $this->loans($filters)->join('loan_installments as i', 'i.loan_id', '=', 'l.id')
            ->whereBetween('i.due_date', [$filters->from, $filters->to])
            ->groupBy('g.id', 'g.code', 'c.code')->select($where)
            ->selectRaw('SUM(i.principal_due + i.interest_due + i.fee_due) as due, SUM(i.principal_paid + i.interest_paid + i.fee_paid) as received')
            ->selectRaw("SUM(CASE WHEN i.status = 'waived' THEN i.principal_due + i.interest_due + i.fee_due - i.principal_paid - i.interest_paid - i.fee_paid ELSE 0 END) as waived")
            ->get()->keyBy('group_id');
        $money = $this->ledger($filters)->whereRaw("COALESCE(o.payment_type, p.payment_type) != 'fee'")
            ->whereBetween('p.collected_on', [$filters->from, $filters->to])
            ->groupBy('g.id', 'g.code', 'c.code')->select($where)->selectRaw('SUM(p.amount) as collected')
            ->get()->keyBy('group_id');

        $rows = $dues->keys()->merge($money->keys())->unique()->map(function (int $id) use ($dues, $money) {
            $due = $dues->get($id);
            $from = $due ?? $money->get($id);
            $owed = $this->money($due->due ?? 0);
            $waived = $this->money($due->waived ?? 0);
            $received = $this->money($due->received ?? 0);

            return [
                'centre' => $from->centre, 'group' => $from->group, 'due' => $owed, 'received' => $received, 'waived' => $waived,
                'unpaid' => (string) BigDecimal::of($owed)->minus($received)->minus($waived),
                'collected_in_period' => $this->money($money->get($id)->collected ?? 0),
            ];
        })->sortBy(['centre', 'group'])->values()->all();

        return [['centre', 'group', 'due', 'received', 'waived', 'unpaid', 'collected_in_period'], $rows, ['due', 'received', 'waived', 'unpaid', 'collected_in_period']];
    }

    /** Each overdue instalment in the age band of its own due date. */
    private function arrears(ReportFilters $filters): array
    {
        $limits = collect(Setting::get('reports.ageing_days'))->sort()->values();
        $bands = [];
        $from = 1;
        foreach ($limits as $limit) {
            $bands["days_{$from}_{$limit}"] = $limit;
            $from = $limit + 1;
        }
        $bands["days_{$from}_plus"] = PHP_INT_MAX;

        $asOf = Carbon::parse($filters->to);
        $rows = $this->openInstalments($filters)->filter(fn (object $i) => $i->due_date < $filters->to && $i->total->isPositive())
            ->groupBy('loan_id')->map(function (Collection $late) use ($bands, $asOf) {
                $first = $late->first();
                $row = [
                    'loan_no' => $first->loan_no, 'member_no' => $first->member_no, 'member_name' => $first->member_name,
                    'centre' => $first->centre, 'group' => $first->group, 'overdue_installments' => $late->count(),
                    'oldest_due_date' => $late->min('due_date'),
                    'days_overdue' => (int) Carbon::parse($late->min('due_date'))->diffInDays($asOf),
                ];
                $amounts = array_map(fn () => [], $bands);
                foreach ($late as $installment) {
                    $age = (int) Carbon::parse($installment->due_date)->diffInDays($asOf);
                    $amounts[array_key_first(array_filter($bands, fn (int $limit) => $age <= $limit))][] = $installment->total;
                }
                foreach ($amounts as $band => $values) {
                    $row[$band] = (string) $this->sum($values);
                }

                return $row + ['overdue' => (string) $this->sum($late->pluck('total')->all())];
            })->sortByDesc('days_overdue')->values()->all();
        $columns = ['loan_no', 'member_no', 'member_name', 'centre', 'group', 'overdue_installments', 'oldest_due_date', 'days_overdue', ...array_keys($bands), 'overdue'];

        return [$columns, $rows, [...array_keys($bands), 'overdue']];
    }

    private function portfolio(ReportFilters $filters): array
    {
        $rows = $this->openInstalments($filters)->groupBy('group_id')->map(function (Collection $instalments) use ($filters) {
            $first = $instalments->first();
            $late = $instalments->where('due_date', '<', $filters->to);

            return [
                'centre' => $first->centre, 'group' => $first->group, 'loans' => $instalments->unique('loan_id')->count(),
                'principal' => (string) $this->sum($instalments->pluck('principal')->all()),
                'interest' => (string) $this->sum($instalments->pluck('interest')->all()),
                'fee' => (string) $this->sum($instalments->pluck('fee')->all()),
                'outstanding' => (string) $this->sum($instalments->pluck('total')->all()),
                'overdue' => (string) $this->sum($late->pluck('total')->all()),
            ];
        })->sortBy(['centre', 'group'])->values()->all();

        return [['centre', 'group', 'loans', 'principal', 'interest', 'fee', 'outstanding', 'overdue'], $rows, ['loans', 'principal', 'interest', 'fee', 'outstanding', 'overdue']];
    }

    /** Fees taken on their own (upfront or out of the payout) and the fee parts of instalments. */
    private function fees(ReportFilters $filters): array
    {
        $columns = ['receipt_no', 'loan_no', 'member_no', 'member_name', 'centre', 'group', 'collected_on', 'source', 'charge', 'gst', 'amount'];
        $select = ['p.receipt_no', 'l.loan_no', 'm.member_no', 'm.name_ta as member_name', 'c.code as centre', 'g.code as group', 'p.collected_on'];
        $grouped = ['p.id', 'p.gst_amount', 'p.receipt_no', 'l.loan_no', 'm.member_no', 'm.name_ta', 'c.code', 'g.code', 'p.collected_on'];
        $period = fn () => $this->ledger($filters)->whereBetween('p.collected_on', [$filters->from, $filters->to])->select($select);

        $charges = $period()->whereRaw("COALESCE(o.payment_type, p.payment_type) = 'fee'")
            ->selectRaw("'charge' as source, p.gst_amount as gst, p.amount as amount")->get();
        $parts = $period()->join('loan_payment_allocations as a', 'a.loan_payment_id', '=', 'p.id')->groupBy($grouped)
            ->selectRaw("'instalment' as source, p.gst_amount as gst, SUM(a.fee) as amount")->havingRaw('SUM(a.fee) != 0')->get();
        $rows = $charges->concat($parts)->sortBy([['collected_on', 'asc'], ['receipt_no', 'asc']])
            ->map(function (object $row) use ($columns) {
                $values = [
                    'charge' => $this->money(PaymentService::money($row->amount)->minus(PaymentService::money($row->gst))),
                    'gst' => $this->money($row->gst), 'amount' => $this->money($row->amount),
                ] + (array) $row;

                return array_replace(array_flip($columns), $values);
            })->values()->all();

        [$rows, $charges] = $this->withoutEmptyGst($rows, ['charge', 'gst', 'amount'], ['amount']);

        return [[...array_slice($columns, 0, -3), ...$charges], $rows, $charges];
    }

    /** @return array{array<int, array<string, mixed>>, list<string>} the rows and the money columns to show */
    private function withoutEmptyGst(array $rows, array $with, array $without): array
    {
        foreach ($rows as $row) {
            if (! PaymentService::money($row['gst'])->isZero()) {
                return [$rows, $with];
            }
        }
        $drop = array_flip(array_diff($with, $without));

        return [array_map(fn (array $row) => array_diff_key($row, $drop), $rows), $without];
    }

    private function writeOffs(ReportFilters $filters): array
    {
        $loans = $this->loans($filters)->join('loan_events as e', fn ($j) => $j->on('e.loan_id', '=', 'l.id')->where('e.event', 'written_off'))
            ->where('e.occurred_at', '<=', $filters->instants()[1])->orderBy('e.occurred_at')
            ->get(['l.id', 'l.loan_no', 'm.member_no', 'm.name_ta as member_name', 'c.code as centre', 'g.code as group', 'e.occurred_at', 'e.reason']);
        $ids = $loans->pluck('id');
        $left = DB::table('loan_installments')->whereIn('loan_id', $ids)->whereIn('status', ['due', 'partial'])->groupBy('loan_id')
            ->selectRaw('loan_id, SUM(principal_due + interest_due + fee_due - principal_paid - interest_paid - fee_paid) as amount')->pluck('amount', 'loan_id');
        $recoveries = DB::table('loan_payments as p')->leftJoin('loan_payments as o', 'o.id', '=', 'p.reversal_of_id')
            ->whereIn('p.loan_id', $ids)->whereRaw("COALESCE(o.payment_type, p.payment_type) != 'fee'")
            ->get(['p.loan_id', 'p.amount', 'p.collected_on', 'p.created_at'])->groupBy('loan_id');

        $rows = $loans->map(function (object $loan) use ($filters, $left, $recoveries) {
            $after = ($recoveries->get($loan->id) ?? collect())->where('created_at', '>=', $loan->occurred_at);
            $on = Carbon::parse($loan->occurred_at, 'UTC')->timezone('Asia/Kolkata')->toDateString();
            // What was owed on the day is what is still owed plus everything recovered since.
            $written = BigDecimal::of($this->money($left[$loan->id] ?? 0))->plus($this->sum($after->pluck('amount')->all()));
            $until = $this->sum($after->where('collected_on', '<=', $filters->to)->pluck('amount')->all());

            return [
                'loan_no' => $loan->loan_no, 'member_no' => $loan->member_no, 'member_name' => $loan->member_name,
                'centre' => $loan->centre, 'group' => $loan->group, 'written_off_on' => $on, 'reason' => (string) $loan->reason,
                'written_off' => (string) $written,
                'written_off_in_period' => $on >= $filters->from ? (string) $written : '0.00',
                'recovered_in_period' => (string) $this->sum($after->whereBetween('collected_on', [$filters->from, $filters->to])->pluck('amount')->all()),
                'recovered' => (string) $until,
                'balance' => (string) $written->minus($until),
            ];
        })->all();
        $amounts = ['written_off', 'written_off_in_period', 'recovered_in_period', 'recovered', 'balance'];

        return [['loan_no', 'member_no', 'member_name', 'centre', 'group', 'written_off_on', 'reason', ...$amounts], $rows, $amounts];
    }

    /** Why members and loans were turned down, each record with its own reason. */
    private function rejections(ReportFilters $filters): array
    {
        $select = ['m.member_no', 'm.name_ta as member_name', 'c.code as centre', 'g.code as group', 'e.occurred_at', 'e.reason', 'u.name as rejected_by'];
        $finish = fn (Builder $q) => $q->leftJoin('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.event', ['rejected', 'auto_rejected'])
            ->whereBetween('e.occurred_at', $filters->instants())->select($select);

        $members = $finish($filters->apply(DB::table('member_events as e')->join('members as m', 'm.id', '=', 'e.member_id')
            ->join('member_groups as g', 'g.id', '=', 'm.member_group_id')->join('centres as c', 'c.id', '=', 'g.centre_id')))
            ->selectRaw("'member' as type, m.member_no as number")->get();
        $loans = $finish($this->loans($filters)->join('loan_events as e', 'e.loan_id', '=', 'l.id'))
            ->selectRaw("'loan' as type, l.loan_no as number")->get();

        $columns = ['type', 'number', 'member_no', 'member_name', 'centre', 'group', 'rejected_on', 'rejected_by', 'reason'];
        $rows = $members->concat($loans)->sortBy('occurred_at')->map(fn (object $row) => [
            'type' => $row->type, 'number' => $row->number, 'member_no' => $row->member_no, 'member_name' => $row->member_name,
            'centre' => $row->centre, 'group' => $row->group,
            'rejected_on' => Carbon::parse($row->occurred_at, 'UTC')->timezone('Asia/Kolkata')->toDateString(),
            'rejected_by' => $row->rejected_by ?? 'System', 'reason' => (string) $row->reason,
        ])->values()->all();

        return [$columns, $rows, []];
    }

    /** Each group's members as they are now. Dates do not narrow it. */
    private function memberGroups(ReportFilters $filters): array
    {
        $rows = $filters->apply(DB::table('member_groups as g')->join('centres as c', 'c.id', '=', 'g.centre_id'))
            ->leftJoin('member_group_categories as k', 'k.id', '=', 'g.category_id')
            ->join('members as m', fn ($j) => $j->on('m.member_group_id', '=', 'g.id')->whereNull('m.deleted_at')->whereNotIn('m.status', Member::GONE))
            ->leftJoin('memberships as l', fn ($j) => $j->on('l.member_id', '=', 'm.id')->on('l.member_group_id', '=', 'g.id')
                ->whereNull('l.to_date')->whereIn('l.role', ['leader', 'vice_leader']))
            ->orderBy('k.name')->orderBy('g.code')->orderBy('m.member_no')
            ->get(['k.name as category', 'g.id as group_id', 'g.code as group', 'g.name as group_name', 'c.code as centre',
                'm.member_no', 'm.name_ta as member_name', 'l.role as leadership', 'm.status']);
        $counts = $rows->countBy('group_id');

        $columns = ['category', 'group', 'group_name', 'centre', 'group_members', 'member_no', 'member_name', 'leadership', 'status'];

        return [$columns, $rows->map(fn (object $row) => [
            'category' => (string) $row->category, 'group' => $row->group, 'group_name' => (string) $row->group_name, 'centre' => $row->centre,
            'group_members' => (string) $counts[$row->group_id], 'member_no' => (string) $row->member_no,
            'member_name' => (string) $row->member_name, 'leadership' => (string) $row->leadership, 'status' => (string) $row->status,
        ])->all(), []];
    }

    /** Every group spell and leader term that touches the period. */
    private function memberships(ReportFilters $filters): array
    {
        $rows = $this->spells($filters)
            ->where('s.from_date', '<=', $filters->to)
            ->where(fn (Builder $q) => $q->whereNull('s.to_date')->orWhere('s.to_date', '>=', $filters->from))
            ->orderBy('m.member_no')->orderBy('s.from_date')->orderBy('s.id')
            ->get(['m.member_no', 'm.name_ta as member_name', 'g.code as group', 'c.code as centre', 's.role', 's.from_date', 's.to_date', 's.reason', 'u.name as changed_by']);

        return [
            ['member_no', 'member_name', 'group', 'centre', 'role', 'from_date', 'to_date', 'reason', 'changed_by'],
            $rows->map(fn (object $row) => array_map('strval', (array) $row))->all(), [],
        ];
    }

    /** Moves from one group to another in the period. The filters narrow by the group moved to. */
    private function transfers(ReportFilters $filters): array
    {
        $rows = $this->spells($filters)->where('s.role', 'member')->whereBetween('s.from_date', [$filters->from, $filters->to])
            ->join('memberships as o', fn ($j) => $j->on('o.id', '=', DB::raw(
                "(select max(e.id) from memberships e where e.member_id = s.member_id and e.role = 'member' and e.id < s.id)",
            )))
            ->join('member_groups as f', 'f.id', '=', 'o.member_group_id')
            ->whereColumn('o.member_group_id', '!=', 's.member_group_id')
            ->orderBy('s.from_date')->orderBy('s.id')
            ->get(['s.from_date as date', 'm.member_no', 'm.name_ta as member_name', 'f.code as from_group', 'g.code as to_group', 's.reason', 'u.name as changed_by']);

        return [
            ['date', 'member_no', 'member_name', 'from_group', 'to_group', 'reason', 'changed_by'],
            $rows->map(fn (object $row) => array_map('strval', (array) $row))->all(), [],
        ];
    }

    private function spells(ReportFilters $filters): Builder
    {
        return $filters->apply(DB::table('memberships as s')->join('members as m', 'm.id', '=', 's.member_id')
            ->join('member_groups as g', 'g.id', '=', 's.member_group_id')->join('centres as c', 'c.id', '=', 'g.centre_id'))
            ->leftJoin('users as u', 'u.id', '=', 's.changed_by')->whereNull('m.deleted_at');
    }

    /** Loans as l with their member m, group g and centre c, narrowed by the filters. */
    private function loans(ReportFilters $filters): Builder
    {
        return $filters->apply(DB::table('loans as l')->join('members as m', 'm.id', '=', 'l.member_id')
            ->join('member_groups as g', 'g.id', '=', 'l.member_group_id')->join('centres as c', 'c.id', '=', 'g.centre_id'));
    }

    /** The payment ledger as p, with o as the payment a reversal undoes. */
    private function ledger(ReportFilters $filters): Builder
    {
        return $this->loans($filters)->join('loan_payments as p', 'p.loan_id', '=', 'l.id')
            ->leftJoin('loan_payments as o', 'o.id', '=', 'p.reversal_of_id');
    }

    /**
     * The instalments of the loans running at the end of the "to" date, with what was still unpaid then.
     *
     * @return Collection<int, object>
     */
    private function openInstalments(ReportFilters $filters): Collection
    {
        // Paid out by that day, and not closed or written off by then (a reversal reopens a closed loan).
        $query = $this->loans($filters)
            ->whereExists(fn (Builder $e) => $e->from('loan_events as d')->whereColumn('d.loan_id', 'l.id')->where('d.event', 'disbursed')->where('d.effective_on', '<=', $filters->to))
            ->whereRaw("COALESCE((SELECT x.event FROM loan_events x WHERE x.loan_id = l.id AND x.event IN ('closed', 'written_off', 'reversed') AND x.occurred_at <= ? ORDER BY x.id DESC LIMIT 1), 'reversed') = 'reversed'", [$filters->instants()[1]]);

        $paid = DB::table('loan_payment_allocations as a')->join('loan_payments as p', 'p.id', '=', 'a.loan_payment_id')
            ->where('p.collected_on', '<=', $filters->to)->groupBy('a.loan_installment_id')
            ->selectRaw('a.loan_installment_id, SUM(a.principal) as principal, SUM(a.interest) as interest, SUM(a.fee) as fee');

        return $query->join('loan_installments as i', 'i.loan_id', '=', 'l.id')
            ->leftJoinSub($paid, 's', 's.loan_installment_id', '=', 'i.id')
            ->get([
                'l.id as loan_id', 'l.loan_no', 'm.member_no', 'm.name_ta as member_name', 'c.code as centre', 'g.code as group', 'g.id as group_id', 'i.due_date',
                DB::raw('i.principal_due - COALESCE(s.principal, 0) as principal'),
                DB::raw('i.interest_due - COALESCE(s.interest, 0) as interest'),
                DB::raw('i.fee_due - COALESCE(s.fee, 0) as fee'),
            ])->each(function (object $row) {
                foreach (self::PARTS as $part) {
                    $row->{$part} = BigDecimal::of($this->money($row->{$part}));
                }
                $row->total = $row->principal->plus($row->interest)->plus($row->fee);
            });
    }

    private function money(mixed $value): string
    {
        return (string) PaymentService::money($value);
    }

    /** @param  array<int, mixed>  $values  counts stay whole numbers, money keeps its two places */
    private function sum(array $values): BigDecimal
    {
        $sum = array_reduce($values, fn (BigDecimal $sum, mixed $v) => $sum->plus(is_int($v) ? $v : (string) $v), BigDecimal::zero());

        return $sum->toScale(is_int(reset($values)) ? 0 : 2); // adding zeros alone would drop the places
    }
}
