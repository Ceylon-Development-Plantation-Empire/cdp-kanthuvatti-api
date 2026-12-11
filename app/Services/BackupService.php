<?php

namespace App\Services;

use App\Services\Settings\SettingResolver;
use App\Traits\ActivityLogTrait;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * An encrypted archive of the database and the private files, kept on another machine. Keys and
 * .env are never part of it: without them the sensitive numbers in a stolen archive stay unreadable.
 */
class BackupService
{
    use ActivityLogTrait;

    public function __construct(private SettingResolver $settings, private EscalationService $escalations) {}

    /** @return string|null the stored path, or null when the backup failed (logged and escalated) */
    public function run(): ?string
    {
        return $this->guard('BACKUP', function () {
            $now = now('Asia/Kolkata');
            $name = 'backup-'.$now->format('Y-m-d-His').'.zip';

            return $this->inTemporaryFolder(function (string $folder) use ($now, $name) {
                $archive = $this->build($folder);
                $disk = $this->disk();
                $path = "daily/{$name}";
                $this->upload($disk, $path, $archive);

                // The first good backup of a month is also its monthly copy.
                if (! collect($disk->files('monthly'))->contains(fn (string $file) => str_contains($file, 'backup-'.$now->format('Y-m')))) {
                    $this->upload($disk, "monthly/{$name}", $archive);
                }
                $this->prune($disk, 'daily', (int) $this->settings->get('backup.keep_daily'));
                $this->prune($disk, 'monthly', (int) $this->settings->get('backup.keep_monthly'));

                return $path;
            });
        });
    }

    /** Loads an archive into the given database and unpacks its files into a folder. */
    public function restore(string $path, string $database, string $filesFolder): void
    {
        $this->inTemporaryFolder(function (string $folder) use ($path, $database, $filesFolder) {
            $local = "{$folder}/archive.zip";
            file_put_contents($local, $this->disk()->readStream($path) ?? throw new RuntimeException("No such backup: {$path}"));
            $zip = $this->openArchive($local);
            if (! $zip->extractTo($folder)) {
                throw new RuntimeException('The archive could not be opened. Is the backup password right?');
            }
            $zip->close();
            $this->mysql('mysql', [$database], input: "{$folder}/database.sql");
            if (is_dir("{$folder}/files")) {
                File::copyDirectory("{$folder}/files", $filesFolder);
            }
        });
        $this->logActivity('BACKUP_RESTORE', 'Backup', "Restored {$path} into {$database}");
    }

    /** Proves the newest archive can really be restored, using a throw-away database. */
    public function restoreTest(): bool
    {
        return (bool) $this->guard('RESTORE_TEST', function () {
            $latest = collect($this->disk()->files('daily'))->sort()->last() ?? throw new RuntimeException('There is no backup to test.');
            $connection = config('database.connections.'.config('database.default'));
            $scratch = config('credin.backup.scratch_database') ?: $connection['database'].'_restore_test';
            if ($scratch === $connection['database'] || ! preg_match('/^\w+$/', $scratch)) {
                throw new RuntimeException('The scratch database needs its own plain name.');
            }

            $this->mysql('mysql', ['-e', "DROP DATABASE IF EXISTS `{$scratch}`; CREATE DATABASE `{$scratch}`"]);
            try {
                $this->inTemporaryFolder(fn (string $folder) => $this->restore($latest, $scratch, "{$folder}/restored"));
                $count = trim($this->mysql('mysql', ['-N', '-e', "SELECT COUNT(*) FROM `{$scratch}`.migrations"]));
                if ((int) $count !== DB::table('migrations')->count()) {
                    throw new RuntimeException('The restored database is incomplete.');
                }
            } finally {
                $this->mysql('mysql', ['-e', "DROP DATABASE IF EXISTS `{$scratch}`"]);
            }

            return $latest;
        });
    }

