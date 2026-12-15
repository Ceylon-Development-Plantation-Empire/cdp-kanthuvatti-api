<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveNotificationRuleRequest;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use App\Traits\ActivityLogTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class NotificationRuleController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:Notification Rule Index', only: ['index', 'show', 'deliveries']),
            new Middleware('permission:Notification Rule Create', only: ['store']),
            new Middleware('permission:Notification Rule Update', only: ['update']),
            new Middleware('permission:Notification Rule Delete', only: ['destroy']),
            new Middleware('permission:Notification Rule Toggle Status', only: ['toggleStatus']),
        ];
    }

    public function index(Request $request)
    {
        try {
            $query = NotificationRule::with('permission:id,name');
            if ($request->filled('event_key')) {
                $query->where('event_key', $request->event_key);
            }
            $rules = $query->orderBy('event_key')->orderBy('id')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Notification rules retrieved successfully', 'data' => $rules], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve notification rules',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function deliveries(Request $request)
    {
        try {
            $query = NotificationDelivery::with('rule:id,event_key,name');
            foreach (['notification_rule_id', 'status', 'channel'] as $column) {
                if ($request->filled($column)) {
                    $query->where($column, $request->input($column));
                }
            }
            $deliveries = $query->orderByDesc('id')->paginate(min($request->integer('per_page', 15), 100));

            return response()->json(['status' => 'success', 'message' => 'Deliveries retrieved successfully', 'data' => $deliveries], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve deliveries',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function store(SaveNotificationRuleRequest $request)
    {
        try {
            $rule = NotificationRule::create($request->validated());
            $this->logActivity('CREATE', 'NotificationRule', "Created notification rule: {$rule->name}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Notification rule created successfully', 'data' => $rule->fresh()], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create notification rule',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function show(string $id)
    {
        try {
            $rule = NotificationRule::with('permission:id,name')->find($id);
            if (! $rule) {
                return response()->json(['status' => 'error', 'message' => 'Notification rule not found'], 404);
            }

            return response()->json(['status' => 'success', 'message' => 'Notification rule retrieved successfully', 'data' => $rule], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve notification rule',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function update(SaveNotificationRuleRequest $request, string $id)
    {
        try {
            $rule = NotificationRule::find($id);
            if (! $rule) {
                return response()->json(['status' => 'error', 'message' => 'Notification rule not found'], 404);
            }
            $rule->update($request->validated());
            $this->logActivity('UPDATE', 'NotificationRule', "Updated notification rule: {$rule->name}", $request->validated());

            return response()->json(['status' => 'success', 'message' => 'Notification rule updated successfully', 'data' => $rule], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update notification rule',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            // Layer 2 (spec 5F): the route permission is not enough for this action.
            if (! auth('api')->user()->hasRole('Super Admin')) {
                return response()->json(['status' => 'error', 'message' => 'Only Super Admin can delete notification rules'], 403);
            }

            $rule = NotificationRule::find($id);
            if (! $rule) {
                return response()->json(['status' => 'error', 'message' => 'Notification rule not found'], 404);
            }
            $rule->delete();
            $this->logActivity('DELETE', 'NotificationRule', "Deleted notification rule: {$rule->name}");

            return response()->json(['status' => 'success', 'message' => 'Notification rule deleted successfully'], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete notification rule',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }

    public function toggleStatus(string $id)
    {
        try {
            $rule = NotificationRule::find($id);
            if (! $rule) {
                return response()->json(['status' => 'error', 'message' => 'Notification rule not found'], 404);
            }
            $rule->update(['is_active' => ! $rule->is_active]);
            $this->logActivity('UPDATE', 'NotificationRule', "Changed status of notification rule: {$rule->name}", ['is_active' => $rule->is_active]);

            return response()->json(['status' => 'success', 'message' => 'Notification rule status updated successfully', 'data' => $rule], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to change notification rule status',
                'error' => config('app.debug') ? $th->getMessage() : 'Internal server error',
            ], 500);
        }
    }
}
