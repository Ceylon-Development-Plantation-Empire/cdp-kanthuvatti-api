<?php

namespace Database\Seeders;

use App\Models\NotificationRule;
use Illuminate\Database\Seeder;

/** The starting rules. One that exists for the same event and recipient is left as staff have it. */
class NotificationRuleSeeder extends Seeder
{
    public function run(): void
    {
        // event, recipient, name
        foreach ([
            ['workflow_waiting', 'permission', 'Waiting for your approval'],
            ['workflow_on_hold', 'permission', 'Put on hold: you may ask to reopen'],
            ['workflow_on_hold', 'record_owner', 'Your record was put on hold'],
            ['workflow_reopened', 'record_owner', 'Your record was reopened'],
            ['workflow_reopen_refused', 'record_owner', 'Reopening your record was refused'],
            ['workflow_rejected', 'record_owner', 'Your record was rejected'],
            ['workflow_approved', 'record_owner', 'Your record was approved'],
        ] as [$event, $recipient, $name]) {
            $this->rule($event, $recipient, ['name' => $name, 'channels' => ['database']]);
        }

        // Nobody acted, so it stays off until staff want to hear of it.
        $this->rule('workflow_auto_rejected', 'record_owner', ['name' => 'Your held record was rejected automatically', 'channels' => ['database'], 'is_active' => false]);

        // These reach members by SMS, so they stay off until somebody switches them on.
        $members = ['channels' => ['sms', 'database'], 'is_active' => false];
        $this->rule('installment_due', 'record_owner', $members + ['name' => 'Instalment due reminder', 'offset_working_days' => 1]);
        $this->rule('installment_overdue', 'record_owner', $members + ['name' => 'Instalment overdue reminder', 'repeat_working_days' => 6]);
    }

    private function rule(string $event, string $recipient, array $values): void
    {
        NotificationRule::firstOrCreate(['event_key' => $event, 'recipient_type' => $recipient], $values);
    }
}
