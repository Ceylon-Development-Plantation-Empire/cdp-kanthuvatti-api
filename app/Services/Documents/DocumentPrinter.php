<?php

namespace App\Services\Documents;

use App\Exceptions\RuleException;
use App\Models\CollectionSheet;
use App\Models\DocumentTemplate;
use App\Models\GeneratedDocument;
use App\Models\Loan;
use App\Models\Member;
use App\Models\User;
use App\Services\NumberGenerator;
use App\Support\Status;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Printing: a number, a PDF stored once, and the record of which template and data made it. */
class DocumentPrinter
{
    public function __construct(
        private readonly LayoutRenderer $renderer,
        private readonly DocumentData $data,
        private readonly NumberGenerator $numbers,
    ) {}

    public function print(Loan|Member|CollectionSheet $owner, string $code, string $locale, User $user): GeneratedDocument
    {
        $template = DocumentTemplate::where('code', $code)->where('status', 'published')->first()
            ?? throw new RuleException('There is no published template with this code.', 'code');
        $this->requireOwner($template, $owner);
        if ($owner instanceof Loan && in_array($owner->status, Status::LOAN_NOT_PAID_OUT, true)) {
            throw new RuleException("Nothing is printed for a {$owner->status} loan.");
        }

        return DB::transaction(function () use ($owner, $template, $locale, $user) {
            $data = $this->data->for($owner, $locale);
            $number = $this->numbers->next('document', $data['branch_id']);
            $now = Carbon::now('Asia/Kolkata');
            $token = Str::random(32);
            $pdf = $this->renderer->pdf($template->layout, $data, $locale, $number, $now->format('d-m-Y H:i'), $template->name, ScanCode::url($token));
            $path = 'uploads/documents/'.$now->format('Y/m').'/'.self::fileName($number).'.pdf';
            Storage::disk('private')->put($path, $pdf->bytes);

            return GeneratedDocument::create([
                'document_no' => $number, 'scan_token' => $token, 'document_template_id' => $template->id, 'locale' => $locale,
                match (true) {
                    $owner instanceof Loan => 'loan_id',
                    $owner instanceof Member => 'member_id',
                    default => 'collection_sheet_id',
                } => $owner->id,
                'data_snapshot' => ['values' => $data['values'], 'rows' => $data['rows'], 'approvers' => $data['approvers']],
                'file_path' => $path, 'sha256' => $pdf->sha256, 'pages' => $pdf->pages, 'generated_by' => $user->id,
                'signed_status' => $template->requires_signed_copy ? 'awaiting' : 'not_required',
            ]);
        });
    }

    /** A draft as a PDF, with sample data or a real record. Nothing is stored or numbered. */
    public function preview(DocumentTemplate $template, Loan|Member|CollectionSheet|null $owner, string $locale): PdfResult
    {
        if ($owner) {
            $this->requireOwner($template, $owner);
        }
        $data = $owner ? $this->data->for($owner, $locale) : $this->data->sample($locale);

        return $this->renderer->pdf($template->layout, $data, $locale, 'PREVIEW', Carbon::now('Asia/Kolkata')->format('d-m-Y H:i'), $template->name);
    }

    /** A document number as a safe file or folder name, whatever the number format is. */
    public static function fileName(string $number): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '-', $number);
    }

    /** What the layout asks for must exist on the record it is printed for. */
    private function requireOwner(DocumentTemplate $template, Loan|Member|CollectionSheet $owner): void
    {
        $kind = match (true) {
            $owner instanceof Loan => 'loan',
            $owner instanceof Member => 'member',
            default => 'sheet',
        };
        if ($template->kind !== $kind) {
            $what = ['loan' => 'a loan', 'member' => 'a member', 'sheet' => 'a collection sheet'][$template->kind];
            throw new RuleException("This template is printed for {$what}.", 'code');
        }
    }
}
