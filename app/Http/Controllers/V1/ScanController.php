<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\GeneratedDocument;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;

/** Opening a record by scanning its printed form. Signing in is required, and the record's own permission. */
class ScanController extends Controller
{
    use ActivityLogTrait;

    public function show(Request $request, string $code)
    {
        try {
            $document = GeneratedDocument::with('template:id,code,kind')
                ->where('scan_token', $code)->whereNull('scan_revoked_at')->first();
            $found = $document ? $this->target($document) : null;

            if (! $found || ! $request->user()->can($found['permission'])) {
                $this->logActivity('SCAN', 'Document', 'A scanned code opened nothing', ['document_id' => $document?->id], 'warning');

                // One answer for unknown, revoked and not allowed, so a code tells nothing to someone who may not open it.
                return response()->json(['status' => 'error', 'message' => 'Document not found'], 404);
            }
            $this->logActivity('SCAN', 'Document', "Scanned {$document->document_no}", ['document_id' => $document->id]);

            return response()->json(['status' => 'success', 'message' => 'Document found', 'data' => [
                'kind' => $document->template->code, 'record_id' => $found['id'],
                'document_no' => $document->document_no, 'target' => $found['target'],
            ]], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to open the scanned code',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    /** @return array{permission: string, id: int, target: string}|null */
    private function target(GeneratedDocument $document): ?array
    {
        return match (true) {
            $document->loan_id !== null => [
                'permission' => 'Loan Index', 'id' => $document->loan_id,
                'target' => "/loans/{$document->loan_id}".($document->template->code === 'member_passbook' ? '#payments' : ''),
            ],
            $document->member_id !== null => [
                'permission' => 'Member Index', 'id' => $document->member_id, 'target' => "/members/{$document->member_id}",
            ],
            $document->collection_sheet_id !== null => [
                'permission' => 'Collection Index', 'id' => $document->collection_sheet_id, 'target' => '/collections',
            ],
            default => null,
        };
    }
}