    private function guard(string $event, \Closure $work): ?string
    {
        try {
            $result = $work();
            $this->logActivity("{$event}_SUCCESS", 'Backup', "{$event} succeeded: {$result}");

            return $result;
        } catch (\Throwable $e) {
            // The reason goes to the server log only; it can hold host names and paths.
            Log::error("{$event} failed: {$e->getMessage()}");
            $this->logActivity("{$event}_FAILED", 'Backup', "{$event} failed. See the server log.", level: 'error');
            $this->escalations->fire('BACKUP_FAILED', strtolower($event).':'.now('Asia/Kolkata')->toDateString(), "{$event} failed on ".now('Asia/Kolkata')->format('d-m-Y H:i'));

            return null;
        }
    }

    private function build(string $folder): string
    {
        $password = $this->password();
        $database = config('database.connections.'.config('database.default').'.database');
        $dump = "{$folder}/database.sql";
        $this->mysql('mysqldump', ['--single-transaction', '--routines', '--triggers', '--no-tablespaces', "--result-file={$dump}", $database]);
        if (! str_contains((string) file_get_contents($dump, offset: max(0, filesize($dump) - 200)), 'Dump completed')) {
            throw new RuntimeException('The database dump is incomplete.');
        }

        $archive = "{$folder}/backup.zip";
        $zip = new ZipArchive;
        $zip->open($archive, ZipArchive::CREATE) === true || throw new RuntimeException('The archive could not be created.');
        $private = Storage::disk('private');
        $files = ['database.sql' => $dump];
        foreach ($private->allFiles() as $file) {
            $files["files/{$file}"] = $private->path($file);
        }
        foreach ($files as $name => $source) {
            $zip->addFile($source, $name) && $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)
                || throw new RuntimeException("Could not add {$name} to the archive.");
        }
        $zip->close() || throw new RuntimeException('The archive could not be written.');

        // Reading every entry back proves the archive and its password.
        $check = $this->openArchive($archive);
        for ($i = 0; $i < $check->numFiles; $i++) {
            $stream = $check->getStreamIndex($i) ?: throw new RuntimeException('The archive failed its integrity check.');
            while (! feof($stream)) {
                if (fread($stream, 1 << 20) === false) {
                    throw new RuntimeException('The archive failed its integrity check.');
                }
            }
            fclose($stream);
        }
        $check->numFiles === count($files) || throw new RuntimeException('Files are missing from the archive.');
        $check->close();

        return $archive;
    }

    private function openArchive(string $path): ZipArchive
    {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CHECKCONS) === true || throw new RuntimeException('The archive is damaged.');
        $zip->setPassword($this->password());

        return $zip;
    }

    private function password(): string
    {
        return config('credin.backup.password') ?: throw new RuntimeException('CREDIN_BACKUP_PASSWORD is not set.');
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('credin.backup.disk'));
    }

    private function upload(Filesystem $disk, string $path, string $archive): void
    {
        $stream = fopen($archive, 'r');
        $stored = $disk->writeStream($path, $stream);
        is_resource($stream) && fclose($stream);
        if ($stored === false || $disk->size($path) !== filesize($archive)) {
            throw new RuntimeException('The upload did not arrive complete.');
        }
    }

    private function prune(Filesystem $disk, string $folder, int $keep): void
    {
        $disk->delete(collect($disk->files($folder))->sortDesc()->slice($keep)->values()->all());
    }

    /** The password travels in the environment, never on the command line. */
    private function mysql(string $program, array $arguments, ?string $input = null): string
    {
        $c = config('database.connections.'.config('database.default'));
        $handle = $input ? fopen($input, 'r') : null;
        $result = Process::timeout(3600)->env(['MYSQL_PWD' => (string) $c['password']])->input($handle)->run([
            config("credin.backup.{$program}"), "--host={$c['host']}", "--port={$c['port']}", "--user={$c['username']}", '--default-character-set=utf8mb4', ...$arguments,
        ]);
        is_resource($handle) && fclose($handle);
        if ($result->failed()) {
            throw new RuntimeException("{$program} failed: ".$result->errorOutput());
        }

        return $result->output();
    }

    private function inTemporaryFolder(\Closure $work): mixed
    {
        $folder = storage_path('app/backup-tmp/'.bin2hex(random_bytes(8)));
        File::makeDirectory($folder, 0700, true);
        try {
            return $work($folder);
        } finally {
            File::deleteDirectory($folder);
        }
    }
}
