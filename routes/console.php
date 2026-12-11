<?php

use Illuminate\Support\Facades\Schedule;

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Cron on the server (every minute):  * * * * * cd /path/to/api && php artisan schedule:run >> /dev/null 2>&1
Artisan::command('notifications:escalate', function (App\Services\EscalationService $escalations) {
    $this->info("Deliveries: {$escalations->run()}");
})->purpose('Send the reminders that notification rules call for');

Schedule::command('notifications:escalate')->hourly()->withoutOverlapping()
    ->when(fn () => now('Asia/Kolkata')->hour === (int) app(App\Services\Settings\SettingResolver::class)->get('notifications.run_hour'));

