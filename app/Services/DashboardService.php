<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Centre;
use App\Models\Group;
use App\Models\Loan;
use App\Models\User;
use App\Services\Collection\PaymentService;
use App\Services\Settings\SettingResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One block per widget. A widget the user has no permission for is left out, and every figure is
 * limited to the branches (or the one centre) asked for.
 */
class DashboardService
{
    /** @var list<int> */
    private array $branches = [];

    private ?int $centreId = null;

    public function __construct(
        private SettingResolver $settings,
        private WorkingDays $workingDays,
        private LoanTimeline $timeline,
        private EscalationService $escalations,
    ) {}

    /** @param  list<int>  $branches */
    public function build(User $user, array $branches, ?int $centreId = null): array
    {
        [$this->branches, $this->centreId] = [$branches, $centreId];
        $widgets = [];
        $wholeBranch = $centreId === null;

        if ($user->can('collections.view')) {
            $widgets['collection_week'] = $this->week($this->weekStart());
            $widgets['sheets'] = $this->sheets();
            $widgets['not_paid_this_week'] = $this->notPaid();
            $widgets['collection_trend'] = $this->trend();
            if ($wholeBranch && count($branches) > 1) {
                $widgets['branch_comparison'] = $this->comparison();
            }
        }
        if ($user->can('loans.view')) {
            $widgets['pipeline'] = $this->pipeline();
            $widgets['loans'] = $this->loanFigures();
            $widgets['signed_copies'] = $this->signedCopies();
        }
        if ($user->can('members.view')) {
            $widgets['members'] = $this->members();
            $widgets['repayment_flags'] = $this->flags();
        }
        if ($wholeBranch) {
            $widgets += $this->administration($user);
        }

        return $widgets;
    }

    private function weekStart(): Carbon
    {
        $days = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

        return today()->startOfWeek(array_search($this->settings->get('dashboard.week_starts_on'), $days, true));
    }

    private function loans(): Builder
    {
        return DB::table('loans as l')->whereIn('l.branch_id', $this->branches)
            ->when($this->centreId, fn ($q) => $q->where('l.centre_id', $this->centreId));
    }

    private function installments(Carbon $from, Carbon $to): Builder
    {
        return $this->loans()->join('loan_installments as i', 'i.loan_id', '=', 'l.id')
            ->whereIn('l.status', ['disbursed', 'closed'])
            ->whereDate('i.due_date', '>=', $from)->whereDate('i.due_date', '<=', $to);
    }

    /** What was collected against the instalments of a period, per row and per who paid. */
    private function paid(Carbon $from, Carbon $to): Builder
    {
        return $this->installments($from, $to)
            ->join('loan_payment_allocations as a', 'a.installment_id', '=', 'i.id')
            ->join('loan_payments as p', 'p.id', '=', 'a.payment_id')
            // A reversal counts against whatever it reverses.
            ->leftJoin('loan_payments as o', 'o.id', '=', 'p.reversal_of_id')
            ->selectRaw("coalesce(o.payment_type, p.payment_type) = 'group_cover' as covered")
            ->selectRaw('SUM(a.fee_amount + a.interest_amount + a.principal_amount) as amount')
            ->groupBy('covered');
    }

    private function week(Carbon $start): array
    {
        $end = $start->copy()->addDays(6);
        $key = fn ($row) => "{$row->centre_id}:{$row->group_id}";
        $expected = $this->installments($start, $end)->leftJoin('centres as c', 'c.id', '=', 'l.centre_id')->leftJoin('groups as g', 'g.id', '=', 'l.group_id')
            ->groupBy('l.centre_id', 'l.group_id', 'c.name', 'g.code')
            ->selectRaw('l.centre_id, l.group_id, c.name as centre, g.code as group_code, SUM(i.total_due) as expected')
            ->orderBy('c.name')->orderBy('g.code')->get();
        $paid = $this->paid($start, $end)->addSelect('l.centre_id', 'l.group_id')->groupBy('l.centre_id', 'l.group_id')->get()->groupBy($key);

        $groups = $expected->map(function ($row) use ($paid, $key) {
            $rows = $paid->get($key($row), collect());

            return ['centre_id' => $row->centre_id, 'centre' => $row->centre, 'group_id' => $row->group_id, 'group' => $row->group_code]
                + $this->split($row->expected, $rows);
        });

        return [
            'from' => $start->toDateString(), 'to' => $end->toDateString(),
            'total' => $this->sum($groups),
            'centres' => $groups->groupBy('centre_id')->map(fn ($rows) => ['centre_id' => $rows->first()['centre_id'], 'centre' => $rows->first()['centre']] + $this->sum($rows))->values()->all(),
            'groups' => $groups->values()->all(),
        ];
    }

