<?php

namespace App\Services;

use App\Services\Settings\SettingResolver;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Business numbers, one sequence per kind, branch and year. A number is never handed out twice. */
class NumberGenerator
{
    public function __construct(private SettingResolver $settings) {}

    /** Call inside the transaction that stores the record, so a failed save gives the number back. */
    public function next(string $type, int $branchId, ?CarbonInterface $at = null): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Numbers are only taken inside a transaction.');
        }
        $at = ($at ?? now())->copy()->setTimezone('Asia/Kolkata');
        $key = ['key' => $type, 'branch_id' => $branchId, 'year' => $at->year];

        // One statement takes the row's exclusive lock. Insert-ignore followed by a locking read deadlocks.
        DB::table('number_sequences')->upsert([$key + ['last_value' => 1]], ['key', 'branch_id', 'year'], ['last_value' => DB::raw('`last_value` + 1')]);
        $value = (int) DB::table('number_sequences')->where($key)->lockForUpdate()->value('last_value');

        $number = strtr($this->settings->get("numbering.{$type}", ['branch_id' => $branchId]), [
            '{BRANCHCODE}' => (string) DB::table('branches')->where('id', $branchId)->value('code'),
            '{YYYY}' => $at->format('Y'),
            '{YY}' => $at->format('y'),
        ]);

        return preg_replace_callback('/\{SEQ(\d)\}/', fn (array $m) => str_pad((string) $value, (int) $m[1], '0', STR_PAD_LEFT), $number);
    }

    /** The number of one member's loan inside a group loan. */
    public function member(string $groupLoanNo, int $seat): string
    {
        return strtr($this->settings->get('numbering.group_loan_member'), [
            '{GROUPLOANNO}' => $groupLoanNo, '{NN}' => str_pad((string) $seat, 2, '0', STR_PAD_LEFT),
        ]);
    }
}
