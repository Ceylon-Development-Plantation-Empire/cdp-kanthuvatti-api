<?php

namespace App\Services\Documents;

use App\Models\ApprovalLevel;
use App\Models\Centre;
use App\Models\CollectionSheet;
use App\Models\CustomField;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MemberGroup;
use App\Models\Territory;
use App\Services\Backdate;
use App\Services\CollectionSheetService;
use App\Services\CustomValues;
use App\Services\LoanCalculator;
use App\Services\PaymentService;
use App\Support\AmountInWords;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use NumberFormatter;

/**
 * What a layout's sources are filled with. Identity and bank numbers only ever appear masked.
 *
 * Every method returns values (source => text), rows (for tables), approvers (box names), photos (slot =>
 * file path or null) and the branch the document belongs to.
 */
class DocumentData
{
    public function __construct(
        private readonly CustomValues $custom,
        private readonly CollectionSheetService $sheets,
    ) {}

    public function for(Loan|Member|CollectionSheet $owner, string $locale): array
    {
        return match (true) {
            $owner instanceof Loan => $this->loan($owner, $locale),
            $owner instanceof Member => $this->member($owner, $locale),
            default => $this->sheet($owner, $locale),
        };
    }

    /** Made-up values for previews, so no real person is on a draft. */
    public function sample(string $locale): array
    {
        $values = [];
        foreach (Catalog::sources() as $source => $label) {
            $values[$source] = '['.$label[$locale].']';
        }
        $rows = [];
        foreach (Catalog::ROWS as $kind => $columns) {
            for ($i = 1; $i <= config('documents.sample_rows'); $i++) {
                $rows[$kind][] = array_merge(array_map(fn () => $locale === 'ta' ? 'மாதிரி' : 'Sample', $columns), ['installment_no' => (string) $i]);
            }
        }

        return ['values' => $values, 'rows' => $rows, 'approvers' => $this->approvers(), 'photos' => [], 'branch_id' => null];
    }

    private function member(Member $member, string $locale): array
    {
        $member->loadMissing('memberGroup.centre.branch');
        $group = $member->memberGroup;
        $pick = fn (?string $ta, ?string $en) => (string) ($locale === 'ta' ? ($ta ?: $en) : ($en ?: $ta));
        $district = Territory::find($member->territory_id);
        while ($district && $district->level !== 'district') {
            $district = $district->parent;
        }

        $values = [
            'member.name' => $pick($member->name_ta, $member->name_en),
            'member.number' => (string) $member->member_no,
            'member.husband_name' => $pick($member->husband_name_ta, $member->husband_name_en),
            'member.address' => trim($member->address.($member->pincode ? " - {$member->pincode}" : '')),
            'member.district' => $pick($district?->name_ta, $district?->name_en),
            'member.mobile1' => (string) $member->mobile1,
            'member.mobile2' => (string) $member->mobile2,
            'member.joined_on' => $this->date($member->joined_group_on),
            'member.date_of_birth' => $this->date($member->date_of_birth),
            'member.occupation' => (string) $member->occupation,
            'member.aadhaar_masked' => (string) $member->aadhaar_masked,
            'member.pan_masked' => (string) $member->pan_masked,
            'member.bank_name' => (string) $member->bank_name,
            'member.bank_account_masked' => (string) $member->bank_account_masked,
            'nominee.name' => $pick($member->nominee_name_ta, $member->nominee_name_en),
            'nominee.relationship' => (string) $member->nominee_relationship,
            'nominee.mobile' => (string) $member->nominee_mobile,
            'nominee.address' => (string) $member->nominee_address,
            'date.today' => $this->date(Backdate::today()),
        ] + $this->place($group, $group?->centre, $locale) + $this->customValues('member', $member, $locale);

        $photos = [];
        foreach (array_keys(Catalog::PHOTOS) as $slug) {
            // The latest verified picture; anything else leaves a box to paste one into.
            $file = $member->documents()->where('status', 'verified')->where('mime_type', 'like', 'image/%')
                ->whereHas('documentType', fn ($q) => $q->where('slug', $slug))->orderByDesc('version')->first();
            $photos[$slug] = $file && Storage::disk('private')->exists($file->file_path) ? Storage::disk('private')->path($file->file_path) : null;
        }

        return ['values' => $values, 'rows' => [], 'approvers' => $this->approvers(), 'photos' => $photos, 'branch_id' => $group?->centre?->branch_id];
    }