    private function split(mixed $expected, iterable $paid): array
    {
        $amounts = [0 => PaymentService::money(0), 1 => PaymentService::money(0)];
        foreach ($paid as $row) {
            $amounts[(int) $row->covered] = PaymentService::money($row->amount);
        }
        $expected = PaymentService::money($expected);

        return [
            'expected' => (string) $expected, 'received' => (string) $amounts[0], 'covered' => (string) $amounts[1],
            'unpaid' => (string) $expected->minus($amounts[0])->minus($amounts[1]),
        ];
    }

    private function sum(iterable $rows): array
    {
        $total = [];
        foreach (['expected', 'received', 'covered', 'unpaid'] as $key) {
            $total[$key] = (string) collect($rows)->reduce(fn ($sum, $row) => $sum->plus($row[$key]), PaymentService::money(0));
        }

        return $total;
    }

    private function totals(Carbon $start): array
    {
        $end = $start->copy()->addDays(6);

        return $this->split($this->installments($start, $end)->sum('i.total_due'), $this->paid($start, $end)->get());
    }

    private function trend(): array
    {
        $weeks = (int) $this->settings->get('dashboard.trend_weeks');
        $first = $this->weekStart()->subWeeks($weeks - 1);

        return array_map(fn (int $i) => ['week_from' => $first->copy()->addWeeks($i)->toDateString()] + $this->totals($first->copy()->addWeeks($i)), range(0, $weeks - 1));
    }

    private function comparison(): array
    {
        $all = $this->branches;
        $names = DB::table('branches')->whereIn('id', $all)->orderBy('name')->pluck('name', 'id');
        $rows = [];
        foreach ($names as $id => $name) {
            $this->branches = [$id];
            $rows[] = ['branch_id' => $id, 'branch' => $name] + $this->totals($this->weekStart()) + [
                'active_loans' => $this->loans()->where('l.status', 'disbursed')->count(),
            ];
        }
        $this->branches = $all;

        return $rows;
    }

    private function sheets(): array
    {
        $centres = Centre::withoutGlobalScope('branch_scope')->whereIn('branch_id', $this->branches)
            ->when($this->centreId, fn ($q) => $q->whereKey($this->centreId))->pluck('id')->flip();

        $notEntered = collect($this->escalations->notEntered())
            ->filter(fn (array $r) => $centres->has((int) explode(':', $r['key'])[1]))
            ->map(fn (array $r) => [
                'centre_id' => (int) explode(':', $r['key'])[1], 'due_on' => $r['since']->toDateString(),
                // Negative once the entry window has passed.
                'working_days_left' => $r['days_allowed'] - $this->workingDays->between($r['since'], today(), $r['branch_id']),
            ])->sortBy('working_days_left')->values()->all();

        return [
            'not_entered' => $notEntered,
            'not_verified' => DB::table('collection_sheets')->whereIn('centre_id', $centres->keys())->where('status', 'submitted')
                ->orderBy('collection_date')->get(['id', 'sheet_no', 'centre_id', 'collection_date', 'entered_at'])->all(),
        ];
    }

    private function notPaid(): array
    {
        return $this->installments($this->weekStart(), today())->join('members as m', 'm.id', '=', 'l.member_id')
            ->leftJoin('loan_payment_allocations as a', 'a.installment_id', '=', 'i.id')
            ->leftJoin('loan_payments as p', 'p.id', '=', 'a.payment_id')
            ->leftJoin('loan_payments as o', 'o.id', '=', 'p.reversal_of_id')
            ->groupBy('i.id', 'm.id', 'm.member_no', 'm.name_ta', 'm.name_en', 'l.loan_no', 'l.centre_id', 'i.due_date', 'i.total_due')
            ->selectRaw('m.id as member_id, m.member_no, m.name_ta, m.name_en, l.loan_no, l.centre_id, i.due_date, i.total_due as due')
            ->selectRaw("coalesce(SUM(case when coalesce(o.payment_type, p.payment_type) = 'group_cover' then 0 else a.fee_amount + a.interest_amount + a.principal_amount end), 0) as own")
            ->selectRaw("coalesce(SUM(case when coalesce(o.payment_type, p.payment_type) = 'group_cover' then a.fee_amount + a.interest_amount + a.principal_amount end), 0) as covered")
            ->havingRaw('own < due')->orderBy('m.member_no')->get()->all();
    }

