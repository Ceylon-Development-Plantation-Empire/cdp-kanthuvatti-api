<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Cron on the server (every minute):  * * * * * cd /path/to/api && php artisan schedule:run >> /dev/null 2>&1
Artisan::command('notifications:escalate', function (App\Services\EscalationService $escalations) {
    $this->info("Deliveries: {$escalations->run()}");
})->purpose('Send the reminders that notification rules call for');

Schedule::command('notifications:escalate')->hourly()->withoutOverlapping()
    ->when(fn () => now('Asia/Kolkata')->hour === (int) app(App\Services\Settings\SettingResolver::class)->get('notifications.run_hour'));

$setting = fn (string $key) => app(App\Services\Settings\SettingResolver::class)->get($key);

Artisan::command('backup:run', function (App\Services\BackupService $backups) {
    $path = $backups->run();
    $path ? $this->info("Stored {$path}") : $this->error('Backup failed.');

    return $path ? 0 : 1;
})->purpose('Back up the database and private files to the backup disk');

Artisan::command('backup:restore {path : e.g. daily/backup-2026-12-01-010000.zip} {--database= : database to load into} {--files= : folder for the private files} {--force : allow overwriting the live database}', function (App\Services\BackupService $backups) {
    $live = config('database.connections.'.config('database.default').'.database');
    $database = $this->option('database') ?: $this->fail('Say which database to restore into with --database.');
    if ($database === $live && ! $this->option('force')) {
        $this->fail('That is the live database. Add --force only if you mean to overwrite it.');
    }
    $files = $this->option('files') ?: storage_path('app/restore/'.now()->format('Ymd-His'));
    $backups->restore($this->argument('path'), $database, $files);
    $this->info("Database restored into {$database}; files in {$files}");
})->purpose('Restore a backup');

Artisan::command('backup:restore-test', function (App\Services\BackupService $backups) {
    return $backups->restoreTest() ? 0 : 1;
})->purpose('Restore the newest backup into a scratch database and check it');

Schedule::command('backup:run')->hourly()->withoutOverlapping()
    ->when(fn () => now('Asia/Kolkata')->hour === $setting('backup.run_hour'));
// An hour after that day's backup.
Schedule::command('backup:restore-test')->hourly()->withoutOverlapping()
    ->when(fn () => now('Asia/Kolkata')->day === $setting('backup.restore_test_day') && now('Asia/Kolkata')->hour === ($setting('backup.run_hour') + 1) % 24);
