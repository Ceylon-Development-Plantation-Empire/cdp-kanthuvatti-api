<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\EscalationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/** Scheduled hourly by KanthuvattiServiceProvider; it works only in the hour of the setting. */
class RunNotifications extends Command
{
    protected $signature = 'notifications:run {--force : run whatever the hour}';

    protected $description = 'Send the reminders of the notification rules';

    public function handle(EscalationService $escalations): int
    {
        $hour = (int) Setting::get('notifications.run_hour');
        if (! $this->option('force') && Carbon::now('Asia/Kolkata')->hour !== $hour) {
            $this->info("Not the hour: reminders go out at {$hour}:00 India time.");

            return self::SUCCESS;
        }
        $this->info("Sent {$escalations->run()} reminders.");

        return self::SUCCESS;
    }
}