    private function pipeline(): array
    {
        $byStatus = $this->loans()->groupBy('l.status')->selectRaw('l.status, COUNT(*) as count, SUM(l.principal) as amount')->get();

        $waiting = Loan::withoutGlobalScope('branch_scope')->whereIn('branch_id', $this->branches)->where('status', 'in_approval')
            ->when($this->centreId, fn ($q) => $q->where('centre_id', $this->centreId))->get()
            ->map(fn (Loan $loan) => ($w = $this->timeline->waiting($loan)) ? $w + ['amount' => $loan->principal] : null)->filter()
            ->groupBy('level_no')->sortKeys()->map(fn ($rows) => [
                'level_no' => $rows->first()['level_no'], 'level' => $rows->first()['level'], 'count' => $rows->count(),
                'amount' => (string) $rows->reduce(fn ($sum, $r) => $sum->plus((string) $r['amount']), PaymentService::money(0)),
                'longest_days' => $rows->max('days'), 'target_days' => $rows->first()['target_days'], 'over_target' => $rows->where('over_target', true)->count(),
            ])->values()->all();

        return ['by_status' => $byStatus->all(), 'waiting_by_level' => $waiting];
    }

    private function loanFigures(): array
    {
        $given = fn (Carbon $since) => (array) $this->loans()->whereDate('l.disbursed_on', '>=', $since)->whereDate('l.disbursed_on', '<=', today())
            ->selectRaw('COUNT(*) as count, coalesce(SUM(l.principal), 0) as amount')->first();
        $running = fn () => $this->loans()->where('l.status', 'disbursed');
        $outstanding = $running()->join('loan_installments as i', 'i.loan_id', '=', 'l.id')
            ->selectRaw('coalesce(SUM(i.principal_due - i.principal_paid), 0) as principal')
            ->selectRaw('coalesce(SUM(i.total_due - i.principal_paid - i.interest_paid - i.fee_paid), 0) as total')->first();
        $weeks = (int) $this->settings->get('dashboard.maturity_weeks');
        $columns = ['l.id', 'l.loan_no', 'l.member_id', 'l.principal', 'l.maturity_on'];

        return [
            'disbursed_this_month' => $given(today()->startOfMonth()),
            'disbursed_this_year' => $given(today()->startOfYear()),
            'active' => $running()->count(),
            'outstanding_principal' => (string) PaymentService::money($outstanding->principal),
            'outstanding_total' => (string) PaymentService::money($outstanding->total),
            'maturing_soon' => $running()->whereDate('l.maturity_on', '>=', today())->whereDate('l.maturity_on', '<=', today()->addWeeks($weeks))->orderBy('l.maturity_on')->get($columns)->all(),
            'past_last_instalment' => $running()->whereDate('l.maturity_on', '<', today())->orderBy('l.maturity_on')->get($columns)->all(),
            'closed_this_month' => $this->loans()->where('l.status', 'closed')->whereDate('l.closed_on', '>=', today()->startOfMonth())->count(),
        ];
    }

    private function signedCopies(): array
    {
        // Only the latest form of each application still being filled in matters.
        $latest = DB::table('generated_documents as d')->join('loans as l', 'l.id', '=', 'd.documentable_id')
            ->where('d.documentable_type', Loan::class)->where('l.status', 'draft')->whereIn('l.branch_id', $this->branches)
            ->when($this->centreId, fn ($q) => $q->where('l.centre_id', $this->centreId))
            ->groupBy('d.documentable_id')->selectRaw('MAX(d.id) as id')->pluck('id');
        $counts = DB::table('generated_documents')->whereIn('id', $latest)->groupBy('signed_status')->selectRaw('signed_status, COUNT(*) as count')->pluck('count', 'signed_status');

        return [
            'printed_not_signed' => (int) ($counts['awaiting'] ?? 0),
            'awaiting_verification' => (int) ($counts['uploaded'] ?? 0),
            'rejected_upload_again' => (int) ($counts['rejected'] ?? 0),
        ];
    }

