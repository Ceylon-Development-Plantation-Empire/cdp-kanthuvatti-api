<?php

namespace App\Services\Reports;

use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One widget per permission: what the user may not see is not worked out at all. */
class DashboardService
{
    private const DAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    public function __construct(private readonly ReportService $reports) {}

    /** @param  array<string, mixed>  $input  the validated filters */
    public function build(User $user, array $input): array
    {
        $filters = ReportFilters::make($input);
        $widgets = [];

        foreach (ReportService::REPORTS as $name => $label) {
            if ($user->can("{$label} Report Index")) {
                $widgets[$name] = $this->reports->run($name, $filters)['totals'];
            }
        }
        if ($user->can('Collection Report Index')) {
            $widgets['collection_week'] = $this->week($input, $filters);
        }
        if ($user->can('Loan Index')) {
            $widgets['loans_by_status'] = $this->scoped('loans as l', $filters)
                ->groupBy('l.status')->selectRaw('l.status, COUNT(*) as count, SUM(l.principal) as amount')->get()->all();
        }
        if ($user->can('Member Index')) {
            $widgets['members_by_status'] = $this->scoped('members as l', $filters)->whereNull('l.deleted_at')
                ->groupBy('l.status')->selectRaw('l.status, COUNT(*) as count')->get()->all();
        }
        if ($user->can('Collection Index')) {
            // A sheet belongs to a centre, so there is nothing to show for one group.
            $widgets['sheets_by_status'] = $filters->groupId ? [] : $filters->apply(
                DB::table('collection_sheets as s')->join('centres as c', 'c.id', '=', 's.centre_id'),
            )->whereBetween('s.collection_date', [$filters->from, $filters->to])
                ->groupBy('s.status')->selectRaw('s.status, COUNT(*) as count')->get()->all();
        }
        if ($user->can('Document Index')) {
            $widgets['signed_copies'] = $this->scoped('loans as l', $filters)
                ->join('generated_documents as d', 'd.loan_id', '=', 'l.id')->whereIn('d.signed_status', ['awaiting', 'uploaded', 'rejected'])
                ->groupBy('d.signed_status')->selectRaw('d.signed_status, COUNT(*) as count')->get()->all();
        }

        return ['filters' => $filters->toArray(), 'widgets' => $widgets];
    }

    /** Due and received for the week of the "to" date, starting on the day of the setting. */
    private function week(array $input, ReportFilters $filters): array
    {
        $start = Carbon::parse($filters->to)->startOfWeek(array_search(Setting::get('dashboard.week_starts_on'), self::DAYS, true));
        $week = ['from' => $start->toDateString(), 'to' => $start->copy()->addDays(6)->toDateString()];

        return $week + $this->reports->run('collections', ReportFilters::make($week + $input))['totals'];
    }

    /** A table aliased l that has member_group_id, joined to its group and centre and narrowed. */
    private function scoped(string $table, ReportFilters $filters): Builder
    {
        return $filters->apply(DB::table($table)->join('member_groups as g', 'g.id', '=', 'l.member_group_id')
            ->join('centres as c', 'c.id', '=', 'g.centre_id'));
    }
}
