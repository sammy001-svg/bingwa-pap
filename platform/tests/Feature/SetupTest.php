<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\EnvFile;
use App\Support\Setup;
use Closure;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\FakesOnfon;
use Tests\TestCase;

/** The installer, in a folder of its own that has no settings file yet. */
class SetupTest extends TestCase
{
    use FakesOnfon, RefreshDatabase;

    private const PASSWORD = 'mango river seven boats';

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bingwa-setup-'.bin2hex(random_bytes(4));
        mkdir($this->folder);
        $this->app->useEnvironmentPath($this->folder);
        URL::forceRootUrl('https://sell.example.co.ke');
        URL::forceScheme('https');
        $this->answer();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->folder.'/{,.}*[!.]', GLOB_BRACE));
        rmdir($this->folder);
        parent::tearDown();
    }

    private function answer(?Closure $send = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->onfon($send);
    }

    private function code(): string
    {
        return Setup::secrets()['code'];
    }

    private function start(): TestResponse
    {
        return $this->post('/setup/start', ['setup_code' => $this->code(), 'private' => '1']);
    }

    /** @param  array<string, string>  $change */
    private function database(array $change = []): TestResponse
    {
        $db = config('database.connections.mysql');

        return $this->post('/setup/database', $change + ['host' => $db['host'].':'.$db['port'], 'database' => $db['database'], 'username' => $db['username'], 'password' => $db['password']]);
    }

    private function admin(string $phone = '0712 345 678'): TestResponse
    {
        return $this->post('/setup/admin', ['name' => 'Asha Admin', 'phone' => $phone, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
    }

    /** @param  array<string, string>  $change */
    private function sms(array $change = []): TestResponse
    {
        return $this->post('/setup/sms', $change + ['client_id' => 'client-1', 'api_key' => 'secret/key+9=', 'access_key' => 'access-key-9', 'sender' => 'BingwaPap']);
    }

    private function texted(): string
    {
        return preg_match('/\b\d{6}\b/', array_last($this->sentTexts())['text'], $code) ? $code[0] : '';
    }

    public function test_a_new_site_only_shows_the_installer(): void
    {
        $this->get('/')->assertRedirect('/setup');
        $this->get('/login')->assertRedirect('/setup');
        $this->get('/control')->assertRedirect('/setup');
        $this->postJson('/api/device/orders/next')->assertStatus(503);
        $this->get('/setup')->assertOk()->assertSee('Setup code')->assertSee('SETUP-CODE.php')->assertDontSee($this->code());

        $file = file_get_contents($this->folder.'/SETUP-CODE.php');
        $this->assertStringStartsWith('<?php exit;', $file);
        $this->assertStringContainsString($this->code(), $file);
        $this->assertSame($this->code(), Setup::secrets()['code'], 'The code stays the same between visits.');
        $this->assertSame(0, (new Process([PHP_BINARY, $this->folder.'/SETUP-CODE.php']))->run(), 'Opened on the web, it shows nothing.');
    }

    public function test_a_finished_site_has_no_installer(): void
    {
        file_put_contents($this->folder.'/.env', "APP_ENV=production\n");
        file_put_contents($this->folder.'/SETUP-CODE.php', '<?php exit; /* left behind */');
        $this->get('/')->assertOk();
        $this->get('/setup')->assertRedirect('/login');
        foreach (['start', 'database', 'admin', 'sms', 'again', 'finish'] as $step) {
            $this->withSession(['setup' => ['open' => true]])->post("/setup/$step", ['setup_code' => 'x'])->assertRedirect('/login');
        }
        $this->assertSame(0, User::count());
    }

    public function test_a_failure_at_the_end_leaves_nothing_behind(): void
    {
        $this->start();
        $this->database();
        $this->admin();
        $this->sms();
        mkdir($this->folder.'/.env');
        $this->post('/setup/finish', ['code' => $this->texted()])->assertRedirect('/setup')->assertSessionHasErrors('code');
        rmdir($this->folder.'/.env');
        $this->assertSame([0, 0], [User::count(), AuditLog::count()]);
        $this->get('/setup')->assertSee('Finish the setup')->assertDontSee('6-digit code');

        // A second press while the first is still busy does nothing.
        $busy = Cache::lock('setup.finish', 120);
        $busy->get();
        $this->post('/setup/finish')->assertRedirect('/setup');
        $this->assertSame(0, User::count());
        $busy->release();

        // The code was right, so it is not asked for again.
        $this->post('/setup/finish')->assertOk()->assertSee('Your site is live');
        $this->assertSame(1, User::count());
        $this->assertFileExists($this->folder.'/.env');
    }

    public function test_the_code_from_the_server_is_needed(): void
    {
        $this->from('/setup')->post('/setup/start', ['setup_code' => 'AAAA-BBBB-CCCC', 'private' => '1'])->assertSessionHasErrors('setup_code');
        $this->from('/setup')->post('/setup/start', ['setup_code' => $this->code()])->assertSessionHasErrors('private');
        $this->database()->assertRedirect('/setup');
        $this->get('/setup')->assertSee('Setup code');

        $this->post('/setup/start', ['setup_code' => ' '.strtolower(str_replace('-', ' ', $this->code())), 'private' => '1'])->assertSessionHasNoErrors();
        $this->get('/setup')->assertSee('Connect your database');
    }

    public function test_it_waits_for_the_padlock(): void
    {
        URL::forceRootUrl('http://sell.example.co.ke');
        URL::forceScheme('http');
        $this->get('/setup')->assertSee('The padlock is missing')->assertSee('data-ready="0"', false);
        $this->start();
        $this->get('/setup')->assertSee('Setup code');

        $this->withHeader('X-Forwarded-Proto', 'https')->get('/setup')->assertDontSee('The padlock is missing')->assertSee('https://sell.example.co.ke/css/setup.css');
    }

    public function test_steps_cannot_be_skipped(): void
    {
        $this->start();
        $this->admin()->assertSessionHasErrors('setup');
        $this->sms()->assertSessionHasErrors('setup');
        $this->post('/setup/finish', ['code' => '123456'])->assertSessionHasErrors('setup');
        $this->assertStringContainsString('bingwa-private', file_get_contents(base_path('bootstrap/web/private.txt')), 'The page looks for this file.');
        $this->get('/setup?step=confirm')->assertSee('Connect your database');
        Http::assertNothingSent();
        $this->assertFileDoesNotExist($this->folder.'/.env');
    }

    public function test_the_whole_setup_and_the_first_sign_in(): void
    {
        $this->start()->assertRedirect('/setup');
        $this->database()->assertRedirect('/setup')->assertSessionHasNoErrors();
        $this->get('/setup')->assertSee('Your admin sign-in');
        $this->admin()->assertSessionHasNoErrors();
        $this->get('/setup')->assertSee('Connect your SMS account')->assertSee('0712 345 678');
        $this->sms()->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/SendBulkSMS') && $request['ClientId'] === 'client-1' && $request['ApiKey'] === 'secret/key+9=' && $request->header('AccessKey') === ['access-key-9']);
        $this->assertSame(['254712345678', 'BingwaPap'], [$this->sentTexts()[0]['to'], $this->sentTexts()[0]['sender']]);
        $this->get('/setup')->assertSee('Check your phone')->assertSee('sell.example.co.ke')->assertDontSee('secret/key');

        $right = $this->texted();
        $this->from('/setup')->post('/setup/finish', ['code' => $right === '000000' ? '111111' : '000000'])->assertSessionHasErrors('code');
        $this->assertSame(0, User::count());
        $this->assertFileDoesNotExist($this->folder.'/.env');

        $this->post('/setup/finish', ['code' => $right])->assertOk()->assertSee('Your site is live')->assertSee('schedule:run')->assertDontSee('secret/key');

        $env = Dotenv::parse(file_get_contents($this->folder.'/.env'));
        $this->assertSame(['production', 'false', 'https://sell.example.co.ke', 'true'], [$env['APP_ENV'], $env['APP_DEBUG'], $env['APP_URL'], $env['SESSION_SECURE_COOKIE']]);
        $this->assertSame(['client-1', 'secret/key+9=', 'access-key-9', 'BingwaPap'], [$env['ONFON_SMS_CLIENT_ID'], $env['ONFON_SMS_API_KEY'], $env['ONFON_SMS_ACCESS_KEY'], $env['ONFON_SMS_SENDER']]);
        $this->assertSame(config('database.connections.mysql.password'), $env['DB_PASSWORD']);
        $this->assertSame(32, strlen(base64_decode(substr($env['APP_KEY'], 7))));
        $this->assertFileDoesNotExist($this->folder.'/SETUP-CODE.php');
        $admin = User::sole();
        $this->assertSame(['Asha Admin', '254712345678', 'admin'], [$admin->name, $admin->phone, $admin->role->value]);
        $this->assertTrue(Hash::check(self::PASSWORD, $admin->password));
        $this->assertSame('site.installed', AuditLog::sole()->action);
        $this->get('/setup')->assertRedirect('/login');

        // The first sign-in, with the account that was just connected
        $this->travel(1)->hours();
        $this->connected();
        $this->answer();
        $this->post('/login', ['phone' => '0712345678', 'password' => self::PASSWORD])->assertRedirect('/login/code');
        defer()->invoke();
        $this->post('/login/code', ['code' => $this->texted()])->assertRedirect('/control');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_a_wrong_sms_account_is_explained_and_not_kept(): void
    {
        $this->start();
        $this->database();
        $this->admin();
        $this->answer(fn () => self::stranger());
        $this->sms()->assertRedirect('/setup?step=sms')->assertSessionHasErrors(['api_key' => 'The SMS service does not accept this client ID, API key or access key.'])->assertSessionMissing('_old_input.api_key')->assertSessionMissing('_old_input.access_key');
        $this->get('/setup')->assertSee('Connect your SMS account')->assertSee('client-1');

        // Typing it wrong a few times does not lock the owner out.
        for ($i = 0; $i < 4; $i++) {
            $this->sms();
        }
        $this->answer();
        $this->sms()->assertSessionHasNoErrors();
        $this->get('/setup')->assertSee('Check your phone');

        // Another number needs its own code, and the saved key can stay.
        $this->admin('0110 222 333');
        $this->get('/setup')->assertSee('Connect your SMS account')->assertSee('Leave empty to keep it');
        $this->sms(['api_key' => '', 'access_key' => ''])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request['MessageParameters'][0]['Number'] === '254110222333' && $request['ApiKey'] === 'secret/key+9=' && $request->header('AccessKey') === ['access-key-9']);
        $this->sms(['api_key' => '', 'client_id' => 'client-2'])->assertSessionHasErrors('api_key');
        for ($i = 0; $i < 3; $i++) {
            $this->post('/setup/again')->assertSessionHasNoErrors()->assertSessionHas('status');
        }
        $this->travel(1)->minutes();
        // Four codes really left, and that is the limit.
        $this->post('/setup/again')->assertSessionHasErrors('phone');
    }

    public function test_a_database_in_use_is_left_alone(): void
    {
        $this->start();
        $old = User::factory()->create(['role' => 'admin']);
        $this->database()->assertSessionHasErrors(['database' => 'This database already belongs to a finished Bingwa Pap site. Make a new, empty database, or put back the .env file of that site.']);
        $old->delete();

        DB::table('migrations')->insert(['migration' => '2014_10_12_000000_create_wp_posts', 'batch' => 1]);
        $this->database()->assertSessionHasErrors('database')->assertSessionMissing('_old_input.password');
        $this->assertStringContainsString('something else', session('errors')->first('database'));
        $this->get('/setup')->assertSee('Connect your database');
    }

    public function test_a_wrong_database_password_is_explained(): void
    {
        $right = config('database.connections.mysql');
        $this->start();
        $this->database(['password' => 'wrong'])->assertSessionHasErrors('database');
        $this->assertStringContainsString('The user name or password is wrong', session('errors')->first('database'));
        config(['database.connections.mysql' => $right]);
        DB::purge('mysql');
        $this->database(['host' => 'bad host; drop'])->assertSessionHasErrors('host');
    }

    public function test_a_password_may_hold_any_sign(): void
    {
        $password = 'a$b${HOME}"c\\d\'e#f =g\\n%&';
        EnvFile::create(['DB_PASSWORD' => $password, 'APP_URL' => 'https://sell.example.co.ke']);
        $this->assertSame($password, Dotenv::parse(file_get_contents($this->folder.'/.env'))['DB_PASSWORD']);
    }
}
