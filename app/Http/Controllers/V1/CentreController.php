<?php

namespace App\Http\Controllers\V1;

use App\Exceptions\RuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ChangeLeaderRequest;
use App\Http\Requests\CreateCentreRequest;
use App\Http\Requests\UpdateCentreRequest;
use App\Models\Branch;
use App\Models\Centre;
use App\Models\Member;
use App\Services\CustomValues;
use App\Services\LeadershipService;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class CentreController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Centre Index', only: ['index', 'show', 'getCentreList', 'leaders']),
            new Middleware('permission:Centre Create', only: ['store', 'nextCode']),
            new Middleware('permission:Centre Update', only: ['update']),
            new Middleware('permission:Centre Delete', only: ['destroy']),
            new Middleware('permission:Centre Toggle Status', only: ['toggleStatus']),
            new Middleware('permission:Centre Change Leader', only: ['changeLeader']),
        ];
    }

    public function index(Request $request, CustomValues $custom)
    {
        try {
            $query = Centre::query();
            foreach (['branch_id', 'meeting_day', 'field_officer_id', 'territory_id'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->filled('search')) {
                $query->where(fn ($q) => $q->whereAny(['code', 'name'], 'like', "%{$request->search}%"));
            }
            $custom->filter($query, 'centre', $request->input('cf'));
            $centres = $query->with(['branch:id,name,code', 'territory:id,name_en,name_ta'])->withCount('memberGroups')->orderBy('code')->paginate(min($request->integer('per_page', 15), 100));
            $custom->presentList($centres->getCollection());

            return response()->json(['status' => 'success', 'message' => 'Centres retrieved successfully', 'data' => $centres], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve centres',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(CreateCentreRequest $request, CustomValues $custom)
    {
        try {
            $data = $request->validated();
            $centre = DB::transaction(function () use ($data, $request, $custom) {
                $centre = Centre::create($data);
                $custom->save('centre', $centre, $request->input('custom_fields'), $request->user()->id);

                return $centre;
            });
            $this->logActivity('CREATE', 'Centre', "Created centre: {$centre->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Centre created successfully', 'data' => $this->present($centre, $custom)], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create centre',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id, CustomValues $custom)
    {
        try {
            $centre = Centre::find($id);
            if (! $centre) {
                return response()->json(['status' => 'error', 'message' => 'Centre not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Centre retrieved successfully', 'data' => $this->present($centre, $custom)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve centre',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(UpdateCentreRequest $request, string $id, CustomValues $custom)
    {
        try {
            $centre = Centre::find($id);
            if (! $centre) {
                return response()->json(['status' => 'error', 'message' => 'Centre not found'], 404);
            }

            $data = $request->validated();
            if (isset($data['branch_id']) && (int) $data['branch_id'] !== $centre->branch_id && $centre->memberGroups()->exists()) {
                throw new RuleException('A centre with groups cannot move to another branch.', 'branch_id');
            }
            DB::transaction(function () use ($centre, $data, $request, $custom) {
                $centre->update($data);
                $custom->save('centre', $centre, $request->input('custom_fields'), $request->user()->id);
            });
            $this->logActivity('UPDATE', 'Centre', "Updated centre: {$centre->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Centre updated successfully', 'data' => $this->present($centre, $custom)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update centre',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete centres'], 403);
            }

            $centre = Centre::find($id);
            if (! $centre) {
                return response()->json(['status' => 'error', 'message' => 'Centre not found'], 404);
            }

            if ($groups = $centre->memberGroups()->count()) {
                return response()->json(['status' => 'error', 'message' => "Centre has {$groups} groups"], 422);
            }
            if ($terms = $centre->memberships()->count()) {
                return response()->json(['status' => 'error', 'message' => "Centre has {$terms} leader records"], 422);
            }
            $centre->delete();
            $this->logActivity('DELETE', 'Centre', "Deleted centre: {$centre->code}");

            return response()->json(['status' => 'success', 'message' => 'Centre deleted successfully'], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete centre',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $centre = Centre::find($id);
            if (! $centre) {
                return response()->json(['status' => 'error', 'message' => 'Centre not found'], 404);
            }

            $centre->is_active = ! $centre->is_active;
            $centre->save();
            $this->logActivity('TOGGLE_STATUS', 'Centre', "Toggled centre status: {$centre->code}");

            return response()->json(['status' => 'success', 'message' => 'Centre status updated successfully', 'data' => $centre->only('id', 'is_active')], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle centre status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function getCentreList(Request $request)
    {
        try {
            $centres = Centre::where('is_active', true)
                ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->input('branch_id')))
                ->orderBy('code')->get(['id', 'branch_id', 'code', 'name', 'meeting_day']);

            return response()->json(['status' => 'success', 'message' => 'Centres retrieved successfully', 'data' => $centres], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve centres',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function nextCode(Request $request)
    {
        try {
            $parent = Branch::find($request->input('branch_id'));
            if (! $parent) {
                return response()->json(['status' => 'error', 'message' => 'Branch not found'], 404);
            }
            $n = 0;
            do {
                $code = sprintf('%sC%02d', $parent->code, ++$n);
            } while (Centre::where('code', $code)->exists());

            return response()->json(['status' => 'success', 'message' => 'Code suggested successfully', 'data' => ['code' => $code]], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to suggest a centre code',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function leaders(string $id, LeadershipService $leadership)
    {
        try {
            $centre = Centre::find($id);
            if (! $centre) {
                return response()->json(['status' => 'error', 'message' => 'Centre not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Leaders retrieved successfully', 'data' => $leadership->terms($centre)], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve leaders',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function changeLeader(ChangeLeaderRequest $request, string $id, LeadershipService $leadership)
    {
        try {
            $centre = Centre::find($id);
            if (! $centre) {
                return response()->json(['status' => 'error', 'message' => 'Centre not found'], 404);
            }

            $data = $request->validated();
            $member = Member::findOrFail($data['member_id']);
            $leadership->change($centre, $member, $data['role'], $data['from_date'], $data['reason'], $request->user()->id);
            $this->logActivity('UPDATE', 'Centre', "Changed {$data['role']} of centre: {$centre->code}", $data);

            return response()->json(['status' => 'success', 'message' => 'Leader changed successfully', 'data' => $leadership->terms($centre)], 200);
        } catch (RuleException $e) {
            return $e->respond();
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to change leader',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    private function present(Centre $centre, CustomValues $custom): Centre
    {
        $centre->load(['branch:id,name,code', 'territory:id,name_en,name_ta', 'fieldOfficer:id,full_name,employee_code'])->loadCount('memberGroups');
        $centre->setAttribute('custom_fields', $custom->present($centre));

        return $centre;
    }
}
