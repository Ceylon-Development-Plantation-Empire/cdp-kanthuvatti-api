<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Services\DatabaseService;
use App\Services\DataExportService;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DatabaseController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    protected DatabaseService $databaseService;

    protected DataExportService $dataExportService;

    public function __construct(DatabaseService $databaseService, DataExportService $dataExportService)
    {
        $this->databaseService = $databaseService;
        $this->dataExportService = $dataExportService;
    }

    /**
     * Define middleware for this controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:Database Export', only: ['export', 'exportData', 'exportTable', 'exportAllTables']),
        ];
    }

    /**
     * Export the database and download the SQL dump file (Super Admin only).
     * A raw dump holds every column, including password hashes and encrypted ID numbers.
     */
    public function export(): BinaryFileResponse|JsonResponse
    {
        abort_unless(request()->user()->hasRole('Super Admin'), 403, 'Only a Super Admin can download a full database dump.');

        $filePath = $this->databaseService->export();
        $filename = basename($filePath);
        $this->logActivity('DATABASE_DUMP_DOWNLOADED', 'Database', "Full database dump downloaded: {$filename}", level: 'warning');

        return response()->download($filePath, $filename, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ])->deleteFileAfterSend(true);

    }

    /**
     * List all exportable tables with record counts.
     */
    public function exportData(): JsonResponse
    {
        $tables = $this->dataExportService->getExportableTableList();

        return response()->json([
            'status' => 'success',
            'message' => 'Exportable tables retrieved successfully.',
            'data' => $tables,
        ], 200);

    }

    /**
     * Export a single table as CSV with real data.
     */
    public function exportTable(Request $request, string $table): StreamedResponse|JsonResponse
    {
        $exportData = $this->dataExportService->exportTableToCsv($table, $request->query());

        if (! $exportData) {
            return response()->json([
                'status' => 'error',
                'message' => "Table '{$table}' is not available for export.",
            ], 404);
        }

        $this->logActivity('DATA_EXPORT', 'DataExport', "Exported table: {$table} ({$exportData['record_count']} records)", [
            'table' => $table,
            'record_count' => $exportData['record_count'],
        ]);

        $response = new StreamedResponse(function () use ($exportData) {
            $handle = fopen('php://output', 'w');

            // Add UTF-8 BOM for Microsoft Excel compatibility
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            // Write headers
            fputcsv($handle, $exportData['headers']);

            // Write data rows
            foreach ($exportData['data'] as $row) {
                fputcsv($handle, \App\Support\Csv::row($row));
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$exportData['filename'].'"');

        return $response;

    }

    /**
     * Export all tables as a single Excel file with real data.
     */
    public function exportAllTables(Request $request): BinaryFileResponse|StreamedResponse|JsonResponse
    {
        $filePath = $this->dataExportService->exportAllToExcel($request->query());
        $filename = basename($filePath);

        $this->logActivity('DATA_EXPORT_ALL', 'DataExport', "Exported all tables to Excel: {$filename}", [
            'file' => $filename,
        ]);

        $response = response()->download($filePath, $filename, [
            'Content-Type' => 'application/vnd.ms-excel',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ])->deleteFileAfterSend(true);

        return $response;

    }
}