    private function loan(Loan $loan, string $locale): array
    {
        $loan->loadMissing(['member', 'memberGroup.centre.branch', 'plan', 'witnesses']);
        $data = $this->member($loan->member, $locale);
        $terms = $loan->terms_snapshot;
        $installments = $loan->installments()->get();
        $disbursed = $loan->events()->where('event', 'disbursed')->first()?->effective_on;
        $period = ['weekly' => 'weeks', 'fortnightly' => 'fortnights', 'monthly' => 'months'][$terms['plan']['frequency']];

        // What the rows of the schedule add up to, so the paper can be reconciled with the agreed totals.
        $source = $installments->isNotEmpty() ? $installments->map(fn ($r) => [$r->principal_due, $r->interest_due]) : collect($terms['rows'])->map(fn (array $r) => [$r['principal'], $r['interest']]);
        $sum = fn (int $i) => $source->reduce(fn (BigDecimal $total, array $r) => $total->plus((string) $r[$i]), BigDecimal::zero());
        // The group and centre of the loan, which stay even if the member later moves.
        $data['values'] = [
            'loan.no' => $loan->loan_no,
            'loan.date' => $this->date($disbursed ?? $loan->loan_date),
            'loan.end_date' => $this->date($installments->last()?->due_date),
            'loan.amount' => __('application.rupees', [], $locale).' '.$this->money($loan->principal, 0).'/-',
            'loan.amount_words' => AmountInWords::wording((string) $loan->principal, $locale, $loan->branch_id),
            'loan.term' => count($terms['rows']).' '.__("application.{$period}", [], $locale),
            'loan.purpose' => (string) $loan->purpose,
            'loan.place' => (string) $loan->place,
            'loan.interest_rate' => $terms['interest_rate'].'%',
            'loan.total_interest' => $this->money($terms['total_interest']),
            'loan.total_payable' => $this->money($terms['total_repayment']),
            'loan.fee' => $this->money($terms['fee']),
            'loan.net_disbursement' => $this->money($terms['net_disbursement']),
            'loan.schedule_principal' => $this->money((string) $sum(0)),
            'loan.schedule_interest' => $this->money((string) $sum(1)),
            'loan.schedule_total' => $this->money((string) $sum(0)->plus($sum(1))),
            'loan.stage_summary' => collect($terms['stages'] ?? [])->values()->map(fn (array $s, int $i) => ($i + 1).') '.$s['from'].'–'.$s['to']
                .' : '.$this->money($s['principal']).' + '.$this->money($s['interest']))->implode('    '),
            'plan.code' => $loan->plan->code,
            'plan.name' => (string) $loan->plan->name,
            'witness.1' => (string) $loan->witnesses->get(0)?->name,
            'witness.2' => (string) $loan->witnesses->get(1)?->name,
        ] + $this->signers($loan) + $this->place($loan->memberGroup, $loan->memberGroup->centre, $locale) + $this->customValues('loan', $loan, $locale) + $data['values'];
        $data['branch_id'] = $loan->branch_id;

        // Before payout there are no dates yet: the agreed amounts are printed with the date left open.
        $rows = $installments->isNotEmpty()
            ? $installments->map(fn ($r) => ['s' => $r->stage_no, 'no' => $r->installment_no, 'due' => $this->date($r->due_date), 'p' => $r->principal_due, 'i' => $r->interest_due, 'f' => $r->fee_due])
            : collect($terms['rows'])->map(fn (array $r) => ['s' => $r['stage_no'], 'no' => $r['installment_no'], 'due' => '', 'p' => $r['principal'], 'i' => $r['interest'], 'f' => $r['fee']]);
        $running = app(LoanCalculator::class)->running($terms, $rows->map(fn (array $r) => ['principal' => $r['p'], 'stage_no' => $r['s']]));
        $repaid = [];
        $soFar = BigDecimal::zero();
        foreach ($rows->values() as $r) {
            $repaid[] = (string) ($soFar = $soFar->plus((string) $r['p'])->plus((string) $r['i']));
        }
        $data['rows']['schedule'] = $rows->values()->map(fn (array $r, int $i) => [
            'stage' => (string) $r['s'],
            'cumulative_repaid' => $this->money($repaid[$i]),
            'opening_principal' => $this->money($running[$i]['opening']), 'closing_principal' => $this->money($running[$i]['closing']),
            'rate_slab' => $running[$i]['rate_slab'] === null ? '' : $running[$i]['rate_slab'].'%',
            'instalment' => $this->money((float) $r['p'] + (float) $r['i']),
            'installment_no' => (string) $r['no'], 'due_date' => $r['due'], 'principal_due' => $this->money($r['p']),
            'interest_due' => $this->money($r['i']), 'fee_due' => $this->money($r['f']),
            'total_due' => $this->money((float) $r['p'] + (float) $r['i'] + (float) $r['f']), // display only
        ])->all();

        return $data;
    }

