<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateCustomFieldRequest;
use App\Http\Requests\UpdateCustomFieldRequest;
use App\Models\CustomField;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class CustomFieldController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Custom Field Index', only: ['index', 'show']),
            // Filling a field needs only the owner's own permissions (spec 5C), so those may read the definitions.
            new Middleware(function ($request, $next) {
                $owner = [
                    'member' => ['Member Index', 'Member Create', 'Member Update'],
                    'loan' => ['Loan Index', 'Loan Create', 'Loan Update', 'Group Loan Create'],
                    'member_group' => ['Member Group Index', 'Member Group Create', 'Member Group Update'],
                    'centre' => ['Centre Index', 'Centre Create', 'Centre Update'],
                ][(string) $request->query('applies_to')] ?? [];
                abort_unless($request->user()->canAny(['Custom Field Index', ...$owner]), 403, 'You do not have permission to see these fields.');

                return $next($request);
            }, only: ['getCustomFieldList']),
            new Middleware('permission:Custom Field Create', only: ['store']),
            new Middleware('permission:Custom Field Update', only: ['update']),
            new Middleware('permission:Custom Field Delete', only: ['destroy']),
            new Middleware('permission:Custom Field Toggle Status', only: ['toggleStatus']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = CustomField::query();
            if ($request->filled('applies_to')) {
                $query->where('applies_to', $request->applies_to);
            }
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->filled('search')) {
                $query->where(fn ($q) => $q->whereAny(['code', 'label_en', 'label_ta'], 'like', "%{$request->search}%"));
            }
            $customFields = $query->orderBy('applies_to')->orderBy('sort_order')->orderBy('id')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Custom fields retrieved successfully', 'data' => $customFields], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve custom fields',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(CreateCustomFieldRequest $request)
    {
        try {
            $data = $request->validated();
            $customField = CustomField::create($data + ['created_by' => $request->user()->id]);
            $this->logActivity('CREATE', 'Custom field', "Created custom field: {$customField->applies_to}.{$customField->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Custom field created successfully', 'data' => $customField->refresh()], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create custom field',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id)
    {
        try {
            $customField = CustomField::find($id);
            if (! $customField) {
                return response()->json(['status' => 'error', 'message' => 'Custom field not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Custom field retrieved successfully', 'data' => $customField], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve custom field',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateCustomFieldRequest $request, string $id)
    {
        try {
            $customField = CustomField::find($id);
            if (! $customField) {
                return response()->json(['status' => 'error', 'message' => 'Custom field not found'], 404);
            }

            $data = $request->validated();
            $customField->update($data);
            $this->logActivity('UPDATE', 'Custom field', "Updated custom field: {$customField->applies_to}.{$customField->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Custom field updated successfully', 'data' => $customField], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update custom field',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete custom fields'], 403);
            }

            $customField = CustomField::find($id);
            if (! $customField) {
                return response()->json(['status' => 'error', 'message' => 'Custom field not found'], 404);
            }

            if ($values = $customField->values()->count()) {
                return response()->json(['status' => 'error', 'message' => "Custom field has {$values} values; switch it off instead"], 422);
            }
            $customField->delete();
            $this->logActivity('DELETE', 'Custom field', "Deleted custom field: {$customField->applies_to}.{$customField->code}");

            return response()->json(['status' => 'success', 'message' => 'Custom field deleted successfully'], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete custom field',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $customField = CustomField::find($id);
            if (! $customField) {
                return response()->json(['status' => 'error', 'message' => 'Custom field not found'], 404);
            }

            $customField->is_active = ! $customField->is_active;
            $customField->save();
            $this->logActivity('TOGGLE_STATUS', 'Custom field', "Toggled custom field status: {$customField->code}");

            return response()->json(['status' => 'success', 'message' => 'Custom field status updated successfully', 'data' => $customField->only('id', 'is_active')], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle custom field status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function getCustomFieldList(Request $request)
    {
        try {
            $customFields = CustomField::where('is_active', true)
                ->when($request->filled('applies_to'), fn ($q) => $q->where('applies_to', $request->applies_to))
                ->orderBy('applies_to')->orderBy('sort_order')->orderBy('id')->get();

            return response()->json(['status' => 'success', 'message' => 'Custom fields retrieved successfully', 'data' => $customFields], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve custom fields',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
