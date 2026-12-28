<?php

namespace App\Services\Documents;

use App\Models\ApprovalLevel;
use App\Models\Centre;
use App\Models\CollectionSheet;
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
use Illuminate\Database\Eloquent\Model;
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

    /** Made-up values for previews, so no real person is on a draft. There is no record, so no condition is tested. */
    public function sample(string $locale): array
    {
        $values = [];
        foreach (Catalog::sources() as $source => $field) {
            $values[$source] = '['.$field[$locale].']';
        }
        $rows = [];
        foreach (FieldRegistry::ROWS as $kind => [, $columns]) {
            for ($i = 1; $i <= config('documents.sample_rows'); $i++) {
                $rows[$kind][] = array_merge(array_fill_keys($columns, __('designer.sample', [], $locale)), ['installment_no' => (string) $i]);
            }
        }

        return ['values' => $values, 'rows' => $rows, 'approvers' => $this->approvers(), 'photos' => [], 'branch_id' => null];
    }

    private function member(Member $member, string $locale): array
    {
        $member->loadMissing('memberGroup.centre.branch');
        $group = $member->memberGroup;
        $context = $this->merge($this->memberContext($member), $this->placeContext($group, $group?->centre));

        $photos = [];
        foreach (FieldRegistry::PHOTOS as $slug) {
            // The latest verified picture; anything else leaves a box to paste one into.
            $file = $member->documents()->where('status', 'verified')->where('mime_type', 'like', 'image/%')
                ->whereHas('documentType', fn ($q) => $q->where('slug', $slug))->orderByDesc('version')->first();
            $photos[$slug] = $file && Storage::disk('private')->exists($file->file_path) ? Storage::disk('private')->path($file->file_path) : null;
        }

        return $this->fields('member', $context, $locale, $group?->centre?->branch_id)
            + ['rows' => [], 'approvers' => $this->approvers(), 'photos' => $photos, 'branch_id' => $group?->centre?->branch_id];
    }

    private function memberContext(Member $member): array
    {
        $district = Territory::find($member->territory_id);
        while ($district && $district->level !== 'district') {
            $district = $district->parent;
        }

        return [
            'member' => $member,
            'district' => $district,
            'computed' => [
                'address' => trim($member->address.($member->pincode ? " - {$member->pincode}" : '')),
                'today' => Backdate::today(),
            ],
            'custom' => ['member' => $this->customValues($member)],
        ];
    }

    private function placeContext(?MemberGroup $group, ?Centre $centre): array
    {
        return [
            'group' => $group,
            'centre' => $centre,
            'leader' => $centre?->memberships()->where('role', 'centre_leader')->whereNull('to_date')->with('member')->first()?->member,
            'custom' => [
                'group' => $group ? $this->customValues($group) : [],
                'centre' => $centre ? $this->customValues($centre) : [],
            ],
        ];
    }

    /** Two parts of a context; `computed` and `custom` hold entries from both. */
    private function merge(array $first, array $second): array
    {
        foreach (['computed', 'custom'] as $key) {
            $second[$key] = ($second[$key] ?? []) + ($first[$key] ?? []);
        }

        return $second + $first;
    }

    private function loan(Loan $loan, string $locale): array
    {
        $loan->loadMissing(['member', 'memberGroup.centre.branch', 'plan', 'witnesses']);
        $data = $this->member($loan->member, $locale);
        $terms = $loan->terms_snapshot;
        // A row an extension emptied has nothing to print: its amounts are on the new rows.
        $installments = $loan->installments()->get()->reject(fn ($r) => $r->status === 'moved'
            && (float) $r->principal_due + (float) $r->interest_due + (float) $r->fee_due === 0.0)->values();
        $disbursed = $loan->events()->where('event', 'disbursed')->first()?->effective_on;
        $period = ['weekly' => 'weeks', 'fortnightly' => 'fortnights', 'monthly' => 'months'][$terms['plan']['frequency']];

        // The group and centre of the loan, which stay even if the member later moves.
        $context = $this->merge($this->merge($this->memberContext($loan->member), $this->placeContext($loan->memberGroup, $loan->memberGroup->centre)), [
            'loan' => $loan,
            'plan' => $loan->plan,
            'terms' => $terms,
            'signers' => $this->signers($loan),
            'computed' => [
                'loan_date' => $disbursed ?? $loan->loan_date,
                'end_date' => $installments->last()?->due_date ?? collect($loan->planned_due_dates)->map(fn (string $date) => Carbon::parse($date))->last(),
                'term' => count($terms['rows']).' '.__("application.{$period}", [], $locale),
            ],
            'custom' => ['loan' => $this->customValues($loan)],
        ]);
        // What the rows of the schedule add up to, so the paper can be reconciled with the agreed totals.
        $source = $installments->isNotEmpty() ? $installments->map(fn ($r) => [$r->principal_due, $r->interest_due]) : collect($terms['rows'])->map(fn (array $r) => [$r['principal'], $r['interest']]);
        $sum = fn (int $i) => $source->reduce(fn (BigDecimal $total, array $r) => $total->plus((string) $r[$i]), BigDecimal::zero());
        $context['computed'] += [
            'schedule_principal' => (string) $sum(0), 'schedule_interest' => (string) $sum(1), 'schedule_total' => (string) $sum(0)->plus($sum(1)),
            'stage_summary' => collect($terms['stages'] ?? [])->values()->map(fn (array $s, int $i) => ($i + 1).') '.$s['from'].'–'.$s['to']
                .' : '.$this->money($s['principal']).' + '.$this->money($s['interest']))->implode('    '),
        ];
        $data = $this->fields('loan', $context, $locale, $loan->branch_id) + $data;
        if ((float) $terms['gst'] === 0.0) {
            foreach (['loan.gst', 'loan.gst_rate'] as $key) {
                $data['values'][$key] = '';
            }
        }
        $data['branch_id'] = $loan->branch_id;

        // Before payout the planned dates are printed; a loan with none has the date left open.
        $planned = $loan->planned_due_dates ?? [];
        $rows = $installments->isNotEmpty()
            ? $installments->map(fn ($r) => ['s' => $r->stage_no, 'no' => $r->installment_no, 'due' => $this->date($r->due_date), 'p' => $r->principal_due, 'i' => $r->interest_due, 'f' => $r->fee_due])
            : collect($terms['rows'])->values()->map(fn (array $r, int $i) => ['s' => $r['stage_no'], 'no' => $r['installment_no'], 'due' => isset($planned[$i]) ? $this->date(Carbon::parse($planned[$i])) : '', 'p' => $r['principal'], 'i' => $r['interest'], 'f' => $r['fee']]);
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
        $context = $this->merge($this->placeContext(null, $sheet->centre), [
            'sheet' => $sheet,
            'computed' => ['expected' => (string) $expected, 'today' => Backdate::today()],
        ]);

        return $this->fields('sheet', $context, $locale, $sheet->centre->branch_id) + [
            'rows' => ['collection_lines' => $lines->map(fn ($line) => [
                'group' => (string) ($groups[$line->member_group_id] ?? ''), 'member_no' => $line->member_no, 'member_name' => $line->name_ta,
                'loan_no' => $line->loan_no, 'installment_no' => (string) $line->installment_no, 'expected' => $this->money($line->expected_amount),
            ])->sortBy(['group', 'member_no'])->values()->all()],
            'approvers' => [],
            'photos' => [],
            'branch_id' => $sheet->centre->branch_id,
        ];
    }

    /**
     * Every field of the registry this kind of record has: `values` as they read on paper, `raw` as they
     * are stored, which is what "show only if" compares.
     *
     * @return array{values: array<string, string>, raw: array<string, string>}
     */
    private function fields(string $kind, array $context, string $locale, ?int $branchId): array
    {
        $values = $raw = [];
        foreach (FieldRegistry::all() as $key => $field) {
            if ($field['path'] === null || ! in_array($kind, $field['kinds'], true)) {
                continue;
            }
            $found = $this->read($context, $field['path'], $locale);
            // A step nobody has taken yet names nobody.
            if ($found === null && str_starts_with($field['path'], 'signers.')) {
                continue;
            }
            if ($field['format'] === 'custom') {
                [$values[$key], $raw[$key]] = $this->answer($found, $field['options'] ?? [], $locale);

                continue;
            }
            $raw[$key] = $field['format'] === 'date' && $found ? Carbon::parse($found)->format('Y-m-d') : (string) $found;
            $values[$key] = $raw[$key] === '' ? '' : match ($field['format']) {
                'date' => $this->date($found),
                'money' => $this->money($found),
                'rupees' => __('application.rupees', [], $locale).' '.$this->money($found, 0).'/-',
                'words' => AmountInWords::wording((string) $found, $locale, $branchId),
                'percent' => $found.'%',
                'choice' => FieldRegistry::choice((string) $found)[$locale],
                default => (string) $found,
            };
        }

        return ['values' => $values, 'raw' => $raw];
    }

    private function read(array $context, string $path, string $locale): mixed
    {
        if (! str_contains($path, '{locale}')) {
            return data_get($context, $path);
        }
        $other = $locale === 'ta' ? 'en' : 'ta';

        return data_get($context, str_replace('{locale}', $locale, $path)) ?: data_get($context, str_replace('{locale}', $other, $path));
    }

    /** @return array{0: string, 1: string} a custom answer as printed and as stored */
    private function answer(?array $answer, array $options, string $locale): array
    {
        $value = $answer['value'] ?? null;
        if ($value === null || $value === '') {
            return ['', ''];
        }
        $stored = $answer['type'] === 'yes_no' ? ($value ? '1' : '0') : (string) $value;
        $printed = match ($answer['type']) {
            'date' => $this->date($value),
            'yes_no', 'select' => collect($options)->firstWhere('value', $stored)[$locale] ?? $stored,
            default => $stored,
        };

        return [(string) $printed, $stored];
    }

    /** @return array<string, array{type: string, value: mixed}> code => answer */
    private function customValues(Model $owner): array
    {
        return (array) $this->custom->present($owner);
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
            'reviewer' => (string) $review?->user?->name,
            'disburser' => (string) $events->where('event', 'disbursed')->last()?->user?->name,
        ];
        // Approvals before the latest review belong to an earlier round.
        foreach ($events->where('event', 'approved')->where('id', '>', $review?->id ?? 0) as $approval) {
            $values["approver_{$approval->level_no}"] = (string) $approval->user?->name;
        }

        return $values;
    }
}