    private function sheet(CollectionSheet $sheet, string $locale): array
    {
        $sheet = $this->sheets->present($sheet);
        $sheet->loadMissing('centre.branch');
        $lines = $sheet->lines;
        $groups = MemberGroup::whereIn('id', $lines->pluck('member_group_id'))->pluck('code', 'id');
        $expected = $lines->reduce(fn ($sum, $line) => $sum->plus($line->expected_amount), PaymentService::money(0));

        return [
            'values' => [
                'sheet.no' => $sheet->sheet_no,
                'sheet.date' => $this->date($sheet->collection_date),
                'sheet.expected' => $this->money((string) $expected),
                'date.today' => $this->date(Backdate::today()),
            ] + $this->place(null, $sheet->centre, $locale),
            'rows' => ['collection_lines' => $lines->map(fn ($line) => [
                'group' => (string) ($groups[$line->member_group_id] ?? ''), 'member_no' => $line->member_no, 'member_name' => $line->name_ta,
                'loan_no' => $line->loan_no, 'installment_no' => (string) $line->installment_no, 'expected' => $this->money($line->expected_amount),
            ])->sortBy(['group', 'member_no'])->values()->all()],
            'approvers' => [],
            'photos' => [],
            'branch_id' => $sheet->centre->branch_id,
        ];
    }

    private function place(?MemberGroup $group, ?Centre $centre, string $locale): array
    {
        $leader = $centre?->memberships()->where('role', 'centre_leader')->whereNull('to_date')->with('member')->first()?->member;

        return [
            'group.code' => (string) $group?->code,
            'group.name' => (string) $group?->name,
            'centre.code' => (string) $centre?->code,
            'centre.name' => (string) $centre?->name,
            'centre.leader_name' => (string) ($locale === 'ta' ? ($leader?->name_ta ?: $leader?->name_en) : ($leader?->name_en ?: $leader?->name_ta)),
            'branch.name' => (string) $centre?->branch?->name,
        ] + ($group ? $this->customValues('member_group', $group, $locale) : []) + ($centre ? $this->customValues('centre', $centre, $locale) : []);
    }

    /** Answers as they read on paper. */
    private function customValues(string $appliesTo, $owner, string $locale): array
    {
        $prefix = $appliesTo === 'member_group' ? 'group' : $appliesTo;
        $fields = CustomField::where('applies_to', $appliesTo)->get()->keyBy('code');
        $values = [];
        foreach ((array) $this->custom->present($owner) as $code => $answer) {
            $value = $answer['value'];
            $values["{$prefix}.custom.{$code}"] = match ($answer['type']) {
                'yes_no' => $value ? ($locale === 'ta' ? 'ஆம்' : 'Yes') : ($locale === 'ta' ? 'இல்லை' : 'No'),
                'date' => $this->date($value),
                'select' => (string) (collect($fields[$code]->options)->firstWhere('value', $value)["label_{$locale}"] ?? $value),
                default => (string) $value,
            };
        }

        return $values;
    }

    /** @return list<string> */
    private function approvers(): array
    {
        return ApprovalLevel::where('applies_to', 'loan')->where('is_active', true)->orderBy('level_no')->pluck('name')->all();
    }

    private function date(mixed $value): string
    {
        return $value ? Carbon::parse($value)->format('d-m-Y') : '';
    }

    /** Indian grouping: 1,25,500.00 */
    private function money(mixed $value, int $decimals = 2): string
    {
        $format = new NumberFormatter('en_IN', NumberFormatter::DECIMAL);
        // Whole rupees are printed without paise; only an old amount that has them keeps them.
        $format->setAttribute(NumberFormatter::FRACTION_DIGITS, fmod((float) $value, 1) == 0.0 ? 0 : $decimals);

        return $format->format((float) $value); // display only
    }

    /** Who reviewed, approved at each level and paid out, for the signature boxes bound to them. */
    private function signers(Loan $loan): array
    {
        $events = $loan->events()->whereIn('event', ['reviewed', 'approved', 'disbursed'])->with('user')->reorder('id')->get();
        $review = $events->where('event', 'reviewed')->last();
        $values = [
            'loan.reviewer_name' => (string) $review?->user?->name,
            'loan.disburser_name' => (string) $events->where('event', 'disbursed')->last()?->user?->name,
        ];
        // Approvals before the latest review belong to an earlier round.
        foreach ($events->where('event', 'approved')->where('id', '>', $review?->id ?? 0) as $approval) {
            $values["loan.approver_{$approval->level_no}_name"] = (string) $approval->user?->name;
        }

        return $values;
    }
}
