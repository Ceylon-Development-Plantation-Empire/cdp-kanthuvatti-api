<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\LoanExtension;
use App\Models\NotificationDelivery;
use App\Models\NotificationRule;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\StepNotification;
use App\Services\Sms\DltSmsGateway;
use App\Services\Sms\LogSmsGateway;
use App\Services\Sms\SmsGateway;
use App\Support\Status;
use App\Support\WorkingDays;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Sends what a notification rule says, over the channels the rule picks, and records each send.
 * A target is [ref, user (for in-app), phone, email]; a channel with nothing to reach is left out.
 */
class Notifier
{
    /** The notices of the approval cycle. The person who acted is not told. */
    public function workflow(string $event, Model $record, Model $happened, ?User $actor, ?string $waitingFor, string $title): void
    {
        [$type, $what] = match (true) {
            $record instanceof LoanExtension => ['extension', $record->loan->loan_no],
            $record instanceof Loan => ['loan', $record->loan_no],
            default => ['member', "{$record->member_no} {$record->name_ta}"],
        };
        $maker = $record->events()->where('event', 'created')->value('user_id');
        $by = $actor->name ?? 'System';
        $told = []; // two rules may reach one person: once per channel is enough

        foreach (NotificationRule::where(['event_key' => $event, 'is_active' => true])->with('permission')->get() as $rule) {
            $targets = array_values(array_filter(
                $this->targets($rule, $maker, $waitingFor),
                fn (array $target) => (! $actor || $target['user']?->id !== $actor->id)
                    // Approving an extension needs its own permission as well as the level's.
                    && ! ($record instanceof LoanExtension && $record->status === Status::IN_APPROVAL && $event === 'workflow_waiting'
                        && $target['user'] && ! $target['user']->can('Loan Extension Approve')),
            ));
            $this->send(
                $rule, "{$type}:{$record->getKey()}:event:{$happened->id}", "{$title}: {$what} (by {$by}).", $targets,
                fn () => new StepNotification($record, $title, $by), $told,
            );
        }
    }

    /**
     * @param  ?int  $ownerId  the user who made or looks after the record
     * @param  ?string  $permission  who can do the waiting step, used when the rule names none of its own
     */
    public function targets(NotificationRule $rule, ?int $ownerId, ?string $permission): array
    {
        if ($rule->recipient_type === 'email') {
            return [['ref' => (string) $rule->recipient_email, 'user' => null, 'phone' => null, 'email' => $rule->recipient_email]];
        }
        $owner = $ownerId ? User::with('employee')->find($ownerId) : null;
        $users = match ($rule->recipient_type) {
            'record_owner' => collect([$owner]),
            'reporting_manager' => User::where('employee_id', $owner?->employee?->reporting_manager_id ?? 0)->get(),
            'permission' => ($holders = $rule->permission ?? Permission::where('name', $permission)->where('guard_name', 'api')->first())
                ? User::permission($holders)->get() : collect(),
            default => collect(),
        };

        return $users->filter(fn (?User $u) => $u?->is_active)->map(fn (User $u) => [
            'ref' => "user:{$u->id}", 'user' => $u, 'phone' => $u->employee?->phone_primary, 'email' => $u->email,
        ])->values()->all();
    }

    /**
     * @param  Closure(): Notification  $inApp
     * @param  array<string, true>  $told  "ref|channel" already reached about this, which is skipped
     * @return int how many were sent
     */
    public function send(NotificationRule $rule, string $key, string $message, array $targets, Closure $inApp, array &$told = []): int
    {
        $sent = 0;
        $sms = in_array('sms', $rule->channels, true) ? $this->smsGateway() : null;
        foreach ($targets as $target) {
            foreach ($rule->channels as $channel) {
                $send = match (true) {
                    $channel === 'database' && $target['user'] !== null => function () use ($target, $inApp) {
                        $target['user']->notify($inApp());

                        return null;
                    },
                    $channel === 'sms' && $sms !== null && filled($target['phone']) => fn () => $sms->send($target['phone'], $rule->event_key, $message),
                    $channel === 'mail' && filled($target['email']) => function () use ($target, $message, $rule) {
                        Mail::raw($message, fn ($mail) => $mail->to($target['email'])->subject($rule->name));

                        return null;
                    },
                    default => null,
                };
                if ($send && ! isset($told["{$target['ref']}|{$channel}"])) {
                    $told["{$target['ref']}|{$channel}"] = true;
                    $sent += $this->once($rule, $key, $channel, $target['ref'], $send);
                }
            }
        }

        return $sent;
    }

    /**
     * One row per rule, record, person and channel. It is sent again only after a failure, or when the
     * rule repeats and that many working days have passed.
     *
     * @param  Closure(): ?string  $send  returns why it failed, or null
     */
    private function once(NotificationRule $rule, string $key, string $channel, string $recipient, Closure $send): int
    {
        $delivery = NotificationDelivery::firstOrNew([
            'notification_rule_id' => $rule->id, 'record_key' => $key, 'channel' => $channel, 'recipient' => $recipient,
        ]);
        if ($delivery->status === 'sent') {
            $last = $delivery->sent_at->timezone('Asia/Kolkata')->toDateString();
            if ($rule->repeat_working_days === null || WorkingDays::between($last, Backdate::today()) < $rule->repeat_working_days) {
                return 0;
            }
        }
        try {
            $error = $send();
        } catch (\Throwable $e) {
            report($e);
            $error = class_basename($e); // the full message can carry server details
        }
        $delivery->fill([
            'status' => $error ? 'failed' : 'sent', 'error' => $error ? Str::limit($error, 190) : null, 'sent_at' => $error ? null : now(),
        ])->save();

        return $error ? 0 : 1;
    }

    private function smsGateway(): ?SmsGateway
    {
        return match (Setting::get('notifications.sms_driver')) {
            'log' => new LogSmsGateway,
            'dlt' => new DltSmsGateway,
            default => null,
        };
    }
}
