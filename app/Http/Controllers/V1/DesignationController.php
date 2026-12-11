<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateDesignationRequest;
use App\Http\Requests\UpdateDesignationRequest;
use App\Models\Designation;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class DesignationController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    /**
     * Define the middleware for this controller.
     */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:Designation Index', only: ['index', 'show']),
            new Middleware('permission:Designation Create', only: ['store']),
            new Middleware('permission:Designation Update', only: ['update']),
            new Middleware('permission:Designation Delete', only: ['destroy']),
            new Middleware('permission:Designation Toggle Status', only: ['toggleStatus']),
        ];
    }

    /**
     * Display a listing of designations.
     */
    public function index(Request $request)
    {
        $perPage = min((int) $request->get('per_page', 15), 100);
        $query = Designation::with(['department']);

        // Apply Search Scope if search parameter is present
        if ($request->has('search') && $request->search != '') {
            $query->search($request->search);
        }

        if ($request->has('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $designations = $query->orderBy('order_weight', 'desc')
            ->orderBy('name', 'asc')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'message' => 'Designations retrieved successfully',
            'data' => $designations,
        ], 200);
    }

    /**
     * Store a newly created designation in storage.
     */
    public function store(CreateDesignationRequest $request)
    {
        $data = $request->validated();
        $designation = Designation::create($data);

        $this->logActivity('CREATE', 'Designation', "Created designation: {$designation->name}", $data);

        return response()->json([
            'status' => 'success',
            'message' => 'Designation created successfully',
            'data' => $designation->load(['department']),
        ], 201);
    }

    /**
     * Display the specified designation.
     */
    public function show(string $id)
    {
        $designation = Designation::with(['department'])->find($id);

        if (! $designation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Designation not found',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Designation retrieved successfully',
            'data' => $designation,
        ], 200);
    }

    /**
     * Update the specified designation in storage.
     */
    public function update(UpdateDesignationRequest $request, string $id)
    {
        $designation = Designation::find($id);

        if (! $designation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Designation not found',
            ], 404);
        }

        $data = $request->validated();

        // Force order_weight update if level changed and order_weight is not explicitly sent
        if (isset($data['level']) && $data['level'] !== $designation->level && ! isset($data['order_weight'])) {
            $designation->order_weight = 0; // reset to let model boot handle it
        }

        $designation->update($data);

        $this->logActivity('UPDATE', 'Designation', "Updated designation: {$designation->name}", $data);

        return response()->json([
            'status' => 'success',
            'message' => 'Designation updated successfully',
            'data' => $designation->load(['department']),
        ], 200);
    }

    /**
     * Remove the specified designation from storage.
     */
    public function destroy(string $id)
    {
        $designation = Designation::find($id);

        if (! $designation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Designation not found',
            ], 404);
        }

        if (! auth('api')->user()->hasRole('Super Admin')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only Super Admin can delete designations',
            ], 403);
        }

        $designationName = $designation->name;
        $designation->delete();

        $this->logActivity('DELETE', 'Designation', "Deleted designation: {$designationName}");

        return response()->json([
            'status' => 'success',
            'message' => 'Designation deleted successfully',
        ], 200);
    }

    /**
     * Get a list of designations (lightweight list).
     */
    public function getDesignationList(Request $request)
    {
        $query = Designation::active();

        if ($request->has('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        $designations = $query->orderBy('order_weight', 'desc')
            ->orderBy('name', 'asc')
            ->get(['id', 'name', 'code', 'department_id', 'level', 'order_weight']);

        return response()->json([
            'status' => 'success',
            'message' => 'Designations retrieved successfully',
            'data' => $designations,
        ], 200);
    }

    public function toggleStatus(string $id)
    {
        $designation = Designation::find($id);

        if (! $designation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Designation not found',
            ], 404);
        }

        $designation->is_active = ! $designation->is_active;
        $designation->save();

        $this->logActivity('TOGGLE_STATUS', 'Designation', "Toggled designation status: {$designation->name} (".($designation->is_active ? 'Active' : 'Inactive').')');

        return response()->json([
            'status' => 'success',
            'message' => 'Designation status updated successfully',
            'data' => [
                'id' => $designation->id,
                'is_active' => $designation->is_active,
            ],
        ], 200);
    }
}
