<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;

class Backup extends Command
{
    protected $signature = 'bingwa:backup';

    protected $description = 'Save the database to storage/app/backups and keep the newest 14';

    public function handle(BackupService $backups): int
    {
        $file = $backups->run();
        $this->info('Saved '.$file.' ('.number_format(filesize($file) / 1024).' KB).');

        return self::SUCCESS;
    }
}
