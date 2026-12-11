<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Centre;
use App\Services\Access\BranchScope;
use App\Services\DashboardService;
use App\Services\Settings\SettingResolver;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    use ApiResponse;

    public function __construct(private DashboardService $dashboard, private BranchScope $scope, private SettingResolver $settings) {}

    public function index(Request $request)
    {
        return $this->respond($request);
    }

    public function centre(Request $request, string $id)
    {
        $centre = Centre::findOrFail($id);
        $this->scope->ensure((int) $centre->branch_id);

        return $this->respond($request, (int) $centre->id);
    }

    private function respond(Request $request, ?int $centreId = null)
    {
        $user = $request->user();
        $branches = $this->scope->ids();
        // The rights and branches are part of the key, so a change to either is seen at once.
        $key = 'dashboard.'.md5(json_encode([$user->id, $centreId, $branches, $user->getAllPermissions()->pluck('name'), app()->getLocale()]));

        return $this->success(
            Cache::remember($key, (int) $this->settings->get('dashboard.cache_seconds'),
                fn () => json_decode(json_encode($this->dashboard->build($user, $branches, $centreId)), true)),
            'Dashboard',
        );
    }
}
