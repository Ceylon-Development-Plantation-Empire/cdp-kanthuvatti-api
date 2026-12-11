<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Services\Access\BranchScope;
use App\Services\DataTransfer\ExportService;
use App\Services\DataTransfer\ImportService;
use App\Support\Csv;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DataTransferController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public function __construct(private ImportService $imports) {}

    public static function middleware(): array
    {
        return [new Middleware('permission:data.import', except: ['export'])];
    }

    public function types(Request $request)
    {
        return $this->success(collect(ImportService::TYPES)
            ->filter(fn (array $type) => $request->user()->can($type[0]))
            ->map(fn (array $type, string $key) => ['type' => $key, 'columns' => $type[1]])->values(), 'Import types');
    }

    public function template(Request $request, string $type)
    {
        $columns = $this->type($request, $type);

        return response()->streamDownload(fn () => fputcsv(fopen('php://output', 'w'), $columns, escape: ''), "{$type}.csv", ['Content-Type' => 'text/csv']);
    }

    /** Dry run: reports row by row and saves no business record. */
    public function validateFile(Request $request, string $type)
    {
        $this->type($request, $type);
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:5120']]);
        $file = $request->file('file');
        $id = $this->imports->validate($type, $file->getRealPath(), $file->getClientOriginalName(), $request->user());
        $report = $this->report($this->find($request, $id));
        $this->logActivity('IMPORT_VALIDATE', 'Import', "Checked {$type} file", $report['batch']);

        return $this->created($report, 'File checked');
    }

    public function batch(Request $request, string $id)
    {
        return $this->success($this->report($this->find($request, $id)), 'Import batch');
    }

    public function apply(Request $request, string $id)
    {
        $batch = $this->find($request, $id);
        $this->type($request, $batch->importer);
        $data = $request->validate(['mode' => ['required', Rule::in(['all_or_nothing', 'skip_invalid'])]]);
        $saved = $this->imports->apply($batch, $data['mode'], $request->user());
        $report = $this->report($this->find($request, $id));
        $this->logActivity('IMPORT_APPLY', 'Import', ($saved ? 'Imported ' : 'Nothing imported from ').$batch->importer.' file', $report['batch']);

        return $saved
            ? $this->success($report, 'Import applied')
            : response()->json(['message' => 'Nothing was imported.', 'data' => $report], 422);
    }

    public function export(Request $request, string $entity, ExportService $exports, BranchScope $scope)
    {
        abort_unless(isset(ExportService::PERMISSIONS[$entity]), 404);
        $user = $request->user();
        abort_unless($user->can(ExportService::PERMISSIONS[$entity]), 403);

        $branches = $scope->ids();
        $full = ['aadhaar' => $user->can('members.aadhaar.view_full'), 'bank' => $user->can('members.bank.view_full')];
        $this->logActivity('DATA_EXPORT', 'Export', "Exported {$entity}", ['branches' => $branches, 'unmasked' => $entity === 'members' ? array_keys(array_filter($full)) : []]);

        return response()->streamDownload(function () use ($exports, $entity, $branches, $full) {
            $out = fopen('php://output', 'w');
            // The mark makes spreadsheets read Tamil correctly.
            fwrite($out, "\xEF\xBB\xBF");
            $serial = 0;
            foreach ($exports->rows($entity, $branches, $full) as $row) {
                if ($serial === 0) {
                    fputcsv($out, ['Sr No', ...array_keys($row)], escape: '');
                }
                fputcsv($out, [++$serial, ...Csv::row($row)], escape: '');
            }
        }, "{$entity}-".now('Asia/Kolkata')->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return list<string> the template columns of a type this user may import */
    private function type(Request $request, string $type): array
    {
        abort_unless(isset(ImportService::TYPES[$type]), 404);
        abort_unless($request->user()->can(ImportService::TYPES[$type][0]), 403);

        return ImportService::TYPES[$type][1];
    }

    /** A batch is seen and applied only by the person who uploaded it. */
    private function find(Request $request, string|int $id): object
    {
        return DB::table('import_batches')->where(['id' => $id, 'created_by' => $request->user()->id])->first() ?? abort(404, 'Record not found');
    }

    private function report(object $batch): array
    {
        return [
            'batch' => [
                'id' => $batch->id, 'type' => $batch->importer, 'file' => $batch->file_path, 'status' => $batch->status, 'mode' => $batch->mode,
                'total_rows' => $batch->total_rows, 'valid_rows' => $batch->valid_rows, 'invalid_rows' => $batch->invalid_rows,
            ],
            'errors' => DB::table('import_rows')->where('import_batch_id', $batch->id)->whereNotNull('errors')->orderBy('row_no')
                ->get(['row_no', 'errors'])->map(fn ($row) => ['row' => $row->row_no, 'messages' => json_decode($row->errors)]),
        ];
    }
}
