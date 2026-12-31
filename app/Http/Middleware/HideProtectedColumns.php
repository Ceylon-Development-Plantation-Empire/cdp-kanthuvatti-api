<?php

namespace App\Http\Middleware;

use App\Models\Employee;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The kit Employee model has no $hidden, so the protected ID columns are hidden here for every reply. */
class HideProtectedColumns
{
    public function handle(Request $request, Closure $next): Response
    {
        $hide = fn (Employee $employee) => $employee->makeHidden(['id_number_enc', 'id_number_hash']);
        Employee::retrieved($hide);
        Employee::created($hide);

        return $next($request);
    }
}
