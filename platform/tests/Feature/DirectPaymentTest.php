<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Device;
use App\Models\MpesaAccount;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Services\DirectPayments;
use App\Services\OrderService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DirectPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Agent $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->shop->forceFill(['selling_on' => true, 'pay_type' => 'paybill', 'pay_number' => '555000', 'direct_number' => '555000', 'direct_at' => now()])->save();
        config(['services.mpesa.live' => true, 'services.mpesa.callback_base' => 'https://pap.test']);
        Http::preventStrayRequests();
    }

    private function pay(array $change = [], string $ip = '196.201.214.200', ?string $url = null)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson($url ?? app(DirectPayments::class)->url($this->shop), $change + [
            'TransactionType' => 'Pay Bill', 'TransID' => 'RKL51ZDR4F', 'TransTime' => now('Africa/Nairobi')->format('YmdHis'), 'TransAmount' => '20.00',
            'BusinessShortCode' => '555000', 'BillRefNumber' => '0711222333', 'InvoiceNumber' => '', 'OrgAccountBalance' => '25.00', 'ThirdPartyTransID' => '',
            'MSISDN' => '2547 ***** 126', 'FirstName' => 'NICHOLAS', 'MiddleName' => 'null', 'LastName' => '',
        ]);
    }

    private function sms(string $code = 'RKL51ZDR4F', string $ksh = '20.00', string $account = '0711222333'): array
    {
        $at = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');

        return app(OrderService::class)->receive($this->shop->fresh(), 'MPESA', "$code Confirmed. on $at Ksh$ksh received from NICHOLAS KE 0712345678. Account Number $account New Utility balance is Ksh1.00.");
    }

    public function test_a_payment_from_safaricom_is_delivered_and_receipted_without_any_sms_on_the_phone(): void
    {
        $this->pay()->assertOk()->assertExactJson(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);
        $order = Order::sole();
        $this->assertSame(['queued', '254711222333'], [$order->status->value, $order->recipient]);
        $this->assertSame(['direct', 'NICHOLAS', null], [$order->payment->source, $order->payment->payer_name, $order->payment->payer_phone]);

        $phone = (new Device(['name' => 'One']))->forceFill(['agent_id' => $this->shop->id, 'token_hash' => hash('sha256', 't')]);
        $phone->save();
        $this->postJson('/api/device/orders/next', [], ['Authorization' => 'Bearer t'])->assertJsonPath('order.recipient', '254711222333');
        $this->postJson("/api/device/orders/$order->id/result", ['attempt' => 1, 'result' => 'delivered'], ['Authorization' => 'Bearer t'])->assertOk()->assertJson(['receipt_sms' => null]);
        $this->assertSame('254711222333', SmsLog::where('kind', 'receipt')->sole()->phone);
    }

    public function test_the_same_payment_never_makes_two_orders(): void
    {
        $this->pay();
        $this->pay();
        $this->assertSame('duplicate', $this->sms()['outcome']);
        $this->assertSame([1, 1], [Payment::count(), Order::count()]);
        $this->assertSame('254712345678', Payment::sole()->payer_phone);

        $this->sms('AAAAAAAAA1');
        $this->pay(['TransID' => 'AAAAAAAAA1']);
        $this->assertSame(2, Order::count());
    }

    public function test_forged_payments_never_send_a_bundle(): void
    {
        $this->pay(url: "/api/paid/{$this->shop->id}/".str_repeat('a', 40))->assertNotFound();
        $other = Agent::where('shop_name', 'Pwani Top Up')->first();
        $this->pay(url: "/api/paid/$other->id/".app(DirectPayments::class)->key($this->shop->id))->assertNotFound();
        $this->assertSame(0, Payment::count());

        $this->pay(ip: '41.90.1.1')->assertOk();
        $this->assertSame(['choose', 'unsure'], [Order::sole()->status->value, Payment::sole()->source]);
        $this->assertSame(1, SmsLog::where('kind', 'notice')->count());
        $this->pay(['TransID' => 'AAAAAAAAA2', 'BusinessShortCode' => '999999']);
        $this->assertSame(['choose', 'choose'], Order::all()->map(fn ($o) => $o->status->value)->all());

        // The real M-Pesa message proves the first one, but not when the amount is different.
        $this->sms('AAAAAAAAA2', '50.00');
        $this->sms();
        $this->assertSame(['queued', 'choose'], Order::orderBy('id')->get()->map(fn ($o) => $o->status->value)->all());
    }

    public function test_unclear_payments_wait_and_the_agent_gets_one_text(): void
    {
        $this->pay(['TransID' => 'AAAAAAAAA1', 'BillRefNumber' => 'JANE']); // no number to serve
        $this->pay(['TransID' => 'AAAAAAAAA2', 'BillRefNumber' => '071122233']); // typing mistake
        $this->pay(['TransID' => 'AAAAAAAAA3', 'TransAmount' => 33]);
        $this->pay(['TransID' => 'AAAAAAAAA4', 'TransTime' => '20240101090000']);
        $this->assertSame(array_fill(0, 4, 'choose'), Order::all()->map(fn ($o) => $o->status->value)->all());
        $this->assertSame(1, SmsLog::where('kind', 'notice')->count());

        $this->sms('AAAAAAAAA1', account: 'JANE'); // the phone knows the full number
        $this->assertSame(['queued', '254712345678'], [Order::first()->status->value, Order::first()->recipient]);
    }

    public function test_junk_is_ignored(): void
    {
        foreach ([['TransID' => 'x'], ['TransID' => ['a']], ['TransAmount' => '-20'], ['TransAmount' => '0.00'], ['TransAmount' => '1e9'], ['TransAmount' => null]] as $bad) {
            $this->pay($bad)->assertOk();
        }
        $this->assertSame(0, Payment::count());
        $this->pay(['TransTime' => '20269999999999'])->assertOk();
        $this->assertSame(1, Payment::count());
    }

    public function test_token_payments_to_the_same_paybill_are_not_bundles(): void
    {
        Setting::updateOrCreate(['name' => 'company_pay_number'], ['value' => '555000']);
        $this->pay(['BillRefNumber' => 'PAP7']);
        $this->sms(account: 'PAP7');
        $this->assertSame(0, Payment::count());
        Setting::updateOrCreate(['name' => 'company_pay_number'], ['value' => '555999']);
        $this->pay(['BillRefNumber' => 'PAP7']);
        $this->assertSame(1, Payment::count());
    }

    public function test_connecting_registers_once_with_the_saved_keys(): void
    {
        $this->shop->forceFill(['direct_number' => null, 'direct_at' => null])->save();
        $answer = ['ResponseCode' => '0', 'ResponseDescription' => 'Success'];
        $status = 200;
        Http::fake(['*/oauth/*' => fn ($r) => Http::response($r->hasHeader('Authorization', 'Basic '.base64_encode('goodkey12345:goodsecret12345')) ? ['access_token' => 'tok'] : [], 200),
            '*/c2b/v2/registerurl' => function () use (&$answer, &$status) {
                return $status ? Http::response($answer, $status) : throw new ConnectionException('timeout');
            }]);
        Log::spy();
        $connect = fn () => $this->actingAs($this->shop->user)->post('/agent/mpesa/direct');
        $connect()->assertSessionHasErrors(['direct' => 'Save your consumer key and secret first.']);
        $account = MpesaAccount::create(['agent_id' => $this->shop->id, 'pay_type' => 'paybill', 'pay_number' => '555000', 'shortcode' => '555000', 'consumer_key' => 'wrongkey12345', 'consumer_secret' => 'goodsecret12345']);
        $connect()->assertSessionHasErrors('direct');
        $account->update(['consumer_key' => 'goodkey12345']);
        [$answer, $status] = [['errorCode' => '500.003.1001', 'errorMessage' => 'Urls are already registered.'], 500];
        $connect()->assertSessionHasErrors(['direct' => 'This Paybill already sends its payments to another system. Delete the old address in the Daraja portal, under Self Services, URL Management, then try again.']);
        $status = 0;
        $connect()->assertSessionHasErrors('direct');
        $this->assertFalse($this->shop->fresh()->hasDirectPayments());

        [$answer, $status] = [['ResponseCode' => '0'], 200];
        $connect()->assertSessionHasNoErrors();
        $this->assertTrue($this->shop->fresh()->hasDirectPayments());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'registerurl') && $r['ShortCode'] === '555000' && $r['ResponseType'] === 'Completed'
            && $r['ConfirmationURL'] === app(DirectPayments::class)->url($this->shop) && ! preg_match('/mpesa|safaricom|exe|cmd|sql|query/i', $r['ConfirmationURL'].$r['ValidationURL']));
        $this->assertDatabaseMissing('audit_logs', ['details' => 'goodsecret12345']);
        $this->get('/agent/mpesa')->assertOk()->assertSee('has reported payments to us')->assertDontSee('goodkey12345');
        $this->postJson(app(DirectPayments::class)->url($this->shop).'/check')->assertOk()->assertJson(['ResultCode' => '0']);

        $this->post('/agent/settings', ['pay_type' => 'paybill', 'pay_number' => '555111']);
        $this->assertFalse($this->shop->fresh()->hasDirectPayments());
        $this->travel(2)->minutes(); // Past the limit on tries.
        $this->post('/agent/settings', ['pay_type' => 'till', 'pay_number' => '555111']);
        $connect()->assertSessionHasErrors('direct');
        $this->get('/agent/mpesa')->assertSee('works with a Paybill only');
    }

    public function test_a_lost_answer_from_safaricom_fixes_itself_with_the_first_payment(): void
    {
        $this->shop->forceFill(['direct_number' => null, 'direct_at' => null])->save();
        $this->pay(ip: '41.90.1.1');
        $this->assertFalse($this->shop->fresh()->hasDirectPayments());
        $this->pay(['TransID' => 'AAAAAAAAA1']);
        $this->assertTrue($this->shop->fresh()->hasDirectPayments());
        $this->assertSame('queued', Order::latest('id')->first()->status->value);
    }

    public function test_a_computer_without_https_cannot_connect(): void
    {
        config(['services.mpesa.callback_base' => 'http://127.0.0.1:8000']);
        MpesaAccount::create(['agent_id' => $this->shop->id, 'pay_type' => 'paybill', 'pay_number' => '555000', 'shortcode' => '555000', 'consumer_key' => 'goodkey12345', 'consumer_secret' => 'goodsecret12345']);
        $this->actingAs($this->shop->user)->post('/agent/mpesa/direct')->assertSessionHasErrors('direct');
        Http::assertNothingSent();
    }
}
