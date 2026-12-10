<?php

namespace App\Http\Middleware;

use App\Services\Access\AccessContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBranchWritable
{
    public function handle(Request $request, Closure $next): Response
    {
        $branchId = $request->input('branch_id') ?? $request->route('branch')?->id ?? $request->route('branch');

        if (is_numeric($branchId)) {
            AccessContext::assertWritable((int) $branchId);
        }

        return $next($request);
    }
}
