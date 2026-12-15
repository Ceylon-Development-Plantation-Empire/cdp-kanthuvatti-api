<?php

namespace App\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Kanthuvatti's scheduled jobs. The kit's provider list is a kit file, so this provider is discovered
 * through the small local package in packages/kanthuvatti-provider.
 *
 * The server needs one cron line: * * * * * php artisan schedule:run
 */
class KanthuvattiServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('notifications:run')->timezone('Asia/Kolkata')->hourly()->withoutOverlapping();
            $schedule->command('workflow:auto-reject')->timezone('Asia/Kolkata')->dailyAt('00:30')->withoutOverlapping();
        });
    }
}
