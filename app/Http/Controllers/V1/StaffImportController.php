<?php

namespace App\Http\Controllers\V1;

use App\Http\Requests\BulkImportRequest;
use Illuminate\Http\JsonResponse;

/** The kit's import, except for staff: it would save their ID numbers in clear text. */
class StaffImportController extends ImportController
{
    public function import(BulkImportRequest $request, string $table): JsonResponse
    {
        if ($table === 'employees') {
            return response()->json(['status' => 'error', 'message' => 'Staff cannot be imported. Create them through /users.'], 422);
        }

        return parent::import($request, $table);
    }
}
