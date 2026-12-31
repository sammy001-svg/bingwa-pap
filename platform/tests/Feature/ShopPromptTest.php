<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Checkout;
use App\Models\Device;
use App\Models\MpesaAccount;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\BackupService;
use App\Services\DirectPayments;
use App\Services\MpesaPush;
use App\Services\OrderService;
use App\Services\ShopCheckout;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Customers buying on a shop's page, and where the M-Pesa keys are kept. */
class ShopPromptTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['consumer_key' => 'shopkey12345', 'consumer_secret' => 'shopsecret12345', 'passkey' => 'shoppasskey12345'];

    private const SAFARICOM = '196.201.214.200';

    private Agent $shop;

    private ?string $result = 'busy';

    private int $pushStatus = 200;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->shop->forceFill(['selling_on' => true])->save();
        (new Device(['name' => 'One']))->forceFill(['agent_id' => $this->shop->id, 'token_hash' => hash('sha256', 't'), 'last_seen_at' => now()])->save();
        $this->connect();
        config(['services.mpesa' => ['live' => true, 'type' => 'paybill', 'shortcode' => '600111', 'till' => null, 'key' => 'ourkey', 'secret' => 'oursecret', 'passkey' => 'ourpasskey', 'callback_base' => 'https://pap.test'] + config('services.mpesa')]);
        Http::preventStrayRequests();
        Http::fake([
            '*/oauth/*' => fn ($r) => str_contains(base64_decode(substr($r->header('Authorization')[0], 6)), 'wrong') ? Http::response([], 400) : Http::response(['access_token' => 'tok', 'expires_in' => '3599']),
            '*/mpesa/stkpush/*' => function () {
                $this->sent++;

                return match ($this->pushStatus) {
                    0 => throw new ConnectionException('timeout'),
                    200 => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => "ws_$this->sent"]),
                    default => Http::response(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid PassKey'], $this->pushStatus),
                };
            },
            '*/mpesa/stkpushquery/*' => fn ($r) => $this->result === 'busy'
                ? Http::response(['errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed'], 500)
                : Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => $r['CheckoutRequestID'], 'ResultCode' => $this->result]),
            '*/registerurl' => Http::response(['ResponseCode' => '0']),
        ]);
    }

    private function connect(array $change = []): void
    {
        MpesaAccount::updateOrCreate(['agent_id' => $this->shop->id], $change + ['pay_type' => 'paybill', 'pay_number' => '555000', 'shortcode' => '555000'] + self::KEYS);
        $this->shop->refresh();
    }

    private function till(): void
    {
        $this->shop->update(['pay_type' => 'till', 'pay_number' => '900222']);
        $this->connect(['pay_type' => 'till', 'pay_number' => '900222', 'shortcode' => '700333']);
    }

    private function buy(string $to = '0711 222 333', string $from = '0712 345 678', int $kes = 20)
    {
        return $this->post("/shop/{$this->shop->id}/buy", ['recipient' => $to, 'payer' => $from, 'offer_id' => $this->shop->offers()->where('price_cents', $kes * 100)->value('id')]);
    }

    private function reply(Checkout $c, int $code = 0, array $change = [], string $ip = self::SAFARICOM, ?string $url = null)
    {
        $said = $change + ['id' => $c->checkout_id ?? 'ws_1', 'amount' => $c->amount_cents / 100, 'receipt' => 'TLT4X1ABCD'];
        $body = ['CheckoutRequestID' => $said['id'], 'ResultCode' => $code];
        if ($code === 0) {
            $body['CallbackMetadata'] = ['Item' => [['Name' => 'Amount', 'Value' => $said['amount']], ['Name' => 'MpesaReceiptNumber', 'Value' => $said['receipt']], ['Name' => 'PhoneNumber', 'Value' => 254712345678]]];
        }

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson($url ?? app(ShopCheckout::class)->callbackUrl($c), ['Body' => ['stkCallback' => $body]]);
    }

    /** What the agent's own phone reads for the same payment. */
    private function sms(string $code = 'TLT4X1ABCD', string $tail = ' Account Number 0711222333', string $ksh = '20.00'): array
    {
        $at = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');

        return app(OrderService::class)->receive($this->shop->fresh(), 'MPESA', "$code Confirmed. on $at Ksh$ksh received from 254712345678 JANE DOE.$tail New Utility balance is Ksh1.00.");
    }

    /** And what the Paybill reports, with the number hidden. */
    private function c2b(string $code = 'TLT4X1ABCD')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::SAFARICOM])->postJson(app(DirectPayments::class)->url($this->shop), ['TransID' => $code, 'TransTime' => now('Africa/Nairobi')->format('YmdHis'), 'TransAmount' => '20.00',
            'BusinessShortCode' => '555000', 'BillRefNumber' => '0711222333', 'MSISDN' => '2547 ***** 126', 'FirstName' => 'JANE'])->assertOk();
    }

    public function test_a_customer_buys_on_the_page_and_the_money_goes_to_the_shop(): void
    {
        $this->get("/shop/{$this->shop->id}")->assertOk()->assertSee('Buy now')->assertSee('Choose a bundle')->assertDontSee('shopkey12345');
        $this->buy()->assertSessionHasNoErrors()->assertRedirect(route('buy', Checkout::sole()->token));
        $c = Checkout::sole();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'oauth') && $r->hasHeader('Authorization', 'Basic '.base64_encode('shopkey12345:shopsecret12345')));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'processrequest')
            && $r['TransactionType'] === 'CustomerPayBillOnline' && $r['Amount'] === 20 && $r['PartyA'] === '254712345678' && $r['PartyB'] === '555000' && $r['AccountReference'] === '0711222333'
            && base64_decode($r['Password']) === '555000shoppasskey12345'.$r['Timestamp'] && str_starts_with($r['CallBackURL'], 'https://pap.test/api/buy/') && ! preg_match('/mpesa|safaricom/i', $r['CallBackURL']));
        $this->get("/buy/$c->token")->assertOk()->assertSee('Look at your phone')->assertSee('0712 345 678');
        $this->getJson("/buy/$c->token/stage")->assertExactJson(['stage' => 'waiting']);
        $this->assertSame(0, Order::count());

        $this->reply($c)->assertOk()->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        $order = Order::sole();
        $this->assertSame(['queued', '254711222333', 'prompt', 'TLT4X1ABCD', '254712345678'], [$order->status->value, $order->recipient, $order->payment->source, $order->payment->receipt, $order->payment->payer_phone]);
        $this->getJson("/buy/$c->token/stage")->assertExactJson(['stage' => 'sending']);

        $phone = ['Authorization' => 'Bearer t'];
        $this->postJson('/api/device/orders/next', [], $phone)->assertJsonPath('order.recipient', '254711222333');
        $this->postJson("/api/device/orders/$order->id/result", ['attempt' => 1, 'result' => 'delivered'], $phone)->assertOk();
        $this->get("/buy/$c->token")->assertSee('Delivered')->assertSee('TLT4X1ABCD');
        $this->actingAs($this->shop->user)->get('/agent/mpesa')->assertOk()->assertSee('0711 222 333');
    }

    /** The same payment is reported up to three times, in any order. */
    #[DataProvider('orders')]
    public function test_one_payment_is_always_one_order(array $first): void
    {
        $this->shop->forceFill(['direct_number' => '555000', 'direct_at' => now()])->save();
        $this->buy();
        $c = Checkout::sole();
        foreach ([...$first, ...$first] as $who) {
            match ($who) {
                'sms' => $this->sms(), 'c2b' => $this->c2b(), 'prompt' => $this->reply($c->fresh())
            };
        }
        app(ShopCheckout::class)->sweep();
        $this->assertSame([1, 1], [Payment::count(), Order::count()]);
        $this->assertSame(['queued', '254711222333'], [Order::sole()->status->value, Order::sole()->recipient]);
        $this->assertSame([Order::sole()->id, 'paid'], [$c->fresh()->order_id, $c->fresh()->status]);
        $this->assertStringContainsString('JANE', Payment::sole()->payer_name);
    }

    public static function orders(): array
    {
        return [[['prompt', 'sms', 'c2b']], [['prompt', 'c2b', 'sms']], [['sms', 'prompt', 'c2b']], [['sms', 'c2b', 'prompt']], [['c2b', 'sms', 'prompt']], [['c2b', 'prompt', 'sms']]];
    }

    public function test_a_lost_callback_still_delivers_once_even_when_the_code_comes_late(): void
    {
        $this->buy();
        $c = Checkout::sole();
        $this->result = '0';
        $this->travel(30)->seconds();
        $this->getJson("/buy/$c->token/stage")->assertExactJson(['stage' => 'paid']);
        $this->assertSame(0, Order::count()); // The code may still come.

        $this->travel(3)->minutes();
        app(ShopCheckout::class)->sweep();
        $this->assertSame(['queued', null], [Order::sole()->status->value, Payment::sole()->code()]);

        $this->travelTo($c->created_at->addMinute());
        $this->assertSame('duplicate', $this->sms()['outcome']);
        $this->reply($c->fresh());
        $this->assertSame([1, 'TLT4X1ABCD'], [Order::count(), Payment::sole()->receipt]);
        $this->assertSame('created', $this->sms('TLT4X1ABCE')['outcome']); // A second real payment is a second order.
    }

    public function test_a_lost_callback_finds_the_payment_the_phone_already_reported(): void
    {
        $this->buy();
        $this->sms('TLT4X1ZZZZ', ksh: '50.00');
        $this->sms();
        $this->result = '0';
        $this->travel(30)->seconds();
        app(ShopCheckout::class)->sweep();
        $this->assertSame(2, Order::count());
        $this->assertSame('TLT4X1ABCD', Checkout::sole()->order->payment->receipt);
    }

    public function test_a_till_uses_both_numbers_and_serves_the_number_that_pays(): void
    {
        $this->till();
        $this->get("/shop/{$this->shop->id}")->assertSee('Your M-Pesa number')->assertDontSee('Number that gets the bundle');
        $this->buy(to: '0799 999 999')->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'processrequest') && $r['TransactionType'] === 'CustomerBuyGoodsOnline' && $r['BusinessShortCode'] === '700333' && $r['PartyB'] === '900222');
        $this->sms(tail: '');
        $this->reply(Checkout::sole());
        $this->assertSame('254712345678', Order::sole()->recipient);
    }

    public function test_forged_messages_send_nothing(): void
    {
        $this->buy();
        $c = Checkout::sole();
        $this->reply($c, url: "/api/buy/$c->id/".str_repeat('a', 40))->assertNotFound();
        $this->reply($c, change: ['amount' => 1]);
        $this->reply($c, change: ['id' => 'ws_other']);
        $this->postJson(app(ShopCheckout::class)->callbackUrl($c), ['Body' => ['stkCallback' => 'junk']])->assertOk();
        $this->postJson(app(ShopCheckout::class)->callbackUrl($c), [['x']])->assertOk();
        $this->assertNull($c->fresh()->receipt);

        // The right address, but not from Safaricom: M-Pesa must confirm it, or the agent must look.
        $this->reply($c, ip: '41.90.1.1');
        $this->assertSame(['pending', 0], [$c->fresh()->status, Order::count()]);
        $this->travel(6)->minutes();
        app(ShopCheckout::class)->sweep();
        $this->assertSame(['choose', 'unsure'], [Order::sole()->status->value, Payment::sole()->source]);
        $this->get("/buy/$c->token")->assertSee('The shop is checking your order');
    }

    public function test_unpaid_prompts_make_no_order_and_can_be_tried_again(): void
    {
        $this->buy();
        $c = Checkout::sole();
        $this->buy()->assertSessionHasErrors(['offer_id' => 'A payment is already waiting on that phone. Finish it, or wait a minute and try again.']);
        $this->reply($c, 1032);
        $this->get("/buy/$c->token")->assertSee('cancelled on the phone')->assertSee('Try again');
        $this->buy()->assertSessionHasNoErrors();
        $this->assertSame([2, 0], [Checkout::count(), Order::count()]);

        $this->reply($c->fresh()); // Very late, but real.
        $this->assertSame('queued', Order::sole()->status->value);
    }

    public function test_nobody_can_use_a_shop_to_bother_a_stranger(): void
    {
        foreach (range(1, 5) as $i) {
            $this->buy()->assertSessionHasNoErrors();
            $this->reply(Checkout::latest('id')->first(), 1032);
        }
        $this->buy()->assertSessionHasErrors(['offer_id' => 'That number has had too many prompts. Try again in 30 minutes.']);
        $this->assertSame(5, $this->sent);
        // Nor many strangers from one connection.
        foreach (range(10, 34) as $i) {
            $this->buy(from: "07110000$i")->assertRedirect();
        }
        $this->buy(from: '0711000035')->assertTooManyRequests();
    }

    public function test_no_money_is_asked_for_when_the_shop_cannot_serve(): void
    {
        $refused = function () {
            $this->get("/shop/{$this->shop->id}")->assertOk()->assertDontSee('Buy now')->assertSee('not sending bundles right now');
            $this->buy()->assertSessionHasErrors('offer_id');
        };
        $this->shop->forceFill(['selling_on' => false])->save();
        $refused();
        $this->shop->forceFill(['selling_on' => true])->save();
        Device::query()->update(['last_seen_at' => now()->subHour()]);
        $refused();
        Device::query()->update(['last_seen_at' => now()]);
        Setting::updateOrCreate(['name' => 'tokens_per_order'], ['value' => '1000']);
        $refused();
        $this->assertSame([0, 0], [$this->sent, Checkout::count()]);
    }

    public function test_old_prices_other_shops_and_bad_numbers_are_refused(): void
    {
        $old = $this->shop->offers()->where('price_cents', 2000)->value('id');
        $this->shop->offers()->delete();
        $buy = fn ($offer) => $this->post("/shop/{$this->shop->id}/buy", ['recipient' => '0711222333', 'offer_id' => $offer]);
        $buy($old)->assertSessionHasErrors(['offer_id' => 'The prices have just changed. Choose your bundle again.']);
        $buy('')->assertSessionHasErrors(['offer_id' => 'Choose a bundle first.']);
        $this->buy('12345', '')->assertSessionHasErrors(['recipient'])->assertSessionDoesntHaveErrors(['payer']);
        $this->buy('0711222333', '12345')->assertSessionHasErrors(['payer'])->assertSessionDoesntHaveErrors(['recipient']);
        $other = Agent::where('shop_name', 'Pwani Top Up')->first();
        $this->post("/shop/$other->id/buy", ['recipient' => '0711222333'])->assertNotFound();
        $this->get('/buy/'.str_repeat('a', 40))->assertNotFound();
        $this->assertSame(0, Checkout::count());
    }

    public function test_a_once_a_day_bundle_is_not_sold_twice_to_one_number(): void
    {
        $this->shop->offers()->where('price_cents', 2000)->first()->bundle->update(['once_daily' => true]);
        $this->buy();
        $this->reply(Checkout::sole());
        $this->travel(2)->minutes();
        Device::query()->update(['last_seen_at' => now()]);
        $this->buy()->assertSessionHasErrors('offer_id');
        $this->buy(to: '0711 222 334')->assertSessionHasNoErrors();
    }

    public function test_a_price_change_during_the_payment_keeps_what_was_chosen(): void
    {
        $this->buy();
        $c = Checkout::sole();
        $this->shop->offers()->delete();
        $this->reply($c);
        $this->assertSame([$c->bundle_id, 'queued'], [Order::sole()->bundle_id, Order::sole()->status->value]);
    }

    public function test_a_refused_or_unanswered_push(): void
    {
        $this->pushStatus = 400;
        $this->buy()->assertSessionHasErrors('offer_id');
        $this->assertSame('failed', Checkout::sole()->status);
        $this->actingAs($this->shop->user)->get('/agent/mpesa')->assertSee('Invalid PassKey');
        $this->assertNull(app(MpesaPush::class)->lastProblem()); // Our own prompts are a different matter.
        $this->actingAs(User::where('role', 'admin')->first())->get('/control/mpesa')->assertSee('Invalid PassKey')->assertDontSee('shopkey12345');

        $this->pushStatus = 0;
        $this->buy()->assertSessionHasNoErrors();
        $c = Checkout::latest('id')->first();
        $this->assertSame(['pending', null], [$c->status, $c->checkout_id]);
        $this->reply($c);
        $this->assertSame(1, Order::count());
    }

    public function test_a_shop_without_working_keys_never_uses_ours(): void
    {
        MpesaAccount::query()->update(['passkey' => null]);
        $this->assertFalse(app(MpesaPush::class)->for($this->shop->fresh())->ready());
        $this->get("/shop/{$this->shop->id}")->assertDontSee('Buy now')->assertDontSee('not sending bundles');
        $this->buy()->assertNotFound();
        $this->connect();
        $this->shop->update(['pay_number' => '555111']);
        $this->buy()->assertNotFound();
        $this->actingAs($this->shop->user)->get('/agent/mpesa')->assertSee('Your payment number has changed');
        $this->connect(['pay_number' => '555111']);
        DB::table('mpesa_accounts')->update(['consumer_key' => 'not encrypted with this APP_KEY']);
        $this->get('/agent/mpesa')->assertOk()->assertSee('must be entered again');
        $this->buy()->assertNotFound();
        $this->assertSame(0, $this->sent);
        $this->post('/agent/mpesa', self::KEYS)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(app(MpesaPush::class)->for($this->shop->fresh())->ready());
    }

    public function test_an_agent_saves_only_keys_that_work_and_they_are_never_shown(): void
    {
        MpesaAccount::query()->delete();
        $this->actingAs($this->shop->user);
        $save = fn (array $change = []) => $this->post('/agent/mpesa', $change + self::KEYS);
        $save(['consumer_key' => 'wrongkey12345'])->assertSessionHasErrors('consumer_key');
        $this->assertNull(session()->getOldInput('passkey'));
        $save(['passkey' => 'bad "key" here'])->assertSessionHasErrors('passkey');
        $this->post('/agent/mpesa', ['consumer_key' => 'shopkey12345'])->assertSessionHasErrors('consumer_secret');
        $this->assertSame(0, MpesaAccount::count());

        $save(['passkey' => ''])->assertSessionHasNoErrors();
        $this->get('/agent/mpesa')->assertSee('Passkey missing')->assertSee('Connect my Paybill');
        $this->post('/agent/mpesa', ['passkey' => 'shoppasskey12345'])->assertSessionHasNoErrors();
        $this->assertTrue(app(MpesaPush::class)->for($this->shop->fresh())->ready());
        $this->post('/agent/mpesa', ['consumer_key' => 'wrongkey12345', 'consumer_secret' => 'shopsecret12345'])->assertSessionHasErrors();
        $this->assertSame('shopkey12345', MpesaAccount::sole()->consumer_key);

        $page = $this->get('/agent/mpesa')->assertSee('Leave empty to keep it')->getContent();
        $stored = json_encode([DB::table('mpesa_accounts')->get(), AuditLog::all(), MpesaAccount::sole()]);
        $file = (new BackupService($folder = sys_get_temp_dir().'/pap-'.bin2hex(random_bytes(4))))->run();
        foreach (self::KEYS as $secret) {
            $this->assertStringNotContainsString($secret, $page.$stored.implode('', gzfile($file)));
        }
        unlink($file);
        rmdir($folder);

        $this->delete('/agent/mpesa')->assertSessionHasNoErrors();
        $this->assertSame(0, MpesaAccount::count());
    }

    public function test_a_till_needs_its_store_number_and_new_keys_after_a_change(): void
    {
        $this->shop->update(['pay_type' => 'till', 'pay_number' => '900222']);
        $this->actingAs($this->shop->user)->post('/agent/mpesa', self::KEYS)->assertSessionHasErrors('shortcode');
        $this->post('/agent/mpesa', ['shortcode' => '700333'])->assertSessionHasErrors('consumer_key'); // Not the old number's keys.
        $this->post('/agent/mpesa', ['shortcode' => '700333'] + self::KEYS)->assertSessionHasNoErrors();
        $this->assertSame(['till', '900222', '700333'], array_values(MpesaAccount::sole()->only('pay_type', 'pay_number', 'shortcode')));
    }

    public function test_a_one_shilling_test_proves_the_passkey(): void
    {
        $this->actingAs($this->shop->user)->post('/agent/mpesa/test', ['test_phone' => 'x'])->assertSessionHasErrors('test_phone');
        $this->post('/agent/mpesa/test', ['test_phone' => '0712345678'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'processrequest') && $r['Amount'] === 1 && $r['PartyB'] === '555000' && $r['AccountReference'] === 'TEST');
        $this->get('/agent/mpesa')->assertSee('Look at your phone');
        $this->getJson('/agent/mpesa/test')->assertJson(['status' => 'pending']);
        $this->result = '0';
        $this->travel(15)->seconds();
        $this->getJson('/agent/mpesa/test')->assertJson(['status' => 'done']);
        $this->get('/agent/mpesa')->assertSee('M-Pesa confirmed the payment');
        $this->sms('TLT4X1TEST', ' Account Number TEST', '1.00');
        $this->assertSame(0, Order::count());
        $this->postJson('/api/pay/test')->assertOk();

        config(['services.mpesa.callback_base' => 'http://127.0.0.1:8000']);
        $this->post('/agent/mpesa/test', ['test_phone' => '0712345678'])->assertSessionHasErrors('test_phone');
    }

    public function test_the_admin_connects_our_own_app_on_the_page(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        $this->app->useEnvironmentPath(dirname($file))->loadEnvironmentFrom(basename($file));
        config(['services.mpesa.key' => null, 'services.mpesa.secret' => null, 'services.mpesa.passkey' => null]);
        Setting::where('name', 'company_pay_number')->delete();
        $keys = ['env' => 'live', 'type' => 'paybill', 'shortcode' => '600111', 'consumer_key' => 'ourkey12345', 'consumer_secret' => 'oursecret12345', 'passkey' => 'ourpasskey12345'];
        $this->actingAs(User::where('role', 'finance')->first())->post('/control/mpesa', $keys)->assertForbidden();
        $this->actingAs(User::where('role', 'admin')->first());
        $this->get('/control/mpesa')->assertOk()->assertSee('Not connected');
        $this->post('/control/mpesa', ['passkey' => ''] + $keys)->assertSessionHasErrors('passkey');
        $this->post('/control/mpesa', ['type' => 'till'] + $keys)->assertSessionHasErrors('till');
        $this->post('/control/mpesa', ['consumer_key' => 'wrongkey12345'] + $keys)->assertSessionHasErrors('consumer_key');
        $this->assertSame('', file_get_contents($file));

        $this->post('/control/mpesa', $keys)->assertSessionHasNoErrors();
        $env = file_get_contents($file);
        foreach (['MPESA_ENV="live"', 'MPESA_SHORTCODE="600111"', 'MPESA_CONSUMER_KEY="ourkey12345"', 'MPESA_PASSKEY="ourpasskey12345"'] as $line) {
            $this->assertStringContainsString($line, $env);
        }
        $this->assertSame('600111', Setting::read('company_pay_number'));
        $this->assertStringNotContainsString('oursecret12345', $this->get('/control/mpesa')->assertSee('Connected')->getContent().AuditLog::all());

        $this->post('/control/mpesa', ['shortcode' => '600222', 'consumer_key' => '', 'consumer_secret' => '', 'passkey' => ''] + $keys)->assertSessionHasErrors('consumer_key'); // A new number needs its own keys.
        $this->post('/control/mpesa', ['consumer_key' => '', 'consumer_secret' => '', 'passkey' => 'newpasskey12345'] + $keys)->assertSessionHasNoErrors();
        $this->assertStringContainsString('MPESA_CONSUMER_KEY="ourkey12345"', file_get_contents($file));
        $this->assertStringContainsString('MPESA_PASSKEY="newpasskey12345"', file_get_contents($file));
        $this->delete('/control/mpesa')->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('ourkey12345', file_get_contents($file));
        unlink($file);
    }

    public function test_practice_purchases_exist_only_on_a_developers_computer(): void
    {
        MpesaAccount::query()->delete();
        $this->app['env'] = 'production';
        $this->assertFalse(app(ShopCheckout::class)->available($this->shop->fresh()));
        $this->app['env'] = 'local';
        $post = fn (string $phone) => $this->withSession(['_token' => 't'])->post("/shop/{$this->shop->id}/buy", ['_token' => 't', 'recipient' => $phone, 'offer_id' => $this->shop->offers()->value('id')])->assertSessionHasNoErrors();
        $post('0711222333');
        $post('0711222000');
        $this->travel(10)->seconds();
        $this->assertSame(['sending', 'unpaid'], Checkout::orderBy('id')->get()->map(fn ($c) => $this->getJson("/buy/$c->token/stage")->json('stage'))->all());
        $this->assertSame([1, 0], [Order::count(), $this->sent]);
    }
}
