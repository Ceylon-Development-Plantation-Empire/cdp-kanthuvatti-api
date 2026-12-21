<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportFilterRequest;
use App\Services\ReportExportService;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportService;
use App\Traits\ActivityLogTrait;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Each report has its own route, carrying its name and its permission (routes/v1.php). */
class ReportController extends Controller
{
    use ActivityLogTrait;

    public function show(ReportFilterRequest $request, ReportService $reports)
    {
        try {
            $report = $reports->run($request->route('report'), ReportFilters::make(array_filter($request->validated())));

            return response()->json(['status' => 'success', 'message' => 'Report retrieved successfully', 'data' => $report], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the report',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function export(ReportFilterRequest $request, ReportService $reports, ReportExportService $exports)
    {
        try {
            $filters = ReportFilters::make(array_filter($request->validated()));
            $export = $exports->exportReport($reports->run($request->route('report'), $filters));
            $this->logActivity('DATA_EXPORT', 'Report', "Exported report: {$export['table']} ({$export['record_count']} rows)", $filters->toArray());

            // The same file the kit's table export sends.
            return new StreamedResponse(function () use ($export) {
                $handle = fopen('php://output', 'w');
                fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));
                fputcsv($handle, $export['headers']);
                foreach ($export['data'] as $row) {
                    // No paise: whole rupees are written without a decimal part.
                    fputcsv($handle, preg_replace('/^(-?\d+)\.00$/', '$1', $row));
                }
                fclose($handle);
            }, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$export['filename'].'"',
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to export the report',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
