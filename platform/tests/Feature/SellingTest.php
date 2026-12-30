<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Bundle;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\OrderService;
use App\Support\MpesaMessage;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SellingTest extends TestCase
{
    use RefreshDatabase;

    private Agent $shop;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->token = $this->pair();
        $this->shop->forceFill(['selling_on' => true])->save();
        Setting::updateOrCreate(['name' => 'receipts_by'], ['value' => 'phone']);
    }

    private function pair(): string
    {
        $code = $this->actingAs($this->shop->user)->post('/agent/phones', ['name' => 'Shop phone'])->getSession()->get('pair_code');
        $token = $this->postJson('/api/device/pair', ['code' => strtolower($code)])->assertOk()->json('token');
        $this->postJson('/api/device/pair', ['code' => $code])->assertStatus(422);

        return $token;
    }

    private function phone(string $path, array $data = [], ?string $token = null)
    {
        return $this->postJson("/api/device/$path", $data, ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }

    private function pay(string $receipt = 'TLT4X1ABCD', string $amount = '20.00', string $account = '0711222333', string $from = 'JANE WANJIKU 0712345678')
    {
        $at = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');

        return $this->phone('messages', ['sender' => 'MPESA', 'text' => "$receipt Confirmed. on $at Ksh$amount received from $from. Account Number $account New Utility balance is Ksh1,020.00."]);
    }

    private function take(): array
    {
        return $this->phone('orders/next')->assertOk()->json('order');
    }

    private function answer(array $order, string $result)
    {
        return $this->phone("orders/{$order['id']}/result", ['attempt' => $order['attempt'], 'result' => $result]);
    }

    public function test_payment_becomes_the_exact_bundle_for_the_account_number(): void
    {
        $this->pay()->assertJson(['outcome' => 'created', 'status' => 'queued']);
        $order = $this->take();
        $this->assertSame(['254711222333', '1GB, 1 hour', '*180#', true], [$order['recipient'], $order['bundle'], $order['ussd_code'], $order['dial']]);
        $sms = $this->answer($order, 'delivered')->assertOk()->json('receipt_sms');
        $this->assertSame('254712345678', $sms['to']);
        $this->assertStringContainsString('TLT4X1ABCD', $sms['text']);
        $this->assertStringContainsString('Hi Jane', $sms['text']);
        $this->assertNull($this->phone('orders/next')->json('order'));
        $this->get('/agent')->assertSee('KES 20')->assertSee('Delivered');
    }

    public function test_same_message_twice_makes_one_order(): void
    {
        $this->pay();
        $this->pay()->assertJson(['outcome' => 'duplicate']);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Payment::count());
    }

    public function test_only_mpesa_messages_count(): void
    {
        $this->phone('messages', ['sender' => '0712345678', 'text' => 'TLT4X1ABCD Confirmed. Ksh20.00 received from A 0712345678.'])->assertJson(['outcome' => 'ignored']);
        $this->phone('messages', ['sender' => 'MPESA', 'text' => 'TLT4X1ABCE Confirmed. Ksh20.00 sent to JOHN 0712345678 on 1/1/26.'])->assertJson(['outcome' => 'ignored']);
        $this->assertSame(0, Payment::count());
    }

    public function test_unclear_payments_wait_for_the_agent(): void
    {
        $this->pay('AAAAAAAAA1', '33.00')->assertJson(['status' => 'choose']);
        $this->pay('AAAAAAAAA2', '20.00', '07112223')->assertJson(['status' => 'choose']);
        $this->pay('AAAAAAAAA3', '20.00', 'JANE', 'JANE 0712***678')->assertJson(['status' => 'choose']);
        $this->phone('messages', ['sender' => 'MPESA', 'text' => 'AAAAAAAAA4 Confirmed. on 1/1/26 at 9:00 AM Ksh20.00 received from JANE 0712345678.'])->assertJson(['status' => 'choose']);
        $this->assertNull($this->phone('orders/next')->json('order'));

        $odd = Order::first();
        $this->post("/agent/orders/$odd->id", ['action' => 'send', 'offer_id' => $this->shop->offers()->first()->id])->assertSessionHasNoErrors();
        $this->assertSame($odd->id, $this->take()['id']);
    }

    public function test_busy_retries_then_stops(): void
    {
        $this->pay();
        foreach (range(1, OrderService::MAX_BUSY_TRIES) as $i) {
            $this->answer($this->take(), 'busy')->assertOk();
            $this->assertNull($this->phone('orders/next')->json('order'));
            $this->travel(5)->minutes();
        }
        $this->assertSame('failed', Order::first()->status->value);
    }

    public function test_a_lost_phone_never_causes_a_second_bundle(): void
    {
        $this->pay();
        $order = $this->take();
        $again = $this->take();
        $this->assertSame($order['id'], $again['id']);
        $this->assertFalse($again['dial']);

        $this->travel(6)->minutes();
        $this->assertNull($this->phone('orders/next')->json('order'));
        $this->assertSame('check', Order::first()->status->value);

        $this->post("/agent/orders/{$order['id']}", ['action' => 'send'])->assertSessionHasNoErrors();
        $this->answer($order, 'delivered')->assertStatus(409);
        $second = $this->take();
        $this->answer($order, 'delivered')->assertStatus(409);
        $this->answer($second, 'delivered')->assertOk();
        $this->answer($second, 'delivered')->assertStatus(409);
    }

    public function test_unknown_result_is_never_retried_alone(): void
    {
        $this->pay();
        $order = $this->take();
        $this->answer($order, 'unknown')->assertJson(['status' => 'check', 'receipt_sms' => null]);
        $this->travel(1)->hours();
        $this->assertNull($this->phone('orders/next')->json('order'));
        $this->post("/agent/orders/{$order['id']}", ['action' => 'arrived'])->assertSessionHasNoErrors();
        $this->assertSame('delivered', Order::first()->status->value);
    }

    public function test_reversal_cancels_an_unsent_order_and_blocks_resending(): void
    {
        $this->pay();
        $this->phone('messages', ['sender' => 'MPESA', 'text' => 'TLT9Z9ZZZZ Confirmed. Transaction TLT4X1ABCD of Ksh20.00 has been reversed.'])->assertJson(['outcome' => 'reversed', 'status' => 'cancelled']);
        $this->assertNull($this->phone('orders/next')->json('order'));
        $this->post('/agent/orders/'.Order::first()->id, ['action' => 'send'])->assertSessionHasErrors('action');
    }

    public function test_pausing_suspending_and_removing_stop_sales(): void
    {
        $this->pay();
        $this->post('/agent/selling', ['on' => 0]);
        $this->assertNull($this->phone('orders/next')->json('order'));
        $this->post('/agent/selling', ['on' => 1]);
        $this->shop->fresh()->forceFill(['status' => 'suspended'])->save();
        $this->assertNull($this->phone('orders/next')->json('order'));
        $this->shop->fresh()->forceFill(['status' => 'approved'])->save();
        $this->delete('/agent/phones/'.$this->shop->devices()->first()->id);
        $this->phone('orders/next')->assertUnauthorized();
        $this->phone('orders/next', [], 'wrong')->assertUnauthorized();
    }

    public function test_shops_cannot_touch_each_other(): void
    {
        $this->pay();
        $order = $this->take();
        $other = Agent::where('shop_name', 'Pwani Top Up')->firstOrFail();
        $mine = $this->shop;
        $this->shop = $other;
        $theirs = $this->pair();
        $this->phone("orders/{$order['id']}/result", ['attempt' => 1, 'result' => 'delivered'], $theirs)->assertStatus(409);
        $this->post("/agent/orders/{$order['id']}", ['action' => 'refunded'])->assertNotFound();
        $this->delete('/agent/phones/'.$mine->devices()->first()->id)->assertNotFound();
        $this->post('/agent/selling', ['on' => 1])->assertSessionHasErrors('on');
        $this->get("/shop/$other->id")->assertNotFound();
        $this->get("/shop/$mine->id")->assertOk()->assertSee('555000')->assertSee('KES 20');
    }

    public function test_prices_must_be_different(): void
    {
        [$a, $b] = Bundle::pluck('id');
        $this->post('/agent/offers', ['prices' => [$a => 20, $b => 20]])->assertSessionHasErrors();
        $this->assertSame(9, $this->shop->offers()->count());
        $this->post('/agent/offers', ['prices' => [$a => 30, $b => 40]])->assertSessionHasNoErrors();
        $this->assertSame([3000, 4000], $this->shop->offers()->orderBy('price_cents')->pluck('price_cents')->all());
    }

    public function test_bundle_without_menu_steps_is_never_dialled(): void
    {
        Bundle::query()->update(['menu_steps' => null]);
        $this->pay();
        $this->assertNull($this->phone('orders/next')->json('order'));
        $this->assertSame('failed', Order::first()->status->value);
    }

    public function test_admin_edits_bundles(): void
    {
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->post('/control/bundles', ['kind' => 'data', 'name' => '2GB', 'validity' => '24 hours', 'ussd_code' => '*180#', 'menu_steps' => "Data\r\n{phone}\r\n", 'is_active' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['Data', '{phone}'], Bundle::where('name', '2GB')->first()->menu_steps);
        $this->post('/control/bundles', ['kind' => 'data', 'name' => '3GB', 'validity' => 'x', 'ussd_code' => 'tel:1'])->assertSessionHasErrors('ussd_code');
    }

    public function test_agents_sell_minutes_and_sms_at_their_own_prices(): void
    {
        $admin = User::where('phone', '254700555100')->first();
        $new = ['kind' => 'sms', 'name' => '500 SMS', 'validity' => '30 days', 'ussd_code' => '*180#', 'menu_steps' => "Sell SMS\n500 SMS\n{phone}", 'is_active' => 1];
        $this->actingAs($admin)->post('/control/bundles', ['kind' => 'airtime'] + $new)->assertSessionHasErrors('kind');
        // Nobody may pay for something the phone cannot send.
        $this->post('/control/bundles', ['menu_steps' => ''] + $new)->assertSessionHasErrors('menu_steps');
        $this->post('/control/bundles', ['menu_steps' => '', 'is_active' => 0, 'name' => '600 SMS'] + $new)->assertSessionHasNoErrors();
        $this->post('/control/bundles', $new)->assertSessionHasNoErrors();
        $this->get('/control/bundles')->assertOk()->assertSeeInOrder(['Data', 'Talk minutes', '45 minutes', 'SMS', '500 SMS']);

        $sms = Bundle::where('name', '500 SMS')->first();
        $minutes = Bundle::where('name', '45 minutes')->first();
        $this->actingAs($this->shop->user)->post('/agent/offers', ['prices' => [$sms->id => 35, $minutes->id => 35]])->assertSessionHasErrors();
        $this->post('/agent/offers', ['prices' => [$sms->id => 35, $minutes->id => 24]])->assertSessionHasNoErrors();
        $this->get('/agent/offers')->assertOk()->assertSeeInOrder(['Data', '0 of 4', 'Talk minutes', '1 of 2', 'SMS', '1 of 4']);
        $this->get(route('shop', $this->shop))->assertOk()->assertSeeInOrder(['Talk minutes', 'KES 24', '45 minutes', 'KES 35', '500 SMS'])->assertDontSee('1GB');

        $this->pay('TLT4X1SMS1', '35.00');
        $order = $this->take();
        $this->assertSame(['500 SMS, 30 days', ['Sell SMS', '500 SMS', '{phone}']], [$order['bundle'], $order['menu_steps']]);
        $this->assertStringContainsString('500 SMS, 30 days has been sent', $this->answer($order, 'delivered')->json('receipt_sms.text'));
        $this->pay('TLT4X1MIN1', '24.00');
        $this->assertSame('45 minutes, 3 hours', $this->take()['bundle']);
    }

    public function test_message_reader(): void
    {
        $till = MpesaMessage::parse('TLT4X1ABCD Confirmed. on 29/12/26 at 7:45 PM Ksh1,250.50 received from 254712345678 JANE WANJIKU. New Account balance is Ksh5,000.00.');
        $this->assertSame([125050, '254712345678', 'JANE WANJIKU', null, '2026-12-29 16:45'], [$till->cents, $till->payerPhone, $till->payerName, $till->account, $till->paidAt->format('Y-m-d H:i')]);
    }

    #[DataProvider('wordings')]
    public function test_reads_every_likely_wording(string $rest, ?string $phone, ?string $name, ?string $account): void
    {
        $m = MpesaMessage::parse("TLT4X1ABCD Confirmed.$rest");
        $this->assertNotNull($m);
        $this->assertSame([2000, $phone, $name, $account], [$m->cents, $m->payerPhone, $m->payerName, $m->account]);
    }

    public static function wordings(): array
    {
        $j = '254712345678';

        return [
            'till' => [' on 29/12/26 at 7:45 PM Ksh20.00 received from 254712345678 JANE WANJIKU. New Merchant Account balance is Ksh5.00.', $j, 'JANE WANJIKU', null],
            'till, no spaces' => ['on 29/12/26 at 7:45 PMKsh20.00 received from 0712345678 JANE WANJIKU.New Utility balance is Ksh5.00', $j, 'JANE WANJIKU', null],
            'date last' => [' Ksh20.00 received from JANE WANJIKU 0712345678 on 29/12/2026 at 7.45 PM New Utility balance is Ksh5.00.', $j, 'JANE WANJIKU', null],
            'initial with a dot' => [' Ksh20.00 received from JANE N. WANJIKU 0712345678. New Utility balance is Ksh5.00.', $j, 'JANE N. WANJIKU', null],
            'name with New' => [' Ksh20.00 received from NEW HOPE GROUP 0712345678 New Utility balance is Ksh5.00.', $j, 'NEW HOPE GROUP', null],
            'paybill' => [' Ksh20.00 received from JANE WANJIKU 254712345678 Account Number 0711222333 New Utility balance is Ksh5.00.', $j, 'JANE WANJIKU', '0711222333'],
            'paybill, date last' => [' Ksh20.00 received from JANE WANJIKU 254712345678 for account 0711222333 on 29/12/26 at 7:45 PM. New Utility balance is Ksh5.00.', $j, 'JANE WANJIKU', '0711222333'],
            'paybill, short' => [' KES 20 received from JANE WANJIKU 0712345678 Acc. No. 0711 222 333. New Utility balance is Ksh5.00.', $j, 'JANE WANJIKU', '0711 222 333'],
            'account is a name' => [' Ksh20.00 received from JANE WANJIKU 0712345678. Account Number NORA New Utility balance is Ksh5.00.', $j, 'JANE WANJIKU', 'NORA'],
            'hidden number' => [' Ksh20.00 received from JANE WANJIKU 0712***678. New Utility balance is Ksh5.00.', null, 'JANE WANJIKU', null],
        ];
    }

    /** The whole journey as the phone sees it, for both ways of paying. */
    public function test_paybill_and_till_from_payment_to_receipt(): void
    {
        $at = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');
        $ways = [
            'paybill' => ["TLT4X1AAA1 Confirmed. on $at Ksh20.00 received from JANE WANJIKU 0712345678. Account Number 0711222333 New Utility balance is Ksh9.00.", '254711222333'],
            'till' => ["TLT4X1AAA2 Confirmed. on $at Ksh20.00 received from 254712345678 JANE WANJIKU. New Merchant Account balance is Ksh9.00.", '254712345678'],
        ];
        foreach ($ways as $type => [$text, $to]) {
            $this->shop->forceFill(['pay_type' => $type])->save();
            $before = $this->shop->fresh()->tokens;
            $this->phone('messages', ['sender' => 'MPESA', 'text' => $text])->assertJson(['outcome' => 'created', 'status' => 'queued']);
            $this->phone('messages', ['sender' => 'MPESA', 'text' => $text])->assertJson(['outcome' => 'duplicate']);
            $order = $this->take();
            $this->assertSame([$to, true], [$order['recipient'], $order['dial']]);
            $receipt = $this->answer($order, 'delivered')->assertOk()->json('receipt_sms');
            $this->assertSame('254712345678', $receipt['to']);
            $this->assertStringContainsString('0'.substr($to, 3), $receipt['text']);
            $this->assertNull($this->phone('orders/next')->json('order'));
            $this->assertSame($before - 1, $this->shop->fresh()->tokens);
        }
    }

    public function test_no_airtime_pauses_the_shop_and_the_order_continues_after_a_top_up(): void
    {
        $this->pay('AAAAAAAAA1');
        $this->pay('AAAAAAAAA2');
        $first = $this->take();
        $this->answer($first, 'busy')->assertOk(); // A busy network must not use up the second chance.
        $this->travel(1)->minutes();
        $first = $this->take();
        $this->phone("orders/{$first['id']}/result", ['attempt' => $first['attempt'], 'result' => 'failed', 'reason' => 'Safaricom said: Insufficient airtime balance'])->assertJson(['status' => 'queued', 'receipt_sms' => null]);
        $this->assertFalse($this->shop->fresh()->selling_on);
        $this->assertNull($this->phone('orders/next')->json('order'));
        $this->post('/agent/selling', ['on' => 1])->assertSessionHasNoErrors();
        $again = $this->take();
        $this->assertSame([$first['id'], true], [$again['id'], $again['dial']]);

        // Still not enough: it goes to the agent, and the next customer is served.
        $this->phone("orders/{$again['id']}/result", ['attempt' => $again['attempt'], 'result' => 'failed', 'reason' => 'Not enough airtime'])->assertJson(['status' => 'failed']);
        $this->assertFalse($this->shop->fresh()->selling_on);
        $this->post('/agent/selling', ['on' => 1]);
        $this->assertNotSame($first['id'], $this->take()['id']);
    }
}
