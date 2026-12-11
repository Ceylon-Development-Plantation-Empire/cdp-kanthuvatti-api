<?php

namespace App\Services\Document;

use App\Exceptions\BusinessException;
use App\Models\Centre;
use App\Models\DocumentTemplate;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Services\Collection\CollectionSheetService;
use App\Services\Collection\PaymentService;
use App\Services\Documents\LayoutRenderer;
use App\Services\LeadershipService;
use App\Services\MemberService;
use App\Services\SchedulePreview;
use App\Support\SensitiveValue;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DocumentService
{
    public const CODES = ['loan_application', 'repayment_schedule'];

    public function __construct(
        private LayoutRenderer $layouts,
        private MemberService $members,
        private SchedulePreview $schedule,
        private \App\Services\NumberGenerator $numbers,
        private CollectionSheetService $sheets,
    ) {}

    /** @param array{code: string, locale?: string, product_id?: int, principal?: float, tenure?: int, purpose?: string, start_date?: string} $input */
    public function generate(Member $member, array $input, int $userId, ?Loan $loan = null): GeneratedDocument
    {
        $code = $input['code'];
        $locale = $input['locale'] ?? 'en';
        $template = $this->template($code);

        // The number is taken, printed and stored in one transaction.
        return DB::transaction(function () use ($member, $input, $userId, $loan, $locale, $template) {
            $documentNo = $this->numbers->next('document', (int) ($loan?->branch_id ?? $member->branch_id));
            [$pdf, $data] = $this->render($member, $input, $documentNo, $loan);

            $folder = $loan ? "loans/{$loan->id}" : (string) $member->id;
            $path = "documents/{$folder}/{$documentNo}.pdf";
            Storage::disk('private')->put($path, $pdf->bytes);

            $document = GeneratedDocument::create([
                'document_no' => $documentNo,
                'template_id' => $template->id,
                'template_version' => $template->version,
                'documentable_type' => $loan ? Loan::class : Member::class,
                'documentable_id' => $loan?->id ?? $member->id,
                'locale' => $locale,
                // Masked values only: the snapshot is readable by anyone who can view documents.
                'data_snapshot' => ['member' => collect($data['member'])->except('photo_path', 'nominee_photo_path'), 'loan' => $data['loan']],
                'file_path' => $path,
                'sha256' => $pdf->sha256,
                'pages' => $pdf->pages,
                'signed_status' => $template->requires_signed_copy ? 'awaiting' : 'not_required',
                'generated_by' => $userId,
                'generated_at' => now(),
                'print_count' => 0,
            ]);

            if ($template->requires_signed_copy) {
                $witnesses = $loan?->witnesses->pluck('name') ?? collect();
                foreach (array_filter([
                    'member' => $member->name_ta,
                    'co_signer' => $member->nominee?->name_ta,
                    'centre_leader' => $data['loan']['centre_leader_name'] ?: '-',
                    'witness_1' => $witnesses->get(0) ?: '-',
                    'witness_2' => $witnesses->get(1) ?: '-',
                ]) as $role => $name) {
                    $document->signers()->create(['role' => $role, 'name' => $name]);
                }
            }

            return $document;
        });
    }

    /**
     * Builds the PDF without saving anything. Used for the on-screen preview too.
     *
     * @return array{0: \App\Services\Documents\PdfResult, 1: array<string, mixed>}
     */
    public function render(Member $member, array $input, string $documentNo, ?Loan $loan = null): array
    {
        $code = $input['code'];
        $locale = $input['locale'] ?? 'en';
        $template = $this->template($code);
        $member->loadMissing(['branch', 'district', 'group.centre', 'nominee.relationship']);

        $product = $loan?->product ?? (isset($input['product_id']) ? LoanProduct::findOrFail($input['product_id']) : null);
        $periods = (int) ($loan?->tenure_periods ?? $input['tenure'] ?? $product?->default_tenure_periods ?? 0);
        $principal = (float) ($loan?->principal ?? $input['principal'] ?? 0);
        $preview = ! $loan?->config_snapshot && $product && $principal > 0 && $periods > 0 ? $this->schedule->build($product, $principal, $periods) : null;

        $data = $this->viewData($member, $documentNo, $locale, $product, $principal, $periods, $preview, $input, $template, $loan);

        $rows = [];
        if ($code === 'repayment_schedule') {
            $start = Carbon::parse($input['start_date']);
            $rows = array_map(fn (array $row) => [
                'installment_no' => $row['period'],
                'due_date' => SchedulePreview::dueDate($start, $product->default_repayment_frequency, $row['period'])->format('d-m-Y'),
                'principal_due' => number_format($row['principal'], 2),
                'interest_due' => number_format($row['interest'], 2),
                'total_due' => number_format($row['installment'], 2),
            ], $preview['rows']);
        }

        $pdf = $this->layouts->pdf($template->layout, [
            'values' => $this->values($data),
            'rows' => $rows,
            'approvers' => $data['approvers'],
            'photos' => ['member' => $data['member']['photo_path'], 'nominee' => $data['member']['nominee_photo_path']],
        ], $locale, $documentNo, now('Asia/Kolkata')->format('d-m-Y H:i'));

        return [$pdf, $data];
    }

    /** The weekly paper a field officer takes to a centre: who is expected to pay what. */
    public function collectionSheet(Centre $centre, Carbon $date, string $locale, int $userId): GeneratedDocument
    {
        $template = $this->template('collection_sheet');
        $lines = $this->sheets->due($centre->id, $date);
        if ($lines === []) {
            throw new BusinessException('Nothing is due at this centre on that date.', 422);
        }
        $members = Member::whereIn('id', array_column($lines, 'member_id'))->with('group:id,code')->get()->keyBy('id');
        $loans = Loan::whereIn('id', array_column($lines, 'loan_id'))->pluck('loan_no', 'id');
        $rows = collect($lines)->groupBy('loan_id')->map(function ($due, $loanId) use ($members, $loans, $locale) {
            $member = $members[$due->first()['member_id']];

            return [
                'group' => $member->group?->code ?? '', 'member_code' => $member->member_no,
                'member_name' => ($locale === 'ta' ? ($member->name_ta ?: $member->name_en) : ($member->name_en ?: $member->name_ta)) ?? '',
                'loan_no' => $loans[$loanId],
                'expected' => (string) $due->reduce(fn ($sum, $row) => $sum->plus($row['expected_amount']), PaymentService::money(0)),
                'received' => '', 'signature' => '',
            ];
        })->sortBy(['group', 'member_code'])->values()->all();

        return DB::transaction(function () use ($centre, $date, $locale, $userId, $template, $rows) {
            $documentNo = $this->numbers->next('document', (int) $centre->branch_id);
            $total = (string) collect($rows)->reduce(fn ($sum, $row) => $sum->plus($row['expected']), PaymentService::money(0));
            $pdf = $this->layouts->pdf($template->layout, [
                'values' => [
                    'sheet.centre' => $centre->name, 'sheet.date' => $date->format('d-m-Y'), 'sheet.expected' => $total,
                    'centre.name' => $centre->name, 'centre.code' => $centre->code,
                    'centre.leader_name' => app(LeadershipService::class)->leaderName($centre, $date, $locale),
                    'template.title' => $locale === 'ta' ? $template->title_ta : $template->title_en,
                    'template.note' => $locale === 'ta' ? $template->note_ta : $template->note_en,
                ],
                'rows' => $rows,
            ], $locale, $documentNo, now('Asia/Kolkata')->format('d-m-Y H:i'));
            $path = "documents/centres/{$centre->id}/{$documentNo}.pdf";
            Storage::disk('private')->put($path, $pdf->bytes);

            return GeneratedDocument::create([
                'document_no' => $documentNo, 'template_id' => $template->id, 'template_version' => $template->version,
                'documentable_type' => Centre::class, 'documentable_id' => $centre->id, 'locale' => $locale,
                'data_snapshot' => ['date' => $date->toDateString(), 'rows' => $rows], 'file_path' => $path, 'sha256' => $pdf->sha256,
                'pages' => $pdf->pages, 'signed_status' => 'not_required', 'generated_by' => $userId, 'generated_at' => now(), 'print_count' => 0,
            ]);
        });
    }

    /** @return array<string, mixed> keyed by the layout sources */
    private function values(array $data): array
    {
        [$member, $loan, $form] = [$data['member'], $data['loan'], $data['form']];

        return [
            'member.name' => $member['full_name_ta'], 'member.code' => $member['member_code'], 'member.husband_name' => $form['husband_name'],
            'member.address' => $member['address'], 'member.district' => $form['district'], 'member.mobile1' => $member['phone_primary'],
            'member.mobile2' => $form['mobile2'], 'member.joined_on' => $form['joined_on'], 'member.aadhaar_masked' => $member['aadhaar_masked'],
            'branch.name' => $loan['branch_name'], 'centre.code' => $form['centre_no'], 'centre.name' => $loan['centre_name'],
            'centre.leader_name' => $loan['centre_leader_name'], 'group.code' => $loan['group_code'],
            'loan.no' => $loan['loan_no'], 'loan.date' => $form['loan_date'], 'loan.end_date' => $form['end_date'], 'loan.amount' => $form['amount'],
            'loan.amount_words' => $form['amount_words'], 'loan.term' => $form['term'], 'loan.purpose' => $loan['purpose'],
            'loan.documentation_fee' => $loan['documentation_fee_formatted'], 'loan.principal' => $loan['principal_formatted'],
            'loan.total_interest' => $loan['total_interest_formatted'], 'loan.total_payable' => $loan['total_payable_formatted'],
            'loan.place' => $form['place'], 'witness.1' => $form['witnesses'][0] ?? '', 'witness.2' => $form['witnesses'][1] ?? '',
            'template.title' => $data['heading'], 'template.note' => $data['note'],
        ];
    }

    private function template(string $code): DocumentTemplate
    {
        // A draft is never printed.
        return DocumentTemplate::where(['code' => $code, 'status' => 'published', 'is_active' => true])->orderByDesc('version')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function viewData(Member $member, string $documentNo, string $locale, ?LoanProduct $product, float $principal, int $periods, ?array $preview, array $input, DocumentTemplate $template, ?Loan $loan): array
    {
        $money = fn (?float $value) => $value ? '₹'.number_format($value, 2) : '';
        $photo = function (string $type) use ($member) {
            $path = $this->members->photoPath($member, $type);

            return $path && Storage::disk('private')->exists($path) ? Storage::disk('private')->path($path) : null;
        };

        $pick = fn (?string $ta, ?string $en) => ($locale === 'ta' ? ($ta ?: $en) : ($en ?: $ta)) ?? '';
        $date = fn (?\DateTimeInterface $value) => $value?->format('d-m-Y') ?? '';
        $start = $loan?->disbursed_on ?? $loan?->loan_date;

        return [
            'locale' => $locale,
            'form' => [
                'husband_name' => $pick($member->husband_name_ta, $member->husband_name_en),
                'district' => $pick($member->district?->name_ta, $member->district?->name_en),
                'mobile2' => $member->mobile2 ?? '',
                'joined_on' => $date($member->joined_group_on),
                'centre_no' => $member->group?->centre?->code ?? '',
                'loan_date' => $date($start),
                'end_date' => $date($loan?->maturity_on),
                'amount' => $principal > 0 ? __('application.rupees', [], $locale).' '.number_format($principal).'/-' : '',
                'amount_words' => $loan?->amount_words ?? '',
                'term' => $periods ? $periods.' '.__('application.'.match ($loan?->repayment_frequency ?? $product?->default_repayment_frequency) {
                    'monthly' => 'months',
                    'fortnightly' => 'fortnights',
                    default => 'weeks',
                }, [], $locale) : '',
                'witnesses' => $loan?->witnesses->pluck('name')->all() ?? [],
                'place' => $loan?->place ?? '',
            ],
            'heading' => $locale === 'ta' ? $template->title_ta : $template->title_en,
            'note' => $locale === 'ta' ? $template->note_ta : $template->note_en,
            'approvers' => \App\Models\ApprovalLevel::active()->pluck('name')->all(),
            'loan' => [
                'loan_no' => $loan?->loan_no ?? $documentNo,
                'documentation_fee_formatted' => $money($loan?->documentation_fee),
                'branch_name' => $member->branch?->name ?? '',
                'centre_name' => $member->group?->centre?->name ?? '',
                'group_code' => $member->group?->code ?? '',
                // The leader on the day of printing; the snapshot keeps this name.
                'centre_leader_name' => $member->group?->centre ? app(\App\Services\LeadershipService::class)->leaderName($member->group->centre, today(), $locale) : '',
                'product_name' => $product ? ($locale === 'ta' && $product->name_ta ? $product->name_ta : $product->name_en) : '',
                'tenure_periods' => $periods ?: '',
                'principal_formatted' => $money($principal),
                'total_interest_formatted' => $money($preview['total_interest'] ?? null),
                'total_payable_formatted' => $money($preview['total_payable'] ?? null),
                'purpose' => $loan?->purpose_text ?? $input['purpose'] ?? '',
            ],
            'member' => [
                'member_code' => $member->member_no,
                'full_name' => $member->name_en ?: $member->name_ta,
                'full_name_ta' => $pick($member->name_ta, $member->name_en),
                'aadhaar_masked' => SensitiveValue::mask($member->aadhaar_last4) ?? '',
                'phone_primary' => $member->mobile1,
                'address' => $member->address,
                'photo_path' => $photo('member_photo'),
                'nominee_photo_path' => $photo('nominee_photo'),
            ],
            'coSigner' => $member->nominee ? [
                'name' => $pick($member->nominee->name_ta, $member->nominee->name_en),
                'relation' => $member->nominee->relationship?->code ?? 'other',
            ] : null,
        ];
    }
}