    private function members(): array
    {
        $members = fn () => DB::table('members as m')->join('groups as g', 'g.id', '=', 'm.group_id')->whereNull('m.deleted_at')
            ->whereIn('m.branch_id', $this->branches)->when($this->centreId, fn ($q) => $q->where('g.centre_id', $this->centreId));
        $groups = fn () => DB::table('groups as g')->whereIn('g.branch_id', $this->branches)->when($this->centreId, fn ($q) => $q->where('g.centre_id', $this->centreId));
        $since = today()->subDays((int) $this->settings->get('dashboard.leader_change_days'));

        return [
            'total' => $members()->count(),
            'active' => $members()->where('m.status', 'ACTIVE')->count(),
            'new_this_month' => $members()->where('m.created_at', '>=', today()->startOfMonth())->count(),
            'groups' => $groups()->count(),
            'centres' => $this->centreId ? 1 : DB::table('centres')->whereIn('branch_id', $this->branches)->count(),
            // A first leader is not a change: the group needs an earlier term that ended.
            'leader_changed' => $groups()->join('leadership_terms as t', 't.leadable_id', '=', 'g.id')
                ->where('t.leadable_type', Group::class)->where('t.role', 'leader')->whereDate('t.effective_from', '>=', $since)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('leadership_terms as old')->whereColumn('old.leadable_id', 't.leadable_id')
                    ->whereColumn('old.leadable_type', 't.leadable_type')->whereColumn('old.role', 't.role')->whereColumn('old.id', '<', 't.id'))
                ->get(['g.id as group_id', 'g.code', 't.effective_from'])->all(),
        ];
    }

    /** Members the group has had to cover repeatedly. */
    private function flags(): array
    {
        $counts = DB::table('member_repayment_records as r')->join('members as m', 'm.id', '=', 'r.member_id')->join('groups as g', 'g.id', '=', 'm.group_id')
            ->whereNull('m.deleted_at')->whereIn('m.branch_id', $this->branches)->when($this->centreId, fn ($q) => $q->where('g.centre_id', $this->centreId))
            ->groupBy('r.status')->selectRaw('r.status, COUNT(*) as count')->pluck('count', 'status');

        return ['watch' => (int) ($counts['WATCH'] ?? 0), 'high_risk' => (int) ($counts['HIGH_RISK'] ?? 0)];
    }

    private function administration(User $user): array
    {
        $since = now()->subDays((int) $this->settings->get('dashboard.security_days'));
        $widgets = [];

        if ($user->can('Activity Log Index')) {
            $logs = fn (array $actions) => ActivityLog::whereIn('action', $actions)->where('created_at', '>=', $since);
            $widgets['security'] = [
                'failed_logins' => $logs(['LOGIN_FAILED'])->count(),
                'accounts_locked' => $logs(['ACCOUNT_LOCKED'])->count(),
                'locked_now' => User::where('locked_until', '>', now())->count(),
                'sensitive_views' => $logs(['REVEAL_SENSITIVE', 'REVEAL_ID_NUMBER'])->latest('id')->limit(20)->get(['user_id', 'action', 'description', 'created_at'])->all(),
            ];
        }
        if ($user->can('settings.manage')) {
            $widgets['last_backup'] = ActivityLog::whereIn('action', ['BACKUP_SUCCESS', 'BACKUP_FAILED'])->latest('id')->first(['action', 'created_at']);
        }
        if ($user->can('data.import')) {
            $widgets['pending_imports'] = DB::table('import_batches')->where('status', 'validated')->count();
        }
        if ($user->can('notifications.configure')) {
            $widgets['notifications'] = [
                'pending_escalations' => $this->escalations->pending()->count(),
                'failed' => DB::table('notification_deliveries')->where('status', 'failed')->where('created_at', '>=', $since)->count(),
            ];
        }

        return $widgets;
    }
}
