<?php

namespace App\Services\Collection;

use App\Services\Settings\SettingResolver;
use Illuminate\Support\Facades\DB;

/**
 * "Who did not pay" memory of a member: facts from the payment rows, and a status from rules in settings.
 * Whether the member paid the group back is deliberately not tracked. Nothing here blocks anything.
 */
class RepaymentRecordService
{
    private const ORDER = ['GOOD' => 0, 'WATCH' => 1, 'HIGH_RISK' => 2];

    public function __construct(private SettingResolver $settings) {}

    /** @param  iterable<int>  $memberIds */
    public function refresh(iterable $memberIds): void
    {
        foreach (array_unique([...$memberIds]) as $memberId) {
            $this->compute((int) $memberId);
        }
    }

    /** The cached record plus manual remarks. The shown status is the worse of the rule and the latest flag. */
    public function for(int $memberId): array
    {
        $record = DB::table('member_repayment_records')->where('member_id', $memberId)->first() ?? $this->compute($memberId);
        $remarks = DB::table('member_remarks')->leftJoin('users', 'users.id', '=', 'member_remarks.created_by')
            ->where('member_id', $memberId)->orderByDesc('member_remarks.id')
            ->get(['member_remarks.id', 'flag', 'reason', 'member_remarks.created_at', 'users.name as by']);
        $flag = $remarks->firstWhere('flag', '!=', null)?->flag;

        return [
            ...(array) $record,
            'status' => $flag && self::ORDER[$flag] > self::ORDER[$record->status] ? $flag : $record->status,
            'computed_status' => $record->status,
            'remarks' => $remarks->all(),
        ];
    }

    private function compute(int $memberId): object
    {
        // A reversed payment and its reversal cancel each other out.
        $live = fn () => DB::table('loan_payments as p')
            ->join('loans as l', 'l.id', '=', 'p.loan_id')
            ->join('loan_payment_allocations as a', 'a.payment_id', '=', 'p.id')
            ->where('p.payment_type', '!=', 'reversal')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('loan_payments as r')->whereColumn('r.reversal_of_id', 'p.id'));
        $weeks = fn ($query) => (int) $query->distinct()->count('a.installment_id');

        $covered = $live()->where('l.member_id', $memberId)->where('p.payment_type', 'group_cover');
        $byLoan = (clone $covered)->groupBy('l.id', 'l.total_payable')
            ->selectRaw('l.id, l.total_payable, SUM(a.fee_amount + a.interest_amount + a.principal_amount) as covered')->get();
        $total = $byLoan->reduce(fn ($sum, $row) => $sum->plus(PaymentService::money($row->covered)), PaymentService::money(0));

        $loans = DB::table('loans')->where('member_id', $memberId)->whereIn('status', ['disbursed', 'closed', 'written_off'])->pluck('status');
        $values = [
            'loans_taken' => $loans->count(),
            'loans_closed' => $loans->filter(fn ($s) => $s === 'closed')->count(),
            'weeks_paid_self' => $weeks($live()->where('l.member_id', $memberId)->where('p.payment_type', 'repayment')),
            'weeks_covered' => $weeks(clone $covered),
            'amount_covered' => (string) $total,
            'last_covered_on' => (clone $covered)->max('p.collected_on'),
            'weeks_covered_for_others' => $weeks($live()->where('p.payer_member_id', $memberId)->where('l.member_id', '!=', $memberId)->where('p.payment_type', 'group_cover')),
            'computed_at' => now(),
        ];

        $share = (float) $this->settings->get('repayment_record.high_risk_covered_percent');
        $values['status'] = match (true) {
            $byLoan->contains(fn ($row) => PaymentService::money($row->covered)->multipliedBy(100)->isGreaterThan(PaymentService::money($row->total_payable)->multipliedBy((string) $share))) => 'HIGH_RISK',
            $values['weeks_covered'] >= $this->settings->get('repayment_record.watch_covered_weeks') => 'WATCH',
            default => 'GOOD',
        };
        DB::table('member_repayment_records')->updateOrInsert(['member_id' => $memberId], $values);

        return DB::table('member_repayment_records')->where('member_id', $memberId)->first();
    }
}
