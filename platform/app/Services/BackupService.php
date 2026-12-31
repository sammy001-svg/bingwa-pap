<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Pdo\Mysql;
use RuntimeException;

/** Writes the database to a .sql.gz file that phpMyAdmin can import. Uses only PHP, because many hosts block mysqldump. */
class BackupService
{
    public const KEEP = 14;

    /** Short-lived data: the table is saved, its rows are not. */
    private const EMPTY = ['sessions', 'cache', 'cache_locks', 'otp_codes', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'];

    public function __construct(private ?string $folder = null)
    {
        $this->folder ??= storage_path('app/backups');
    }

    public function run(): string
    {
        if (! is_dir($this->folder) && ! mkdir($this->folder, 0700, true)) {
            throw new RuntimeException("Cannot create $this->folder.");
        }

        $file = $this->folder.'/bingwa-pap-'.now('Africa/Nairobi')->format('Y-m-d-His').'.sql.gz';
        $part = $file.'.part';
        $zip = gzopen($part, 'wb6') ?: throw new RuntimeException("Cannot write to $this->folder.");
        chmod($part, 0600);

        try {
            // One transaction, so every table is read as it was at the same moment.
            DB::transaction(function () use ($zip) {
                $this->write($zip, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
                foreach (DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'") as $row) {
                    $this->table($zip, array_values((array) $row)[0]);
                }
                $this->write($zip, "SET FOREIGN_KEY_CHECKS=1;\n-- complete\n");
            });
            if (! gzclose($zip) || ! rename($part, $file)) {
                throw new RuntimeException('The backup could not be finished.');
            }
        } catch (\Throwable $e) {
            is_resource($zip) && gzclose($zip);
            @unlink($part);
            throw $e;
        }

        foreach (array_slice($this->files(), self::KEEP) as $old) {
            unlink($old);
        }

        return $file;
    }

    /** @return list<string> newest first */
    public function files(): array
    {
        $files = glob($this->folder.'/bingwa-pap-*.sql.gz') ?: [];
        rsort($files);

        return $files;
    }

    private function table($zip, string $table): void
    {
        $name = '`'.str_replace('`', '``', $table).'`';
        $create = array_values((array) DB::selectOne("SHOW CREATE TABLE $name"))[1];
        $this->write($zip, "DROP TABLE IF EXISTS $name;\n$create;\n");
        if (in_array($table, self::EMPTY, true)) {
            return;
        }

        $pdo = DB::connection()->getPdo();
        $batch = [];
        // Row by row from the database. Otherwise PHP first loads the whole table, and a big one does not fit in its memory.
        $pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
        try {
            foreach (DB::table($table)->cursor() as $row) {
                $batch[] = '('.implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), (array) $row)).')';
                if (count($batch) === 200) {
                    $this->write($zip, "INSERT INTO $name VALUES\n".implode(",\n", $batch).";\n");
                    $batch = [];
                }
            }
        } finally {
            $pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, true);
        }
        if ($batch) {
            $this->write($zip, "INSERT INTO $name VALUES\n".implode(",\n", $batch).";\n");
        }
    }

    private function write($zip, string $text): void
    {
        if (gzwrite($zip, $text) !== strlen($text)) {
            throw new RuntimeException('The backup could not be written. The disk may be full.');
        }
    }
}
