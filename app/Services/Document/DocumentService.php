<?php

namespace App\Services\Document;

use App\Models\DocumentTemplate;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Services\Documents\DataBuilders\RepaymentScheduleBuilder;
use App\Services\Documents\MpdfRenderer;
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
        private MpdfRenderer $renderer,
        private MemberService $members,
        private SchedulePreview $schedule,
        private \App\Services\NumberGenerator $numbers,
    ) {}

    /** @param array{code: string, locale?: string, product_id?: int, principal?: float, tenure?: int, purpose?: string, start_date?: string} $input */
    public function generate(Member $member, array $input, int $userId, ?Loan $loan = null): GeneratedDocument
    {
        $code = $input['code'];
        $locale = $input['locale'] ?? 'en';
        $template = $this->template($code);

        // The number is taken, printed and stored in one transaction.
        return DB::transaction(function () use ($member, $input, $userId, $loan, $code, $locale, $template) {
            $documentNo = $this->numbers->next('document', (int) ($loan?->branch_id ?? $member->branch_id));
            [$pdf, $data] = $this->render($member, $input, $documentNo, $loan);

            $folder = $loan ? "loans/{$loan->id}" : (string) $member->id;
            $path = "documents/{$folder}/{$documentNo}.pdf";
            Storage::disk('private')->put($path, $pdf->bytes);

            $document = GeneratedDocument::create([
                'document_no' => $documentNo,
                'template_id' => $template->id,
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

        if ($code === 'repayment_schedule') {
            $start = Carbon::parse($input['start_date']);
            $rows = array_map(fn (array $row) => [
                'installment_no' => $row['period'],
                'due_date' => SchedulePreview::dueDate($start, $product->default_repayment_frequency, $row['period'])->format('d-m-Y'),
                'principal_due' => number_format($row['principal'], 2),
                'interest_due' => number_format($row['interest'], 2),
                'total_due' => number_format($row['installment'], 2),
            ], $preview['rows']);
            $data['pages'] = RepaymentScheduleBuilder::chunkPages($rows);
        }

        // The page header and footer follow the document's language, not the screen's.
        $screen = app()->getLocale();
        app()->setLocale($locale);
        try {
            $pdf = $this->renderer->render(
                view("documents.{$code}.v1", $data)->render(),
                $documentNo,
                now('Asia/Kolkata')->format('d-m-Y H:i'),
                $template->paper,
                $template->orientation,
            );
        } finally {
            app()->setLocale($screen);
        }

        return [$pdf, $data];
    }

    private function template(string $code): DocumentTemplate
    {
        return DocumentTemplate::where('code', $code)->where('is_active', true)->latest('version')->firstOrFail();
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
