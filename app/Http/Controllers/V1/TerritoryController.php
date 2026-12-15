<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateTerritoryRequest;
use App\Http\Requests\UpdateTerritoryRequest;
use App\Models\Centre;
use App\Models\Member;
use App\Models\Territory;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class TerritoryController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Territory Index', only: ['index', 'show', 'getTerritoryList']),
            new Middleware('permission:Territory Create', only: ['store']),
            new Middleware('permission:Territory Update', only: ['update']),
            new Middleware('permission:Territory Delete', only: ['destroy']),
            new Middleware('permission:Territory Toggle Status', only: ['toggleStatus']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = Territory::query();
            foreach (['level', 'parent_id', 'province_id'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->filled('search')) {
                $query->search($request->search);
            }
            $territories = $query->with('parent:id,level,name_en,name_ta')->orderBy('name_en')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Territories retrieved successfully', 'data' => $territories], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve territories',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(CreateTerritoryRequest $request)
    {
        try {
            $data = $request->validated();
            $territory = Territory::create($data);
            $this->logActivity('CREATE', 'Territory', "Created territory: {$territory->name_en}", $data);

            return response()->json(['status' => 'success', 'message' => 'Territory created successfully', 'data' => $territory], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create territory',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id)
    {
        try {
            $territory = Territory::find($id);
            if (! $territory) {
                return response()->json(['status' => 'error', 'message' => 'Territory not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Territory retrieved successfully', 'data' => $territory->load('parent:id,level,name_en,name_ta')], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve territory',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateTerritoryRequest $request, string $id)
    {
        try {
            $territory = Territory::find($id);
            if (! $territory) {
                return response()->json(['status' => 'error', 'message' => 'Territory not found'], 404);
            }

            $data = $request->validated();
            $territory->update($data);
            $this->logActivity('UPDATE', 'Territory', "Updated territory: {$territory->name_en}", $data);

            return response()->json(['status' => 'success', 'message' => 'Territory updated successfully', 'data' => $territory], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update territory',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete territories'], 403);
            }

            $territory = Territory::find($id);
            if (! $territory) {
                return response()->json(['status' => 'error', 'message' => 'Territory not found'], 404);
            }

            if ($children = $territory->children()->count()) {
                return response()->json(['status' => 'error', 'message' => "Territory has {$children} places under it"], 422);
            }
            if ($centres = Centre::where('territory_id', $territory->id)->count()) {
                return response()->json(['status' => 'error', 'message' => "Territory has {$centres} centres"], 422);
            }
            if ($members = Member::withTrashed()->where('territory_id', $territory->id)->count()) {
                return response()->json(['status' => 'error', 'message' => "Territory has {$members} members"], 422);
            }
            $territory->delete();
            $this->logActivity('DELETE', 'Territory', "Deleted territory: {$territory->name_en}");

            return response()->json(['status' => 'success', 'message' => 'Territory deleted successfully'], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete territory',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $territory = Territory::find($id);
            if (! $territory) {
                return response()->json(['status' => 'error', 'message' => 'Territory not found'], 404);
            }

            $territory->is_active = ! $territory->is_active;
            $territory->save();
            $this->logActivity('TOGGLE_STATUS', 'Territory', "Toggled territory status: {$territory->name_en}");

            return response()->json(['status' => 'success', 'message' => 'Territory status updated successfully', 'data' => $territory->only('id', 'is_active')], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle territory status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function getTerritoryList(Request $request)
    {
        try {
            $level = $request->input('level', 'district');
            if ($level === 'village' && ! $request->filled('parent_id')) {
                return response()->json(['status' => 'error', 'message' => 'Choose a block or taluk to list villages'], 422);
            }
            $territories = Territory::where('level', $level)->where('is_active', true)
                ->when($request->filled('parent_id'), fn ($q) => $q->where('parent_id', $request->parent_id))
                ->orderBy('name_en')
                ->get(['id', 'parent_id', 'level', 'code', 'name_en', 'name_ta']);

            return response()->json(['status' => 'success', 'message' => 'Territories retrieved successfully', 'data' => $territories], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve territories',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
