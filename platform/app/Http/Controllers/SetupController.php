<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\OtpService;
use App\Services\SmsSender;
use App\Support\CronJob;
use App\Support\EnvFile;
use App\Support\Phone;
use App\Support\Setup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Throwable;

/** The installer. It keeps the answers in an encrypted session, and only the last step makes the site live. */
class SetupController extends Controller
{
    public const STEPS = ['start' => 'Start', 'database' => 'Database', 'admin' => 'Your sign-in', 'sms' => 'Shanfix SMS', 'confirm' => 'Confirm'];

    public function __construct(private SmsSender $sms, private OtpService $otp) {}

    public function show(Request $request)
    {
        $names = array_keys(self::STEPS);
        $at = $this->reached($request);
        $wanted = array_search($request->query('step'), $names, true);

        return $this->page($request, $names[$wanted !== false && $wanted < $at ? $wanted : $at]);
    }

    /** Only somebody who can read files on the server knows the code, so a stranger cannot take over a new site. */
    public function start(Request $request)
    {
        $request->validate(['setup_code' => ['required', 'string', 'max:40'], 'private' => ['accepted']], ['private.accepted' => 'The check of your private files did not finish. Reload the page and try again.']);
        if (! $this->secure($request) || $request->getBaseUrl() !== '') {
            return redirect()->route('setup');
        }
        if (! Setup::matches($request->input('setup_code'))) {
            return back()->withErrors(['setup_code' => 'That is not the code in '.Setup::FILE.'. Copy it again.']);
        }
        $request->session()->regenerate();
        $request->session()->put('setup.open', true);

        return redirect()->route('setup');
    }

    public function database(Request $request)
    {
        $data = $request->validate([
            'host' => ['required', 'string', 'max:200', 'regex:/^[\w.\-]+(:\d{1,5})?$/D'],
            'database' => ['required', 'string', 'max:64', 'regex:/^[\w\-]+$/D'],
            'username' => ['required', 'string', 'max:80', 'regex:/^[\w.\-]+$/D'],
            'password' => ['nullable', 'string', 'max:200', 'not_regex:/[\r\n]/'],
        ], ['regex' => 'The :attribute has signs that do not belong there. Copy it again from cPanel.'], ['host' => 'database server', 'database' => 'database name', 'username' => 'database user']);

        [$host, $port] = explode(':', $data['host']) + [1 => '3306'];
        $account = ['host' => $host, 'port' => $port, 'database' => $data['database'], 'username' => $data['username'], 'password' => $data['password'] ?? ''];
        ini_set('default_socket_timeout', '8');
        set_time_limit(300);
        $this->useDatabase($account);
        try {
            $problem = $this->unfit();
            if (! $problem) {
                Artisan::call('migrate', ['--force' => true]);
            }
        } catch (Throwable $e) {
            $problem = $this->explain($e);
        }
        if ($problem) {
            return redirect()->route('setup', ['step' => 'database'])->withErrors(['database' => $problem])->withInput($request->except('password'));
        }
        $request->session()->put('setup.database', $account);

        return redirect()->route('setup');
    }

