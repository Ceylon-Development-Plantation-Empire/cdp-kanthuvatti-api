<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/** departments/{id}/designations: the kit's designation list, narrowed to the department in the path. */
class DepartmentDesignationController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('permission:Department Index')];
    }

    public function index(Request $request, string $id)
    {
        if (! Department::whereKey($id)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'Department not found'], 404);
        }
        $request->merge(['department_id' => $id]);

        return app(DesignationController::class)->getDesignationList($request);
    }
}
