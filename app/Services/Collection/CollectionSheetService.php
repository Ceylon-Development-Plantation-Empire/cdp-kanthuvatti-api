<?php

namespace App\Services\Collection;

use App\Exceptions\BusinessException;
use App\Models\Centre;
use App\Models\CollectionSheet;
use App\Models\Loan;
use App\Models\Member;
use App\Models\User;
use App\Services\NumberGenerator;
use App\Services\Settings\SettingResolver;
use App\Services\WorkingDays;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Build, enter and verify one centre's collection of one day. Instalments move only at verification. */
class CollectionSheetService
{
    public function __construct(
        private NumberGenerator $numbers,
        private PaymentService $payments,
        private RepaymentRecordService $records,
        private WorkingDays $workingDays,
        private SettingResolver $settings,
    ) {}

    /** Opens the sheet of that centre and day, building the lines from what is due. */
    public function open(Centre $centre, Carbon $date): CollectionSheet
    {
        if ($date->isAfter(today())) {
            throw new BusinessException('A collection sheet cannot be opened for a future date.', 422);
        }

        return DB::transaction(function () use ($centre, $date) {
            // Two people opening the same day wait for each other here.
            Centre::whereKey($centre->id)->lockForUpdate()->first();
            $sheet = CollectionSheet::where('centre_id', $centre->id)->whereDate('collection_date', $date)->lockForUpdate()->first();
            if ($sheet && $sheet->status !== 'draft') {
                return $sheet;
            }
            $sheet ??= CollectionSheet::create([
                'sheet_no' => $this->numbers->next('collection_sheet', (int) $centre->branch_id),
                'branch_id' => $centre->branch_id, 'centre_id' => $centre->id,
                'collection_date' => $date->toDateString(), 'status' => 'draft',
                'collected_by' => $centre->field_officer_user_id,
            ]);
            $this->build($sheet);

            return $sheet;
        });
    }

    private function build(CollectionSheet $sheet): void
    {
        $sheet->lines()->delete();
        foreach ($this->due($sheet->centre_id, $sheet->collection_date) as $line) {
            $sheet->lines()->create($line);
        }
    }

    /** Every unpaid instalment of the centre's running loans that has fallen due by that day. */
    public function due(int $centreId, Carbon $date): array
    {
        $day = $date->toDateString();
        $loans = Loan::where('centre_id', $centreId)->where('status', 'disbursed')->whereDate('disbursed_on', '<=', $day)
            ->with(['installments' => fn ($q) => $q->where('status', '!=', 'paid')->whereDate('due_date', '<=', $day)])->get();

        $lines = [];
        foreach ($loans as $loan) {
            foreach ($loan->installments as $row) {
                $lines[] = [
                    'loan_id' => $loan->id, 'member_id' => $loan->member_id, 'group_id' => $loan->group_id,
                    'installment_no' => $row->installment_no, 'expected_amount' => (string) $this->payments->outstanding($row),
                ];
            }
        }

        return $lines;
    }

    /**
     * @param  array{idempotency_key:string, cash_collected:string, collected_by?:?int, remarks?:?string, backdate_reason?:?string,
     *     lines: list<array{line_id:int, received:string, covers?: list<array{member_id:int, amount:string}>}>}  $data
     */
    public function submit(CollectionSheet $sheet, array $data, User $user): CollectionSheet
    {
        return DB::transaction(function () use ($sheet, $data, $user) {
            $sheet = CollectionSheet::lockForUpdate()->findOrFail($sheet->id);
            // The same submit sent twice returns the first result.
            if ($sheet->idempotency_key === $data['idempotency_key']) {
                return $sheet;
            }
            if ($sheet->status !== 'draft') {
                throw new BusinessException('This sheet has already been submitted.');
            }
            $this->assertInWindow($sheet, $user, $data['backdate_reason'] ?? null);

            $lines = $sheet->lines()->get()->keyBy('id');
            $groups = Member::whereIn('group_id', $lines->pluck('group_id')->filter()->unique())->get(['id', 'group_id'])->pluck('group_id', 'id');
            $entries = collect($data['lines'])->keyBy('line_id');
            if ($entries->keys()->diff($lines->keys())->isNotEmpty() || $entries->count() !== count($data['lines'])) {
                throw new BusinessException('A line does not belong to this sheet or appears twice.', 422);
            }

            $cash = PaymentService::money(0);
            foreach ($lines as $line) {
                $entry = $entries->get($line->id, ['received' => '0', 'covers' => []]);
                $expected = PaymentService::money($line->getRawOriginal('expected_amount'));
                $own = PaymentService::money($entry['received']);
                $covered = PaymentService::money(0);
                $line->covers()->delete();

                foreach ($entry['covers'] ?? [] as $cover) {
                    $payer = (int) $cover['member_id'];
                    if ($payer === (int) $line->member_id || ! $line->group_id || (int) $groups->get($payer) !== (int) $line->group_id) {
                        throw new BusinessException('Only another member of the same group can cover a short payment.', 422);
                    }
                    $amount = PaymentService::money($cover['amount']);
                    $covered = $covered->plus($amount);
                    $line->covers()->create(['payer_member_id' => $payer, 'amount' => (string) $amount]);
                }

                $total = $own->plus($covered);
                if ($total->isGreaterThan($expected)) {
                    throw new BusinessException(__('Only :amount is still owed on this loan.', ['amount' => (string) $expected]), 422);
                }
                $cash = $cash->plus($total);
                $line->update([
                    'received_from_self' => (string) $own,
                    'covered_by_group' => (string) $covered,
                    'status' => $this->status($expected, $own, $total),
                ]);
            }

            if (! $cash->isEqualTo(PaymentService::money($data['cash_collected']))) {
                throw new BusinessException(__('The lines add up to :lines but the cash collected is :cash.', ['lines' => (string) $cash, 'cash' => (string) PaymentService::money($data['cash_collected'])]), 422);
            }

            $sheet->update([
                'status' => 'submitted',
                'collected_by' => $data['collected_by'] ?? $sheet->collected_by ?? $user->id,
                'entered_by' => $user->id,
                'entered_at' => now(),
                'remarks' => $data['remarks'] ?? null,
                'backdate_reason' => $data['backdate_reason'] ?? null,
                'idempotency_key' => $data['idempotency_key'],
            ]);

            return $sheet;
        });
    }

