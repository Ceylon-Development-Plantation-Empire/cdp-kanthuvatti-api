<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportFilterRequest;
use App\Services\Reports\DashboardService;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class DashboardController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('permission:Dashboard Index', only: ['index'])];
    }

    public function index(ReportFilterRequest $request, DashboardService $dashboard)
    {
        try {
            return response()->json([
                'status' => 'success',
                'message' => 'Dashboard retrieved successfully',
                'data' => $dashboard->build($request->user(), array_filter($request->validated())),
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve the dashboard',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
