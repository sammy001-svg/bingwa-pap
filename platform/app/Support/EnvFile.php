<?php

namespace App\Support;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/** Saves settings that must stay out of the database and the backups. Values must not contain quotes or new lines. */
final class EnvFile
{
    /**
     * Makes the settings file of a new live site. Here a value may hold any sign, because database passwords do.
     *
     * @param  array<string, string>  $values
     */
    public static function create(array $values): void
    {
        $env = file_get_contents(base_path('.env.production.example'));
        foreach ($values as $name => $value) {
            $env = preg_replace_callback("/^$name=.*$/m", fn () => $name.'="'.addcslashes($value, '\\"$').'"', $env, count: $found);
            $found === 1 || throw new RuntimeException("$name is not in the example settings.");
        }
        $read = Dotenv::parse($env);
        foreach ($values as $name => $value) {
            $read[$name] === $value || throw new RuntimeException("$name did not survive saving.");
        }

        $file = app()->environmentFilePath();
        if (@file_put_contents($file, $env, LOCK_EX) !== strlen($env)) {
            throw new RuntimeException('Could not write '.$file);
        }
        @chmod($file, 0600);
    }

    /** @param  array<string, string>  $values */
    public static function save(array $values): void
    {
        $file = app()->environmentFilePath();
        $env = file_get_contents($file);
        foreach ($values as $name => $value) {
            $line = "$name=\"$value\"";
            $env = preg_match("/^$name=.*$/m", $env) ? preg_replace_callback("/^$name=.*$/m", fn () => $line, $env) : rtrim($env)."\n$line\n";
        }
        file_put_contents($file, $env, LOCK_EX);
        if (app()->configurationIsCached()) {
            Artisan::call('config:cache');
            // Otherwise the server may keep using its copy of the old settings.
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate(app()->getCachedConfigPath(), true);
            }
        }
    }
}
