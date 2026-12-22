<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\MatchSignedScanRequest;
use App\Http\Requests\UploadSignedScansRequest;
use App\Models\SignedScan;
use App\Services\Documents\SignedScans;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;

class SignedScanController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    private const WITH = [
        'document:id,document_no,document_template_id,loan_id,member_id,collection_sheet_id,signed_status',
        'document.template:id,code,name',
        'uploader:id,name',
    ];

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Document Index', only: ['index', 'file']),
            new Middleware('permission:Signed Copy Upload', only: ['store', 'match']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = SignedScan::query()->with(self::WITH);
            if ($request->filled('status')) {
                $query->where('status', $request->input('status'));
            }
            $scans = $query->orderByDesc('id')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Signed scans retrieved successfully', 'data' => $scans], 200);
        } catch (\Throwable $th) {
            return $this->failed('Failed to retrieve signed scans', $th);
        }
    }

    public function store(UploadSignedScansRequest $request, SignedScans $scans)
    {
        try {
            $results = [];
            foreach ($request->file('files') as $file) {
                $scan = $scans->receive($file, $request->user());
                $this->logActivity('UPLOAD', 'Document', "Uploaded a signed scan: {$scan->status}", [
                    'signed_scan_id' => $scan->id, 'document_id' => $scan->generated_document_id,
                    'reason' => $scan->reason, 'sha256' => $scan->sha256,
                ]);
                $results[] = $scan->load(self::WITH);
            }

            return response()->json(['status' => 'success', 'message' => 'Signed scans uploaded successfully', 'data' => $results], 201);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->failed('Failed to upload the signed scans', $th);
        }
    }

    public function match(MatchSignedScanRequest $request, string $id, SignedScans $scans)
    {
        try {
            $scan = SignedScan::find($id);
            if (! $scan) {
                return response()->json(['status' => 'error', 'message' => 'Signed scan not found'], 404);
            }
            $scan = $scans->match($scan, trim($request->validated('document_no')), $request->user());
            $this->logActivity('UPDATE', 'Document', 'Matched a signed scan by hand', [
                'signed_scan_id' => $scan->id, 'document_id' => $scan->generated_document_id,
            ]);

            return response()->json(['status' => 'success', 'message' => 'Signed scan matched', 'data' => $scan->load(self::WITH)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return $this->failed('Failed to match the signed scan', $th);
        }
    }

    /** The uploaded file, so a person can see which form a waiting scan is. */
    public function file(string $id)
    {
        try {
            $scan = SignedScan::find($id);
            if (! $scan || ! Storage::disk('private')->exists($scan->file_path)) {
                return response()->json(['status' => 'error', 'message' => 'Signed scan not found'], 404);
            }
            $this->logActivity('DOWNLOAD', 'Document', 'Opened an uploaded signed scan', ['signed_scan_id' => $scan->id]);

            return Storage::disk('private')->response($scan->file_path);
        } catch (\Throwable $th) {
            return $this->failed('Failed to read the signed scan', $th);
        }
    }

    private function failed(string $message, \Throwable $th)
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
            'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
        ], 500);
    }
}
