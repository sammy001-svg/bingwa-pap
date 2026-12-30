<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\TokenEntry;
use App\Models\TokenPackage;
use App\Models\TokenPurchase;
use App\Models\User;
use App\Services\TokenCheckout;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MpesaPromptTest extends TestCase
{
    use RefreshDatabase;

    private Agent $shop;

    /** What the pretend M-Pesa answers. */
    private array $push = ['ResponseCode' => '0', 'CheckoutRequestID' => 'ws_1'];

    private int $pushStatus = 200;

    private string $result = 'busy';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->actingAs($this->shop->user);
        config(['services.mpesa' => ['live' => true, 'type' => 'paybill', 'shortcode' => '600111', 'till' => null, 'key' => 'k', 'secret' => 's', 'passkey' => 'p', 'callback_base' => 'https://pap.test']]);
        Http::preventStrayRequests();
        Http::fake([
            'api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'tok', 'expires_in' => '3599']),
            'api.safaricom.co.ke/mpesa/stkpush/*' => fn () => $this->pushStatus ? Http::response($this->push, $this->pushStatus) : throw new ConnectionException('timeout'),
            'api.safaricom.co.ke/mpesa/stkpushquery/*' => fn ($r) => $this->result === 'busy'
                ? Http::response(['errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed'], 500)
                : Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => $r['CheckoutRequestID'], 'ResultCode' => $this->result]),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (Agent::all() as $agent) {
            $this->assertSame((int) TokenEntry::where('agent_id', $agent->id)->sum('change'), $agent->tokens);
        }
        parent::tearDown();
    }

    private function buy(string $phone = '0712 345 678')
    {
        return $this->post('/agent/tokens/prompt', ['package_id' => TokenPackage::where('tokens', 50)->first()->id, 'phone' => $phone]);
    }

    private function reply(TokenPurchase $p, int $code = 0, array $change = [], ?string $url = null)
    {
        $said = $change + ['id' => 'ws_1', 'amount' => $p->price_cents / 100, 'receipt' => 'TLT4X1ABCD'];
        $body = ['MerchantRequestID' => 'm', 'CheckoutRequestID' => $said['id'], 'ResultCode' => $code, 'ResultDesc' => 'x'];
        if ($code === 0) {
            $body['CallbackMetadata'] = ['Item' => [['Name' => 'Amount', 'Value' => $said['amount']], ['Name' => 'MpesaReceiptNumber', 'Value' => $said['receipt']], ['Name' => 'Balance'], ['Name' => 'PhoneNumber', 'Value' => 254712345678]]];
        }

        return $this->postJson($url ?? app(TokenCheckout::class)->callbackUrl($p), ['Body' => ['stkCallback' => $body]]);
    }

    private function tokens(): int
    {
        return $this->shop->fresh()->tokens;
    }

    public function test_paying_adds_the_tokens_by_itself(): void
    {
        $this->buy()->assertRedirect('/agent/tokens')->assertSessionHasNoErrors();
        $p = TokenPurchase::sole();
        Http::assertSent(fn ($r) => ! str_contains($r->url(), 'processrequest') || (
            $r['TransactionType'] === 'CustomerPayBillOnline' && $r['Amount'] === $p->price_cents / 100 && $r['PartyA'] === '254712345678' && $r['PartyB'] === '600111'
            && $r['AccountReference'] === "PAP{$this->shop->id}" && base64_decode($r['Password']) === '600111p'.$r['Timestamp']
            && str_starts_with($r['CallBackURL'], 'https://pap.test/api/pay/') && ! preg_match('/mpesa|safaricom/i', $r['CallBackURL'])));
        $this->get('/agent/tokens')->assertSee('Look at your phone')->assertSee("/agent/tokens/payment/$p->id");
        $this->getJson("/agent/tokens/payment/$p->id")->assertJson(['status' => 'pending']);

        $this->result = '0';
        $this->reply($p)->assertOk()->assertJson(['ResultCode' => 0]);
        $this->assertSame(70, $this->tokens());
        $this->getJson("/agent/tokens/payment/$p->id")->assertJson(['status' => 'approved']);
        $this->get('/agent/tokens')->assertSee('TLT4X1ABCD')->assertSee('Tokens added');

        $this->reply($p);
        app(TokenCheckout::class)->sweep();
        $this->post('/agent/tokens', ['package_id' => TokenPackage::first()->id, 'receipt' => 'TLT4X1ABCD'])->assertSessionHasErrors('receipt');
        $this->assertSame(70, $this->tokens());
    }

    public function test_a_till_payment_uses_both_numbers(): void
    {
        config(['services.mpesa.type' => 'till', 'services.mpesa.till' => '900222']);
        $this->buy()->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'processrequest') && $r['TransactionType'] === 'CustomerBuyGoodsOnline' && $r['BusinessShortCode'] === '600111' && $r['PartyB'] === '900222');
    }

    public function test_forged_messages_add_nothing(): void
    {
        $this->buy();
        $p = TokenPurchase::sole();
        $this->reply($p, url: "/api/pay/$p->id/".str_repeat('a', 40))->assertNotFound();
        $this->reply($p); // Right address, but M-Pesa does not confirm it.
        $this->assertSame(20, $this->tokens());

        $this->result = '0';
        TokenPurchase::query()->update(['receipt' => null]);
        $this->reply($p, change: ['amount' => 1]);
        $this->reply($p, change: ['id' => 'ws_other']);
        $this->postJson(app(TokenCheckout::class)->callbackUrl($p), ['Body' => ['stkCallback' => 'junk']])->assertOk();
        $this->postJson(app(TokenCheckout::class)->callbackUrl($p), [['x']])->assertOk();
        $this->assertNull($p->fresh()->receipt);
        $this->assertSame(20, $this->tokens());
    }

    public function test_a_lost_callback_is_found_by_the_page_or_the_clock_and_the_code_is_filled_in_later(): void
    {
        $this->buy();
        $p = TokenPurchase::sole();
        $this->result = '0';
        $this->getJson("/agent/tokens/payment/$p->id")->assertJson(['status' => 'pending']);
        $this->travel(30)->seconds();
        app(TokenCheckout::class)->sweep();
        $this->assertSame(70, $this->tokens());
        $this->reply($p);
        $this->assertSame('TLT4X1ABCD', $p->fresh()->approved_receipt);
        $this->assertSame(70, $this->tokens());
    }

    #[DataProvider('refusals')]
    public function test_unpaid_prompts_add_nothing(int $code, string $words): void
    {
        $this->buy();
        $p = TokenPurchase::sole();
        $this->reply($p, $code);
        $this->assertSame('failed', $p->fresh()->status);
        $this->get('/agent/tokens')->assertSee($words)->assertSee('Pay with M-Pesa');
        $this->push['CheckoutRequestID'] = 'ws_2';
        $this->buy()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(20, $this->tokens());
    }

    public static function refusals(): array
    {
        return [[1032, 'cancelled on the phone'], [1, 'not enough money'], [2001, 'PIN was wrong'], [1037, 'did not answer']];
    }

    public function test_waiting_never_blocks_the_next_try(): void
    {
        $this->buy();
        $p = TokenPurchase::sole();
        foreach (range(1, 20) as $i) {
            $this->getJson("/agent/tokens/payment/$p->id")->assertOk();
        }
        $this->reply($p, 1032);
        $this->push['CheckoutRequestID'] = 'ws_2';
        $this->buy()->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_an_unknown_result_is_neither_paid_nor_failed(): void
    {
        $this->buy();
        $p = TokenPurchase::sole();
        $this->result = '4999';
        $this->reply($p, 4999);
        $this->travel(30)->seconds();
        $this->getJson("/agent/tokens/payment/$p->id")->assertJson(['status' => 'pending']);
        $this->travel(2)->days();
        app(TokenCheckout::class)->sweep();
        $this->assertSame('failed', $p->fresh()->status);

        $this->result = '0';
        $this->reply($p); // Very late, but real.
        $this->assertSame(70, $this->tokens());
    }

    public function test_no_answer_to_the_push_still_finds_the_payment(): void
    {
        $this->pushStatus = 0;
        $this->buy()->assertSessionHasNoErrors();
        $p = TokenPurchase::sole();
        $this->assertSame(['pending', null], [$p->status, $p->checkout_id]);
        $this->result = '0';
        $this->reply($p);
        $this->assertSame(70, $this->tokens());
    }

    public function test_a_refused_push_says_so_and_tells_the_admin_why(): void
    {
        [$this->push, $this->pushStatus] = [['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid PassKey'], 400];
        $this->buy()->assertSessionHasErrors('phone');
        $this->assertSame('failed', TokenPurchase::sole()->status);
        $this->actingAs(User::where('role', 'admin')->first())->get('/control/tokens')->assertSee('Invalid PassKey')->assertSee('Not paid');
    }

    public function test_only_one_prompt_at_a_time_and_only_real_numbers(): void
    {
        $this->buy('12345')->assertSessionHasErrors('phone');
        $this->buy()->assertSessionHasNoErrors();
        $this->buy()->assertSessionHasErrors('phone');
        $this->assertSame(1, TokenPurchase::count());
    }

    public function test_a_code_approved_by_hand_is_not_added_again(): void
    {
        $this->buy();
        $p = TokenPurchase::sole();
        $this->post('/agent/tokens', ['package_id' => TokenPackage::where('tokens', 50)->first()->id, 'receipt' => 'TLT4X1ABCD'])->assertSessionHasNoErrors();
        $claim = TokenPurchase::where('method', 'code')->sole();
        $finance = User::where('role', 'finance')->first();
        $this->actingAs($finance)->post("/control/tokens/$claim->id/review", ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->result = '0';
        $this->reply($p); // The callback came late.
        $this->assertSame([70, 'rejected'], [$this->tokens(), $p->fresh()->status]);
    }

    public function test_a_typed_code_closes_when_the_prompt_is_confirmed(): void
    {
        $this->buy();
        $this->post('/agent/tokens', ['package_id' => TokenPackage::first()->id, 'receipt' => 'TLT4X1ABCD'])->assertSessionHasNoErrors();
        $this->result = '0';
        $this->reply(TokenPurchase::where('method', 'prompt')->sole());
        $this->assertSame([70, 'rejected'], [$this->tokens(), TokenPurchase::where('method', 'code')->sole()->status]);
    }

    public function test_finance_can_finish_a_paid_prompt_that_stays_unconfirmed(): void
    {
        $this->buy();
        $p = TokenPurchase::sole();
        $this->reply($p);
        $finance = User::where('role', 'finance')->first();
        $this->actingAs($finance)->get('/control/tokens')->assertSee('Nothing to check');
        $this->travel(11)->minutes();
        $this->get('/control/tokens')->assertSee('has not answered our check');
        $this->post("/control/tokens/$p->id/review", ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->result = '0';
        $this->reply($p);
        app(TokenCheckout::class)->sweep();
        $this->assertSame(70, $this->tokens());
    }

    public function test_other_shops_and_missing_keys(): void
    {
        $this->buy();
        $id = TokenPurchase::sole()->id;
        $this->actingAs(Agent::where('shop_name', 'Pwani Top Up')->first()->user)->getJson("/agent/tokens/payment/$id")->assertNotFound();
        config(['services.mpesa.key' => null]);
        $this->buy()->assertNotFound();
        $this->get('/agent/tokens')->assertDontSee('Pay with M-Pesa')->assertSee('I have paid');
    }

    public function test_practice_payments_exist_only_on_a_developers_computer(): void
    {
        config(['services.mpesa.key' => null]);
        $this->assertFalse(app(TokenCheckout::class)->available());
        $this->app['env'] = 'production';
        $this->assertFalse(app(TokenCheckout::class)->available());
        $this->app['env'] = 'local';
        $this->withSession(['_token' => 't'])->post('/agent/tokens/prompt', ['_token' => 't', 'package_id' => TokenPackage::where('tokens', 50)->first()->id, 'phone' => '0712345678'])->assertSessionHasNoErrors();
        $this->travel(10)->seconds();
        $this->getJson('/agent/tokens/payment/'.TokenPurchase::sole()->id)->assertJson(['status' => 'approved']);
        $this->assertSame(70, $this->tokens());
        Http::assertNothingSent();
    }

    public function test_setup_saves_only_keys_that_work(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        $this->app->useEnvironmentPath(dirname($file))->loadEnvironmentFrom(basename($file));
        $run = fn () => $this->artisan('bingwa:mpesa-setup')->expectsQuestion('Which keys are these?', 'live')->expectsQuestion('Agents pay for tokens to a', 'paybill')
            ->expectsQuestion('Paybill number', '600111')->expectsQuestion('Consumer key (nothing shows while you type or paste)', 'consumerkey123')
            ->expectsQuestion('Consumer secret', 'consumersecret123');
        $run()->expectsQuestion('Passkey', 'bad "key"')->assertFailed()->run();
        $this->assertSame('', file_get_contents($file));
        $run()->expectsQuestion('Passkey', 'passkey1234567')->assertSuccessful()->run();
        $this->assertStringContainsString('MPESA_SHORTCODE="600111"', file_get_contents($file));
        unlink($file);
    }
}
