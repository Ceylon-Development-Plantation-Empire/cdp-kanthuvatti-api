<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Centre;
use App\Models\CollectionSheet;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Services\Collection\CollectionSheetService;
use App\Services\Collection\PaymentService;
use App\Support\Localized;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;

class CollectionSheetController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public function __construct(private CollectionSheetService $sheets, private PaymentService $payments) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:collections.view', only: ['index', 'repayments']),
            new Middleware('permission:collections.create', only: ['submit']),
            new Middleware('permission:collections.verify', only: ['verify', 'sendBack']),
            new Middleware('permission:collections.reverse', only: ['reverse']),
        ];
    }

    /** With centre_id and date: that day's sheet. Without: the sheets of your branches. */
    public function index(Request $request)
    {
        $data = $request->validate([
            'centre_id' => ['nullable', 'integer', 'required_with:date'],
            'date' => ['nullable', 'date_format:Y-m-d', 'required_with:centre_id'],
            'status' => ['nullable', 'in:draft,submitted,verified'],
        ]);

        if (! isset($data['centre_id'])) {
            return $this->success(CollectionSheet::when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
                ->latest('collection_date')->latest('id')->paginate(min($request->integer('per_page', 15), 100)), 'Collection sheets retrieved');
        }

        $centre = Centre::findOrFail($data['centre_id']);
        $sheet = CollectionSheet::where('centre_id', $centre->id)->whereDate('collection_date', $data['date'])->first();
        if (! $sheet || $sheet->status === 'draft') {
            abort_unless($request->user()->can('collections.create'), 403, 'You do not have permission to perform this action');
            $isNew = ! $sheet;
            $sheet = $this->sheets->open($centre, Carbon::parse($data['date']));
            if ($isNew) {
                $this->logActivity('CREATE', 'CollectionSheet', "Opened collection sheet: {$sheet->sheet_no}");
            }
        }

        return $this->success($this->present($sheet), 'Collection sheet retrieved');
    }

    public function submit(Request $request, string $id)
    {
        $money = ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'];
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:100'],
            'cash_collected' => $money,
            'collected_by' => ['nullable', 'integer', 'exists:users,id'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'backdate_reason' => ['nullable', 'string', 'max:500'],
            'lines' => ['present', 'array'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.received' => $money,
            'lines.*.covers' => ['nullable', 'array'],
            'lines.*.covers.*.member_id' => ['required', 'integer'],
            'lines.*.covers.*.amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
        ]);
        $sheet = $this->sheets->submit(CollectionSheet::findOrFail($id), $data, $request->user());
        $this->logActivity('SUBMIT', 'CollectionSheet', "Entered collection sheet: {$sheet->sheet_no}", ['backdate_reason' => $sheet->backdate_reason]);

        return $this->success($this->present($sheet), 'Collection sheet submitted successfully');
    }

    public function verify(Request $request, string $id)
    {
        $sheet = $this->sheets->verify(CollectionSheet::findOrFail($id), $request->user());
        $this->logActivity('VERIFY', 'CollectionSheet', "Verified collection sheet: {$sheet->sheet_no}");

        return $this->success($this->present($sheet), 'Collection sheet verified successfully');
    }

    public function sendBack(Request $request, string $id)
    {
        $reason = $request->validate(['remarks' => ['required', 'string', 'max:500']])['remarks'];
        $sheet = $this->sheets->sendBack(CollectionSheet::findOrFail($id), $reason);
        $this->logActivity('SEND_BACK', 'CollectionSheet', "Sent back collection sheet: {$sheet->sheet_no}", ['remarks' => $reason]);

        return $this->success($this->present($sheet), 'Sent back');
    }

    public function repayments(string $id)
    {
        $loan = Loan::findOrFail($id);

        return $this->success(LoanPayment::where('loan_id', $loan->id)->latest('id')->get(), 'Loan repayments retrieved successfully');
    }

    public function reverse(Request $request, string $id)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'idempotency_key' => ['required', 'string', 'max:100']]);
        $payment = LoanPayment::findOrFail($id);
        $key = "reverse:{$data['idempotency_key']}";
        if ($first = LoanPayment::where(['idempotency_key' => $key, 'reversal_of_id' => $payment->id])->first()) {
            return $this->success($first, 'Repayment reversed successfully');
        }
        $reversal = $this->payments->reverse($payment, $data['reason'], $request->user()->id, $key);
        $this->logActivity('REVERSE', 'Payment', "Reversed receipt {$payment->receipt_no} with {$reversal->receipt_no}", ['reason' => $data['reason']]);

        return $this->success($reversal, 'Repayment reversed successfully');
    }

    private function present(CollectionSheet $sheet): array
    {
        $lines = $sheet->lines()->with(['member', 'covers', 'loan:id,loan_no'])->get();

        return [
            ...$sheet->only(['id', 'sheet_no', 'centre_id', 'status', 'collected_by', 'entered_by', 'entered_at', 'verified_by', 'verified_at', 'remarks', 'backdate_reason']),
            'collection_date' => $sheet->collection_date->toDateString(),
            'expected' => (string) $lines->reduce(fn ($sum, $l) => $sum->plus(PaymentService::money($l->getRawOriginal('expected_amount'))), PaymentService::money(0)),
            'groups' => $lines->groupBy('group_id')->map(fn ($rows, $groupId) => [
                'group_id' => $groupId ?: null,
                'lines' => $rows->map(fn ($l) => [
                    ...$l->only(['id', 'loan_id', 'member_id', 'installment_no', 'expected_amount', 'received_from_self', 'covered_by_group', 'status']),
                    'loan_no' => $l->loan?->loan_no,
                    'member_no' => $l->member?->member_no,
                    'member_name' => Localized::name($l->member),
                    'covers' => $l->covers->map->only(['payer_member_id', 'amount']),
                ])->values(),
            ])->values(),
        ];
    }
}
