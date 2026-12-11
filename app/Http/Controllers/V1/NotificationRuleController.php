<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Mail\EscalationMail;
use App\Models\NotificationRule;
use App\Services\EscalationService;
use App\Services\Settings\SettingResolver;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NotificationRuleController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public static function middleware(): array
    {
        return [new Middleware('permission:notifications.configure')];
    }

    public function index()
    {
        return $this->success(NotificationRule::with('recipients')->orderBy('id')->get(), 'Notification rules retrieved');
    }

    public function store(Request $request, SettingResolver $settings)
    {
        return $this->save(new NotificationRule, $request, $settings);
    }

    public function update(Request $request, SettingResolver $settings, string $id)
    {
        return $this->save(NotificationRule::findOrFail($id), $request, $settings);
    }

    public function pending(EscalationService $escalations)
    {
        return $this->success($escalations->pending()->map(fn (array $r) => [
            'rule' => $r['rule']->name, 'event_key' => $r['rule']->event_key, 'record' => $r['key'], 'subject' => $r['subject'],
            'branch_id' => $r['branch_id'], 'since' => $r['since']->toDateString(),
        ]), 'Pending escalations retrieved');
    }

    public function deliveries(Request $request)
    {
        return $this->success(DB::table('notification_deliveries')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('id')->paginate(min($request->integer('per_page', 50), 200)), 'Deliveries retrieved');
    }

    public function testEmail(Request $request)
    {
        $email = $request->validate(['email' => ['required', 'email']])['email'];
        try {
            Mail::to($email)->send(new EscalationMail('Test email', now()->format('d-m-Y H:i'), ['en', 'ta']));
        } catch (\Throwable $e) {
            report($e);
            abort(502, 'The test email could not be sent. Check the mail settings.');
        }
        $this->logActivity('TEST_EMAIL', 'Notification', 'Sent a test email', ['to' => $email]);

        return $this->success(message: 'Test email sent');
    }

    private function save(NotificationRule $rule, Request $request, SettingResolver $settings)
    {
        $data = $request->validate([
            'event_key' => ['required', Rule::in(EscalationService::EVENTS)],
            'name' => ['required', 'string', 'max:150'],
            'offset_working_days' => ['required', 'integer', 'min:0', 'max:365'],
            'repeat_working_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'is_active' => ['required', 'boolean'],
            'recipients' => ['required', 'array', 'min:1', 'max:50'],
            'recipients.*.recipient_type' => ['required', Rule::in(['permission', 'role', 'user', 'reporting_manager_of', 'record_owner', 'email'])],
            'recipients.*.value' => ['nullable', 'string', 'max:191'],
        ]);

        // A value must point at something that exists. Typed addresses come from the saved list.
        foreach ($data['recipients'] as $i => $r) {
            $value = $r['value'] ?? null;
            $ok = match ($r['recipient_type']) {
                'permission' => $value === null || DB::table('permissions')->where('name', $value)->exists(),
                'role' => DB::table('roles')->where('name', $value)->exists(),
                'user' => DB::table('users')->where('id', $value)->exists(),
                'reporting_manager_of' => $value === null || DB::table('users')->where('id', $value)->exists(),
                'record_owner' => $value === null,
                'email' => in_array($value, $settings->get('notifications.emails'), true),
            };
            if (! $ok) {
                throw ValidationException::withMessages(["recipients.{$i}.value" => 'This recipient is not valid.']);
            }
        }

        $old = $rule->exists ? $rule->load('recipients')->toArray() : null;
        DB::transaction(function () use ($rule, $data) {
            $rule->fill(collect($data)->except('recipients')->all())->save();
            $rule->recipients()->delete();
            $rule->recipients()->createMany($data['recipients']);
        });
        $this->logActivity($old ? 'UPDATE' : 'CREATE', 'NotificationRule', "Saved notification rule: {$rule->name}", ['old' => $old, 'new' => $data]);

        return $this->success($rule->load('recipients'), 'Notification rule saved', $old ? 200 : 201);
    }
}