    public function admin(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'string', 'max:20'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)->max(72)],
        ], ['confirmed' => 'The two passwords are not the same. Type them again.']);
        if (! $phone = Phone::normalize($data['phone'])) {
            return back()->withErrors(['phone' => 'Enter a Kenyan mobile number, such as 0712 345 678.'])->withInput($request->except('password', 'password_confirmation'));
        }
        // A new number has to be proved with a new code.
        if ($phone !== $request->session()->get('setup.admin.phone')) {
            $request->session()->forget(['setup.sent', 'setup.proved']);
        }
        $request->session()->put('setup.admin', ['name' => $data['name'], 'phone' => $phone, 'password' => Hash::make($data['password'])]);

        return redirect()->route('setup');
    }

    /** Checks the Shanfix account by sending the code that the next step asks for. */
    public function sms(Request $request)
    {
        // A saved key belongs to one platform and must never be sent to the other.
        $saved = $request->session()->get('setup.sms');
        $data = $request->validate([
            'url' => ['required', Rule::in(SmsSender::PLATFORMS)],
            'client_id' => ['required', 'string', 'max:200'],
            'api_key' => [$saved && $saved['url'] === $request->input('url') ? 'nullable' : 'required', 'string', 'max:200'],
            'sender' => ['required', 'string', 'max:11'],
        ]);
        $account = ['url' => $data['url'], 'client_id' => trim($data['client_id']), 'key' => trim($data['api_key'] ?? '') ?: $saved['key'], 'sender' => trim($data['sender'])];
        if ($problem = $this->sendCode($request, $account)) {
            return redirect()->route('setup', ['step' => 'sms'])->withErrors(['api_key' => $problem])->withInput($request->except('api_key'));
        }

        return redirect()->route('setup');
    }

    public function again(Request $request)
    {
        $problem = $this->sendCode($request, $request->session()->get('setup.sms'));

        return $problem
            ? redirect()->route('setup')->withErrors(['code' => $problem])
            : redirect()->route('setup')->with('status', 'We sent a new code. The old one no longer works.');
    }

    public function finish(Request $request)
    {
        $saved = $request->session()->get('setup');
        $admin = $saved['admin'];
        if (empty($saved['proved'])) {
            $request->validate(['code' => ['required', 'digits:6']]);
            if (! $this->otp->verify($admin['phone'], 'setup', $request->input('code'))) {
                return back()->withErrors(['code' => 'That code is wrong or too old. Type the newest one, or send a new one.']);
            }
            $request->session()->put('setup.proved', true);
        }

        // Two presses at once must not undo each other's work.
        $lock = Cache::lock('setup.finish', 120);
        if (! $lock->get() || ! Setup::pending()) {
            return redirect()->route('setup');
        }

        $url = $request->isSecure() || $request->headers->get('X-Forwarded-Proto') === 'https' ? 'https' : 'http';
        try {
            // All or nothing: without its settings file the site is not installed, and without an admin it is of no use.
            DB::transaction(function () use ($request, $saved, $admin, $url) {
                $user = User::firstOrNew(['phone' => $admin['phone']]);
                $user->forceFill(['name' => $admin['name'], 'password' => $admin['password'], 'role' => Role::Admin, 'phone_verified_at' => now()])->save();
                AuditLog::record('site.installed', $user, actor: $user);
                EnvFile::create([
                    'APP_KEY' => Setup::secrets()['key'], 'APP_URL' => $url.'://'.$request->getHttpHost(), 'SESSION_SECURE_COOKIE' => $url === 'https' ? 'true' : 'false',
                    'DB_HOST' => $saved['database']['host'], 'DB_PORT' => $saved['database']['port'], 'DB_DATABASE' => $saved['database']['database'], 'DB_USERNAME' => $saved['database']['username'], 'DB_PASSWORD' => $saved['database']['password'],
                    'SHANFIX_SMS_URL' => $saved['sms']['url'], 'SHANFIX_SMS_CLIENT_ID' => $saved['sms']['client_id'], 'SHANFIX_SMS_KEY' => $saved['sms']['key'], 'SHANFIX_SMS_SENDER' => $saved['sms']['sender'],
                ]);
            });
        } catch (Throwable $e) {
            @unlink(app()->environmentFilePath());
            $lock->release();
            report($e);

            return redirect()->route('setup')->withErrors(['code' => 'The site could not be finished: '.$e->getMessage().' In cPanel, open File Manager, set the permissions of the site\'s folder to 755, then try again.']);
        }

        Setup::finish();

        // Everything the last page needs is read first, because the next lines swap in the new settings.
        $page = response()->view('setup.done', ['step' => 'done', 'phone' => $admin['phone'], 'cron' => CronJob::command()])->header('Cache-Control', 'no-store, private');
        $request->session()->invalidate();
        if (! app()->runningInConsole()) {
            rescue(fn () => Artisan::call('optimize'), fn () => Artisan::call('optimize:clear'));
        }

        return $page;
    }

    /** How far this visitor has come: the number of the first step without an answer. */
    private function reached(Request $request): int
    {
        $saved = $request->session()->get('setup', []);

        return match (true) {
            empty($saved['open']) => 0,
            empty($saved['database']) => 1,
            empty($saved['admin']) => 2,
            empty($saved['sms']) || empty($saved['sent']) => 3,
            default => 4,
        };
    }

    private function page(Request $request, string $step)
    {
        $saved = $request->session()->get('setup', []);

        return response()->view("setup.$step", [
            'step' => $step,
            'reached' => $this->reached($request),
            'folder' => basename(base_path()),
            'secure' => $this->secure($request),
            'top' => $request->getBaseUrl() === '',
            'address' => $request->getHttpHost(),
            'database' => $saved['database'] ?? [],
            'admin' => $saved['admin'] ?? [],
            'account' => $saved['sms'] ?? [],
            'proved' => $saved['proved'] ?? false,
        ])->header('Cache-Control', 'no-store, private');
    }

    /** Passwords and keys must not travel in the open. A practice computer is the only exception. */
    private function secure(Request $request): bool
    {
        return $request->isSecure() || $request->headers->get('X-Forwarded-Proto') === 'https' || in_array($request->getHost(), ['localhost', '127.0.0.1'], true);
    }

    /** @param  ?array{url: string, client_id: string, key: string, sender: string}  $account */
    private function sendCode(Request $request, ?array $account): ?string
    {
        $phone = $request->session()->get('setup.admin.phone');
        abort_unless($account && $phone, 404);
        $problem = $this->sms->check($account, function () use ($phone) {
            $this->otp->throttle($phone, 'setup');
            $this->sms->send($phone, $this->otp->issue($phone, 'setup')[1], real: true);
        });
        if (! $problem) {
            $request->session()->put(['setup.sms' => $account, 'setup.sent' => true]);
        }

        return $problem;
    }

    /** @param  array<string, string>  $account */
    public static function useDatabase(array $account): void
    {
        $now = config('database.connections.mysql');
        if (array_intersect_key($now, $account) != $account) {
            config(['database.connections.mysql' => $account + $now]);
            DB::purge('mysql');
        }
    }

    /** Why this database must not be used. We only ever add to an empty one, or go on with one that we started. */
    private function unfit(): ?string
    {
        $version = DB::scalar('select version()');
        preg_match('/(\d+\.\d+)[\d.]*(-MariaDB)?/i', preg_replace('/^5\.5\.5-/', '', $version), $found);
        if (version_compare($found[1] ?? '0', isset($found[2]) ? '10.3' : '5.7', '<')) {
            return "This server has an old database program ($version). Ask your host for MySQL 5.7 or MariaDB 10.3, or newer.";
        }

        $tables = array_map(fn ($row) => current((array) $row), DB::select('show tables'));
        if (! $tables) {
            return null;
        }
        $ours = array_map(fn ($file) => basename($file, '.php'), glob(database_path('migrations/*.php')));
        if (! in_array('migrations', $tables, true) || DB::table('migrations')->whereNotIn('migration', $ours)->exists()) {
            return 'This database already holds the tables of something else. Make a new, empty database in cPanel, so that nothing gets mixed.';
        }

        return in_array('users', $tables, true) && User::exists() ? 'This database already belongs to a finished Bingwa Pap site. Make a new, empty database, or put back the .env file of that site.' : null;
    }

    private function explain(Throwable $e): string
    {
        $text = $e->getMessage();
        preg_match('/\[(1045|1044|1049|2002)\]/', $text) || report($e);

        return match (true) {
            str_contains($text, '[1045]') => 'The user name or password is wrong. In cPanel, names start with your cPanel name, such as myname_bingwa.',
            str_contains($text, '[1044]'), str_contains($text, '1142 ') => 'This user may not open that database. Check that the database name is copied exactly. If it is, open MySQL Databases in cPanel, use Add User To Database and tick ALL PRIVILEGES.',
            str_contains($text, '[1049]') => 'There is no database with that name. In cPanel, names start with your cPanel name, such as myname_bingwa.',
            str_contains($text, '[2002]'), str_contains($text, 'getaddrinfo') => 'No database answers at that server. On cPanel it is almost always localhost.',
            default => 'The tables could not be made. Delete this database in cPanel, make it again and retry. The server said: '.mb_strimwidth($e->getPrevious()?->getMessage() ?? $text, 0, 200, '…'),
        };
    }
}
