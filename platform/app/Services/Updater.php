<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Sleep;

/** After a new zip was extracted, brings the database up to date by itself, because many hosts give no Terminal. */
class Updater
{
    public function __construct(private BackupService $backups) {}

    /** The zip holds bootstrap/version.txt. A developer's copy has none, so there nothing happens by itself. */
    public static function waiting(): bool
    {
        $new = (string) @file_get_contents(app()->bootstrapPath('version.txt'));

        return $new !== '' && $new !== @file_get_contents(self::done());
    }

    /**
     * Visitors who arrive meanwhile wait a moment, and then usually see the finished site. No longer than that:
     * with much data the backup takes a while, and a crowd at this door would keep the whole server busy.
     *
     * @return bool false while somebody else is still at it
     */
    public function run(int $patience = 5): bool
    {
        $lock = fopen(storage_path('framework/update.lock'), 'c');
        for ($waits = 0; ! flock($lock, LOCK_EX | LOCK_NB); $waits++) {
            if ($waits === $patience * 5) {
                fclose($lock);

                return false;
            }
            Sleep::for(200)->milliseconds();
        }
        try {
            if (! self::waiting()) {
                return true;
            }
            ignore_user_abort(true);
            set_time_limit(300);
            if ($this->changes()) {
                // If the change fails, every visit tries again. That must not push the older backups out.
                $newest = $this->backups->files()[0] ?? null;
                if (! $newest || filemtime($newest) < time() - 3600) {
                    $this->backups->run();
                }
                Artisan::call('migrate', ['--force' => true]);
            }
            file_put_contents(self::done(), file_get_contents(app()->bootstrapPath('version.txt')));

            return true;
        } finally {
            fclose($lock);
        }
    }

    /** @return list<string> changes to the database that this site does not have yet */
    private function changes(): array
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]);

        return array_values(array_diff(array_keys($files), $migrator->getRepository()->getRan()));
    }

    private static function done(): string
    {
        return app()->bootstrapPath('cache/database.txt');
    }
}
