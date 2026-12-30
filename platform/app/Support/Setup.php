<?php

namespace App\Support;

use Illuminate\Foundation\Application;
use RuntimeException;

/** Knows whether this copy of the site still has to be installed. The installer itself is in SetupController. */
final class Setup
{
    /** Holds the code that only somebody with access to the server can read. It is there from the first visit until the end, and means nothing after that. */
    public const FILE = 'SETUP-CODE.php';

    /** Settings are written once, by the last step. From then on the installer is closed for good. */
    public static function pending(): bool
    {
        return ! is_file(app()->environmentFilePath()) && ! is_file(app()->getCachedConfigPath());
    }

    /** With no settings file yet, the installer keeps its own notes in files, and never in a database. */
    public static function configure(Application $app): void
    {
        if ($app->runningInConsole() || ! self::pending()) {
            return;
        }
        $app['config']->set([
            'app.name' => 'Bingwa Pap', 'app.key' => self::secrets()['key'], 'app.debug' => false,
            'session.driver' => 'file', 'session.encrypt' => true, 'session.cookie' => 'bingwa-pap-setup',
            'cache.default' => 'file', 'queue.default' => 'sync', 'logging.default' => 'daily', 'database.default' => 'mysql',
        ]);
    }

    /** Opened on the web, the file shows nothing, because PHP stops at its first word. @return array{code: string, key: string} */
    public static function secrets(): array
    {
        $file = @fopen(self::file(), 'c+') ?: throw new RuntimeException('Could not make '.self::file());
        flock($file, LOCK_EX);
        if (! preg_match('~\s([A-Z2-9]{4}(?:-[A-Z2-9]{4}){2})\s.*\s(base64:[\w+/=]+)~s', (string) stream_get_contents($file), $found)) {
            $signs = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            $code = implode('-', str_split(implode('', array_map(fn () => $signs[random_int(0, 31)], range(1, 12))), 4));
            $found = ['', $code, 'base64:'.base64_encode(random_bytes(32))];
            ftruncate($file, 0);
            rewind($file);
            fwrite($file, "<?php exit; /*\n\n\nYour Bingwa Pap setup code:\n\n    $code\n\n\nType it on the first page of the installer.\nThis file goes away by itself when the site is ready. Do not share it.\n\n\n\nFor the installer only: {$found[2]}\n*/\n");
        }
        fclose($file);

        return ['code' => $found[1], 'key' => $found[2]];
    }

    public static function matches(string $code): bool
    {
        $clean = fn (string $text) => preg_replace('/[^A-Z0-9]/', '', strtoupper($text));

        return hash_equals($clean(self::secrets()['code']), $clean($code));
    }

    public static function finish(): void
    {
        @unlink(self::file());
    }

    private static function file(): string
    {
        return app()->environmentPath().DIRECTORY_SEPARATOR.self::FILE;
    }
}
