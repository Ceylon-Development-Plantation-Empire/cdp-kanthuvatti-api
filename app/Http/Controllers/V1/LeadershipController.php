<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Centre;
use App\Models\Group;
use App\Models\Member;
use App\Services\LeadershipService;
use App\Services\Settings\SettingResolver;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class LeadershipController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public function __construct(private LeadershipService $leadership, private SettingResolver $settings) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:groups.view', only: ['group', 'groupAsOf']),
            new Middleware('permission:centres.view', only: ['centre']),
            new Middleware('permission:groups.leadership.manage', only: ['changeGroup', 'changeCentre']),
        ];
    }

    public function group(string $id)
    {
        return $this->success($this->leadership->terms(Group::findOrFail($id)), 'Leadership retrieved');
    }

    public function groupAsOf(Request $request, string $id)
    {
        $date = $request->validate(['date' => ['required', 'date_format:Y-m-d']])['date'];

        return $this->success($this->leadership->terms(Group::findOrFail($id), Carbon::parse($date)), 'Leadership retrieved');
    }

    public function centre(string $id)
    {
        return $this->success($this->leadership->terms(Centre::findOrFail($id)), 'Leadership retrieved');
    }

    public function changeGroup(Request $request, string $id)
    {
        return $this->change($request, Group::findOrFail($id));
    }

    public function changeCentre(Request $request, string $id)
    {
        return $this->change($request, Centre::findOrFail($id));
    }

    private function change(Request $request, Group|Centre $body)
    {
        $data = $request->validate([
            'member_id' => ['required', 'integer'],
            'role' => ['required', Rule::in($this->settings->get('leadership.roles', ['branch_id' => $body->branch_id]))],
            'effective_from' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $member = Member::findOrFail($data['member_id']);
        $this->leadership->change($body, $member, $data['role'], Carbon::parse($data['effective_from']), $data['reason'], $request->user()->id);
        $what = class_basename($body);
        $this->logActivity('CHANGE_LEADER', $what, "Changed {$what} {$data['role']}: {$body->code} to {$member->member_no}", $data);

        return $this->success($this->leadership->terms($body), 'Leader changed');
    }
}
