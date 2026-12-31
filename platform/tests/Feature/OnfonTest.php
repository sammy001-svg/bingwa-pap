<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Setting;
use App\Models\SmsAccount;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Onfon;
use App\Services\OrderService;
use App\Services\SmsFailed;
use App\Services\SmsSender;
use Database\Seeders\DatabaseSeeder;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\FakesOnfon;
use Tests\TestCase;

class OnfonTest extends TestCase
{
    use FakesOnfon, RefreshDatabase;

    private const FORM = ['client_id' => 'cid 1', 'api_key' => 'live/key+1=', 'access_key' => 'access-1', 'sender' => 'BingwaPap', 'test_phone' => '0712345678'];

    private const SHOP = ['client_id' => 'amani', 'api_key' => 'shop/key+2=', 'access_key' => '', 'sender' => 'AMANI', 'test_phone' => '0712345678'];

    /** Why Onfon would not take a message. */
    private function refusal(string $kind = 'code'): string
    {
        try {
            app(SmsSender::class)->send('254712345678', 'x', $kind);
        } catch (SmsFailed $e) {
            return $e->getMessage();
        }

        return 'Sent.';
    }

    /** A settings file of its own, so that saving an account is really tried out. */
    private function settingsFile(): string
    {
        $file = storage_path('framework/testing/.env.onfon');
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, "APP_NAME=x\n");
        $this->app->useEnvironmentPath(dirname($file))->loadEnvironmentFrom(basename($file));
        $this->beforeApplicationDestroyed(fn () => @unlink($file));