    private function status(BigDecimal $expected, BigDecimal $own, BigDecimal $total): string
    {
        return match (true) {
            $own->isEqualTo($expected) => 'PAID',
            $total->isEqualTo($expected) => 'COVERED_BY_GROUP',
            $total->isZero() => 'UNPAID',
            default => 'PARTIAL',
        };
    }

    /** Entry after the window of working days needs permission and a written reason. */
    private function assertInWindow(CollectionSheet $sheet, User $user, ?string $reason): void
    {
        $window = $this->settings->get('collection.entry_window_working_days', ['branch_id' => $sheet->branch_id]);
        if ($this->workingDays->between($sheet->collection_date, today(), (int) $sheet->branch_id) <= $window) {
            return;
        }
        if (! $user->can('collections.backdate')) {
            throw new BusinessException(__('The entry window of :days working days has passed.', ['days' => $window]), 403);
        }
        if (! $reason) {
            throw new BusinessException('Write the reason for the late entry.', 422);
        }
    }

    /** A submitted sheet goes back to be entered again. A verified one is only corrected by reversals. */
    public function sendBack(CollectionSheet $sheet, string $reason): CollectionSheet
    {
        return DB::transaction(function () use ($sheet, $reason) {
            $sheet = CollectionSheet::lockForUpdate()->findOrFail($sheet->id);
            if ($sheet->status !== 'submitted') {
                throw new BusinessException('Only a submitted sheet can be sent back.');
            }
            $sheet->update(['status' => 'draft', 'idempotency_key' => null, 'remarks' => $reason]);
            $this->build($sheet);

            return $sheet;
        });
    }

    public function verify(CollectionSheet $sheet, User $user): CollectionSheet
    {
        return DB::transaction(function () use ($sheet, $user) {
            $sheet = CollectionSheet::lockForUpdate()->findOrFail($sheet->id);
            if ($sheet->status !== 'submitted') {
                throw new BusinessException('Only a submitted sheet can be verified.');
            }
            if ((int) $sheet->entered_by === $user->id) {
                throw new BusinessException('Someone other than the person who entered the sheet must verify it.', 403);
            }

            $members = [];
            foreach ($sheet->lines()->with('covers')->get()->groupBy('loan_id') as $loanId => $lines) {
                $loan = Loan::lockForUpdate()->findOrFail($loanId);
                foreach ($lines as $line) {
                    $parts = collect([['repayment', $line->member_id, $line->getRawOriginal('received_from_self'), 'self']])
                        ->concat($line->covers->map(fn ($c) => ['group_cover', $c->payer_member_id, $c->getRawOriginal('amount'), "cover{$c->id}"]));
                    foreach ($parts as [$type, $payer, $value, $part]) {
                        $amount = PaymentService::money($value);
                        if ($amount->isZero()) {
                            continue;
                        }
                        $this->payments->record($loan, $amount, [
                            'payment_type' => $type, 'payer_member_id' => $payer, 'collection_sheet_line_id' => $line->id,
                            'collected_on' => $sheet->collection_date->toDateString(), 'collected_by' => $sheet->collected_by,
                            'entered_by' => $sheet->entered_by,
                            'idempotency_key' => "sheet:{$sheet->id}:{$line->id}:{$part}",
                        ], (int) $line->installment_no);
                        $members[] = $payer;
                    }
                    $members[] = $line->member_id;
                }
                $this->payments->closeIfRepaid($loan, $sheet->collection_date->toDateString(), $user->id);
            }
            $sheet->update(['status' => 'verified', 'verified_by' => $user->id, 'verified_at' => now()]);
            $this->records->refresh($members);

            return $sheet;
        });
    }
}
