<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\ApprovalLevel;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

class ApprovalLevelController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public static function middleware(): array
    {
        return [new Middleware('permission:approvals.configure')];
    }

    public function index()
    {
        return $this->success(ApprovalLevel::orderBy('level_no')->get(), 'Approval levels retrieved');
    }

    public function store(Request $request)
    {
        $level = ApprovalLevel::create($this->validated($request));
        $this->logActivity('CREATE', 'ApprovalLevel', "Created approval level {$level->level_no}", $level->toArray());

        return $this->created($level, 'Approval level saved');
    }

    public function update(Request $request, string $id)
    {
        $level = ApprovalLevel::findOrFail($id);
        $old = $level->toArray();
        $level->update($this->validated($request, $level));
        $this->logActivity('UPDATE', 'ApprovalLevel', "Updated approval level {$level->level_no}", ['old' => $old, 'new' => $level->toArray()]);

        return $this->success($level, 'Approval level saved');
    }

    private function validated(Request $request, ?ApprovalLevel $level = null): array
    {
        return $request->validate([
            'level_no' => ['required', 'integer', 'min:1', 'max:20', Rule::unique('approval_levels')->ignore($level)],
            'name' => ['required', 'string', 'max:80'],
            'permission_name' => ['required', 'string', Rule::exists('permissions', 'name')->where('guard_name', 'api')],
            'target_days' => ['required', 'integer', 'min:0', 'max:365'],
            'is_active' => ['required', 'boolean'],
        ]);
    }
}