        return $file;
    }

    private function shop(): Agent
    {
        $shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $shop->forceFill(['selling_on' => true, 'tokens' => 500])->save();
        (new Device(['name' => 'One']))->forceFill(['agent_id' => $shop->id, 'token_hash' => hash('sha256', 'token')])->save();

        return $shop;
    }

    /** One paid bundle, delivered by the shop's phone. @return mixed what the phone is told to text by itself */
    private function sell(Agent $shop, string $code): mixed
    {
        $at = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');
        app(OrderService::class)->receive($shop, 'MPESA', "$code Confirmed. on $at Ksh20.00 received from JANE 0712345678. New Utility balance is Ksh1.00.");
        $order = app(OrderService::class)->claim($shop->devices()->firstOrFail());

        return $this->postJson("/api/device/orders/$order->id/result", ['attempt' => $order->attempt, 'result' => 'delivered'], ['Authorization' => 'Bearer token'])->assertOk()->json('receipt_sms');
    }

    public function test_the_request_is_what_onfon_expects_and_the_words_are_not_kept(): void
    {
        $this->connected();
        $this->onfon();
        app(SmsSender::class)->send('254712345678', 'Code 123456');
        Http::assertSent(fn ($r) => $r->url() === 'https://api.onfonmedia.co.ke/v1/sms/SendBulkSMS' && $r->isJson() && $r->hasHeader('AccessKey', 'secret-key')
            && $r->data() === ['SenderId' => 'BingwaPap', 'IsUnicode' => false, 'IsFlash' => false, 'MessageParameters' => [['Number' => '254712345678', 'Text' => 'Code 123456']], 'ApiKey' => 'secret-key', 'ClientId' => 'client']);
        $this->assertDatabaseHas('sms_logs', ['phone' => '254712345678', 'kind' => 'code', 'status' => 'sent', 'provider_id' => '4fd1-9ab', 'agent_id' => null]);
        $this->assertStringNotContainsString('Code', SmsLog::sole()->toJson());

        $this->connected(['access_key' => 'access-1']);
        app(SmsSender::class)->send('254712345678', 'Duka la Zuhura 🌸');
        Http::assertSent(fn ($r) => $r->hasHeader('AccessKey', 'access-1') && $r['IsUnicode'] === true);
    }

    public function test_every_way_onfon_can_refuse_is_a_failure_with_a_clear_reason(): void
    {
        $this->connected();
        $answers = [
            ['The SMS service does not accept this client ID, API key or access key.', self::stranger()],
            ['The SMS service does not accept this client ID, API key or access key.', Http::response(['ErrorCode' => '007', 'ErrorDescription' => 'Invalid API credentials', 'Data' => null])],
            ['The SMS account has no credit left. Top it up.', self::refused('021', 'Insufficient credits')],
            ['The SMS service has not approved this sender ID for the account.', self::refused(15, 'Invalid SenderId')],
            ['The SMS service does not accept this phone number.', self::refused('013', 'Invalid mobile numbers')],
            ['The SMS service does not accept this phone number.', self::refused(98, 'Invalid Mobile Number.')],
            ['The SMS service said: Gateway is closed for cleaning.', self::refused(99, 'Gateway is closed for cleaning.')],
            ['The SMS service said: Ask the SMS service at the SMS service.', self::refused(99, 'Ask Onfon Media at support@onfonmedia.com.')],
            ['The SMS service gave an unexpected answer (HTTP 200).', Http::response('<html>')],
            ['The SMS service gave an unexpected answer (HTTP 503).', Http::response('', 503)],
            ['The SMS service gave an unexpected answer (HTTP 302).', Http::response('', 302, ['Location' => 'https://elsewhere.test'])],
            ['The SMS service could not be reached. Try again in a few minutes.', fn () => throw new ConnectionException('timed out')],
        ];
        $now = 0;
        $this->onfon(function () use (&$now, $answers) {
            $answer = $answers[$now][1];

            return $answer instanceof \Closure ? $answer() : $answer;
        });
        foreach ($answers as $now => [$why]) {
            $this->assertSame($why, $this->refusal());
            $this->assertSame($why, SmsLog::latest('id')->first()->reason);
        }
        $this->assertSame(count($answers), SmsLog::where('status', 'failed')->count());
    }

    public function test_the_daily_limit_of_other_texts_cannot_block_codes(): void
    {
        $this->connected(['daily_limit' => 2]);
        $this->onfon();
        $this->assertSame(['Sent.', 'Sent.', 'The daily SMS limit was reached. The admin can raise it under SMS.', 'Sent.'], [$this->refusal('notice'), $this->refusal('receipt'), $this->refusal('notice'), $this->refusal('code')]);
        $this->assertCount(3, $this->sentTexts());
    }

    public function test_credit_is_read_in_every_form_and_the_key_never_ends_up_in_words(): void
    {
        $account = new Onfon(['client_id' => 'client', 'key' => 'secret-key', 'sender' => 'BingwaPap']);
        $give = null;
        $this->onfon(balance: function () use (&$give) {
            return $give instanceof \Closure ? $give() : $give;
        });
        foreach ([['KSh1,234.5600', 1234.56], ['Ksh. 50', 50.0], [75.5, 75.5], ['-3.20', -3.2], ['0', 0.0], ['', null], [null, null]] as [$said, $credit]) {
            $give = self::credit($said);
            $this->assertSame(['credit' => $credit, 'problem' => null], $account->balance());
        }
        Http::assertSent(fn ($r) => $r->url() === 'https://api.onfonmedia.co.ke/v1/sms/Balance?ApiKey=secret-key&ClientId=client' && $r->hasHeader('AccessKey', 'secret-key'));

        $give = Http::response(['ErrorCode' => 401, 'ErrorDescription' => 'Authentication failure for username:client', 'Data' => [['PluginType' => 'SMS', 'Credits' => '']]], 401);
        $this->assertSame(['credit' => null, 'problem' => 'The SMS service does not accept this client ID, API key or access key.'], $account->balance());
        $give = fn () => throw new ConnectionException('cURL error 28 for https://api.onfonmedia.co.ke/v1/sms/Balance?ApiKey=secret-key');
        $this->assertSame(['credit' => null, 'problem' => 'The SMS service could not be reached.'], $account->balance());
        $this->assertSame('SMS is not set up yet.', (new Onfon([]))->balance()['problem']);
    }

    public function test_our_account_is_saved_only_after_a_real_message_was_accepted(): void
    {
        $this->seed(DatabaseSeeder::class);
        $file = $this->settingsFile();
        $this->connected(['client_id' => null, 'key' => null, 'sender' => null]);
        $answers = [fn () => self::stranger(), fn () => self::refused(15, 'Invalid SenderId')];
        $this->onfon(function () use (&$answers) {
            return ($answers ? array_shift($answers) : fn () => self::accepted())();
        });
        $save = fn (array $change = []) => $this->from('/control/sms')->post('/control/sms/account', $change + self::FORM);

        $this->actingAs(User::where('role', 'finance')->firstOrFail());
        $save()->assertForbidden();
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->get('/control/sms')->assertOk()->assertSee('SMS is not connected yet');
        foreach (['client_id', 'api_key', 'access_key'] as $name) {
            $save([$name => "a\"\nAPP_KEY=x"])->assertSessionHasErrors();
            $save([$name => ['x']])->assertSessionHasErrors($name);
        }
        $this->travel(2)->minutes(); // ten tries a minute are allowed
        $save(['sender' => 'far too long a name'])->assertSessionHasErrors('sender')->assertSessionMissing('_old_input.api_key')->assertSessionMissing('_old_input.access_key');
        $save(['test_phone' => '123'])->assertSessionHasErrors('test_phone')->assertSessionMissing('_old_input.api_key');
        $save(['test_phone' => ['x']])->assertSessionHasErrors('test_phone');
        Http::assertNothingSent();
        $save()->assertSessionHasErrors(['api_key' => 'The SMS service does not accept this client ID, API key or access key. Nothing was changed.'])->assertSessionMissing('_old_input.api_key')->assertSessionMissing('_old_input.access_key');
        $save()->assertSessionHasErrors(['api_key' => 'The SMS service has not approved this sender ID for the account. Nothing was changed.']);
        $this->assertSame("APP_NAME=x\n", file_get_contents($file));
        $this->assertNull(config('services.onfon.key'));

        $this->travel(2)->minutes();
        $kept = fn () => array_values(array_intersect_key(Dotenv::parse(file_get_contents($file)), array_flip(['ONFON_SMS_CLIENT_ID', 'ONFON_SMS_API_KEY', 'ONFON_SMS_ACCESS_KEY', 'ONFON_SMS_SENDER'])));
        $save()->assertSessionHasNoErrors();
        $this->assertSame(['cid 1', 'live/key+1=', 'access-1', 'BingwaPap'], $kept());
        $this->get('/control/sms')->assertOk()->assertSee('Connected')->assertSee('KES 1,234.56')->assertDontSee('live/key')->assertDontSee('access-1');
        $this->assertStringNotContainsString('live', AuditLog::all()->toJson());

        // Changing only the sender keeps the keys, but saved keys are never sent to another account.
        $save(['api_key' => '', 'client_id' => 'cid 2'])->assertSessionHasErrors('api_key');
        $save(['api_key' => '', 'access_key' => '', 'sender' => 'PAP'])->assertSessionHasNoErrors();
        $this->assertSame(['cid 1', 'live/key+1=', 'access-1', 'PAP'], $kept());
        $save(['client_id' => 'cid 2', 'access_key' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['cid 2', 'live/key+1=', '', 'BingwaPap'], $kept());
    }

    public function test_the_command_saves_only_an_account_that_works(): void
    {
        $file = $this->settingsFile();
        $answers = [fn () => self::stranger(), fn () => self::accepted()];
        $this->onfon(function () use (&$answers) {
            return array_shift($answers)();
        });
        $run = fn () => $this->artisan('bingwa:sms-setup')->expectsQuestion('Client ID', 'cid_1')->expectsQuestion('API key (nothing shows while you type or paste)', 'live/key+1=')
            ->expectsQuestion('Access key (leave empty if you got none)', '')->expectsQuestion('Sender ID, exactly as approved', 'BingwaPap')->expectsQuestion('Your phone number, for a test message', '0712 345 678');
        $run()->expectsOutputToContain('does not accept this client ID')->assertFailed()->run();
        $this->assertStringNotContainsString('live/key', file_get_contents($file));
        $run()->expectsOutputToContain('0712 345 678')->assertSuccessful()->run();
        $this->assertSame('live/key+1=', Dotenv::parse(file_get_contents($file))['ONFON_SMS_API_KEY']);
        $this->artisan('bingwa:check')->expectsOutputToContain('The SMS account is connected')->expectsOutputToContain('At least KES 100 of SMS credit left')->run();
    }

    public function test_low_credit_and_a_dead_account_are_shown_to_the_admin(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $give = self::credit('KSh12.50');
        $this->onfon(balance: function () use (&$give) {
            return $give;
        });
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->get('/control/sms')->assertSee('KES 12.50')->assertSee('running low');
        $give = Http::response(['ErrorCode' => 401, 'ErrorDescription' => 'x', 'Data' => []], 401);
        $this->travel(2)->minutes();
        $this->get('/control/sms')->assertOk()->assertSee('We could not check your SMS account')->assertSee('Unknown');
    }

    public function test_a_refused_number_is_named_to_the_seller_and_shown_to_the_admin(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin)->get('/control')->assertOk()->assertDontSee('could not be sent');
        auth()->logout();

        $this->connected();
        $answer = self::refused('013', 'Invalid mobile numbers');
        $this->onfon(function () use (&$answer) {
            return $answer;
        });
        $form = ['type' => 'agent', 'name' => 'T', 'phone' => '+254 188 555 731', 'shop_name' => 'Duka', 'town' => 'Nairobi', 'password' => 'password-123', 'password_confirmation' => 'password-123'];
        $this->from('/register')->followingRedirects()->post('/register', $form)->assertSee('We cannot send a code to 0188 555 731. Check every digit')->assertSee('value="0188 555 731"', false);

        // A problem on our side is not blamed on the number.
        $answer = self::refused('021', 'Insufficient credits');
        $this->from('/register')->followingRedirects()->post('/register', ['phone' => '0712555731'] + $form)->assertSee('We could not send your code just now')->assertDontSee('Check every digit');

        $this->actingAs($admin)->get('/control')->assertOk()->assertSee('2 sign-in codes could not be sent')->assertSee('0712 *** 731')->assertSee('has no credit left');
        $this->actingAs(User::where('role', 'agent')->firstOrFail())->get('/agent')->assertDontSee('could not be sent');
        $this->travel(25)->hours();
        $this->actingAs($admin->fresh())->get('/control')->assertOk()->assertDontSee('could not be sent');
    }

    public function test_a_shop_sends_its_receipts_from_its_own_account(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $this->onfon();
        $shop = $this->shop();
        $this->actingAs($shop->user);
        $this->get('/agent/sms')->assertOk()->assertSee('You pay nothing for it')->assertSee('Not connected');
        $this->sell($shop, 'RECEIPT001');
        $this->assertSame(['254712345678', 'BingwaPap'], [$this->sentTexts()[0]['to'], $this->sentTexts()[0]['sender']]);

        $this->post('/agent/sms', self::SHOP)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame('AMANI', $this->sentTexts()[1]['sender']);
        $this->get('/agent/sms')->assertOk()->assertSee('KES 1,234.56')->assertSee('AMANI')->assertDontSee('shop/key');
        $stored = json_encode([DB::table('sms_accounts')->get(), AuditLog::all(), SmsAccount::sole(), SmsLog::all()]);
        $this->assertStringNotContainsString('shop/key', str_replace('\\/', '/', $stored));

        // Our own choice for receipts no longer counts for this shop, and the phone never sends a second one.
        foreach (['phone', 'platform', 'none'] as $i => $choice) {
            Setting::updateOrCreate(['name' => 'receipts_by'], ['value' => $choice]);
            $this->assertNull($this->sell($shop, "RECEIPT01$i"));
            $this->assertCount(3 + $i, $this->sentTexts());
            $this->assertSame('AMANI', $this->sentTexts()[2 + $i]['sender']);
            $this->assertStringContainsString("RECEIPT01$i", $this->sentTexts()[2 + $i]['text']);
        }
        Http::assertSent(fn ($r) => ($r->data()['SenderId'] ?? '') === 'AMANI' && $r['ApiKey'] === 'shop/key+2=' && $r['ClientId'] === 'amani' && $r->hasHeader('AccessKey', 'shop/key+2='));
        $this->assertSame([1, 4], [SmsLog::whereNull('agent_id')->count(), SmsLog::where('agent_id', $shop->id)->count()]);

        // The control room counts only what we pay for.
        $this->actingAs(User::where('role', 'admin')->firstOrFail())->get('/control/sms')->assertSee('1 shop connected an SMS account of its own')->assertViewHas('today', fn ($t) => $t->all() === ['sent' => 1]);
    }

    public function test_codes_and_notices_to_the_agent_stay_on_our_account(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $this->onfon();
        $shop = $this->shop();
        $shop->sms()->create(['client_id' => 'amani', 'api_key' => 'shop/key+2=', 'sender' => 'AMANI']);
        $shop->forceFill(['tokens' => 10])->save();
        $this->sell($shop, 'RECEIPT001'); // leaves 9 tokens, so the agent gets a warning too
        $this->post('/login', ['phone' => $shop->user->phone, 'password' => 'demo-pass-2026'])->assertRedirect('/login/code');
        defer()->invoke();
        $senders = array_column($this->sentTexts(), 'sender', 'to');
        $this->assertSame(['BingwaPap', 'AMANI'], [$senders[$shop->user->phone], $senders['254712345678']]);
        $this->assertCount(3, $this->sentTexts());
    }

    public function test_a_shop_account_that_stops_working_never_stops_the_shop(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $empty = true;
        $this->onfon(function () use (&$empty) {
            return $empty ? self::refused(21, 'Insufficient credits') : self::accepted();
        });
        $shop = $this->shop();
        $this->actingAs($shop->user);
        $this->post('/agent/sms', self::SHOP)->assertSessionHasErrors(['api_key' => 'The SMS account has no credit left. Top it up. Nothing was changed.'])->assertSessionMissing('_old_input.api_key');
        $this->assertSame(0, SmsAccount::count());

        $empty = false;
        $this->post('/agent/sms', self::SHOP)->assertSessionHasNoErrors();
        $empty = true;
        $this->assertNull($this->sell($shop, 'RECEIPT001'));
        $this->assertSame('delivered', $shop->orders()->latest('id')->first()->status->value);
        foreach (['/agent', '/agent/sms'] as $page) {
            $this->get($page)->assertOk()->assertSee('The last receipt')->assertSee('no credit left');
        }

        // Trying other keys that do not work says nothing about the saved ones.
        $empty = false;
        $this->sell($shop, 'RECEIPT002');
        $empty = true;
        $this->post('/agent/sms', ['client_id' => 'other'] + self::SHOP)->assertSessionHasErrors('api_key');
        $this->get('/agent')->assertDontSee('The last receipt');
        $this->assertSame('amani', SmsAccount::sole()->client_id);

        // The saved keys cannot be opened any more: we send the receipts again, and the shop can enter them anew.
        $empty = false;
        DB::table('sms_accounts')->update(['api_key' => 'not encrypted with this APP_KEY']);
        $this->sell($shop, 'RECEIPT003');
        $this->assertSame('BingwaPap', array_last($this->sentTexts())['sender']);
        $this->get('/agent/sms')->assertOk()->assertSee('must be entered again');
        $this->post('/agent/sms', ['api_key' => ''] + self::SHOP)->assertSessionHasErrors('api_key');
        $this->post('/agent/sms', self::SHOP)->assertSessionHasNoErrors();
        $this->post('/agent/sms', ['api_key' => '', 'sender' => 'AMANI 2'] + self::SHOP)->assertSessionHasNoErrors();
        $this->assertSame(['shop/key+2=', 'AMANI 2'], [SmsAccount::sole()->api_key, SmsAccount::sole()->sender]);

        $this->delete('/agent/sms')->assertSessionHas('status');
        $this->assertSame(0, SmsAccount::count());
        $this->sell($shop, 'RECEIPT004');
        $this->assertSame('BingwaPap', array_last($this->sentTexts())['sender']);
        $this->get('/agent/sms')->assertOk()->assertSee('Not connected');
    }

    public function test_no_page_names_the_company_that_sends_our_texts(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $this->onfon(fn () => self::refused(99, 'Onfon is closed'));
        $admin = User::where('role', 'admin')->firstOrFail();
        $shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->actingAs($admin)->from('/control/sms')->followingRedirects()->post('/control/sms/test', ['phone' => '0712345678'])->assertSee('The SMS service said: the SMS service is closed.')->assertDontSee('onfon', false);
        $this->actingAs($shop->user)->from('/agent/sms')->followingRedirects()->post('/agent/sms', self::SHOP)->assertSee('Your own SMS account')->assertSee('ask our team');
        foreach ([['/control/sms', $admin], ['/control/cron', $admin], ['/control/audit', $admin], ['/agent/sms', $shop->user], ['/', $admin], ['/guide', $admin]] as [$page, $who]) {
            $this->assertStringNotContainsStringIgnoringCase('onfon', (string) $this->actingAs($who)->get($page)->assertOk()->getContent(), $page);
        }
    }
}
