<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;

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

    /** Visitors who arrive meanwhile wait at the lock, and then see the finished site. */
    public function run(): void
    {
        $lock = fopen(storage_path('framework/update.lock'), 'c');
        flock($lock, LOCK_EX);
        try {
            if (! self::waiting()) {
                return;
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
