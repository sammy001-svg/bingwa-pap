<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\SmsLog;
use App\Models\TokenBatch;
use App\Models\TokenPackage;
use App\Models\TokenPurchase;
use App\Models\User;
use App\Services\FinanceStats;
use App\Services\OrderService;
use App\Services\SmsSender;
use App\Services\TokenService;
use App\Services\TokenStock;
use Database\Seeders\DatabaseSeeder;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinanceTest extends TestCase
{
    use RefreshDatabase;

    private Agent $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::where('role', $role)->firstOrFail());
    }

    private function rules(array $change = [])
    {
        return $this->as(Role::Admin)->post('/control/tokens/rules', $change + ['token_price' => '', 'tokens_per_order' => 1, 'token_target' => 0]);
    }

    /** A paid and approved purchase, as M-Pesa would leave it. */
    private function sold(int $tokens, int $shillings, string $receipt): TokenPurchase
    {
        $p = TokenPurchase::create(['agent_id' => $this->shop->id, 'tokens' => $tokens, 'price_cents' => $shillings * 100, 'method' => 'prompt', 'phone' => '254700555107']);
        app(TokenService::class)->credit($p->id, $receipt);

        return $p->fresh();
    }

    public function test_sales_come_out_of_the_generated_stock(): void
    {
        $stock = app(TokenStock::class);
        $this->assertNull($stock->left(), 'No limit before the first batch.');
        foreach ([Role::Finance, Role::Support, Role::Agent] as $role) {
            $this->as($role)->post('/control/tokens/generate', ['tokens' => 100])->assertForbidden();
            $this->post('/control/tokens/rules', [])->assertForbidden();
        }
        $this->as(Role::Admin)->post('/control/tokens/generate', ['tokens' => 100])->assertSessionHasNoErrors();
        $this->assertSame(100, $stock->left(), 'Tokens given before the first batch do not count.');

        $this->sold(50, 50, 'STOCK00001');
        app(TokenService::class)->adjust($this->shop, 20, 'gift', User::first());
        $this->assertSame(30, $stock->left());
        $this->post('/control/tokens/generate', ['tokens' => -31])->assertSessionHasErrors('tokens');
        $this->post('/control/tokens/generate', ['tokens' => 0])->assertSessionHasErrors('tokens');

        $this->app->detectEnvironment(fn () => 'local');
        $this->withSession(['_token' => 't'])->actingAs($this->shop->user);
        $this->get('/agent/tokens')->assertSee('Sold out for now');
        $package = TokenPackage::where('tokens', 50)->value('id');
        $this->post('/agent/tokens/prompt', ['_token' => 't', 'package_id' => $package, 'phone' => '0700555107'])->assertSessionHasErrors('package_id');
        $this->assertSame(1, TokenPurchase::count());

        // Whoever has paid always gets the tokens.
        $this->sold(50, 50, 'STOCK00002');
        $this->assertSame([-20, 0], [$stock->left(), $stock->open()]);
        $this->as(Role::Admin)->get('/control/tokens')->assertOk()->assertSee('Sold out');
    }

    public function test_every_morning_fills_up_to_the_target_once(): void
    {
        $this->rules(['token_auto' => 1])->assertSessionHasErrors('token_target');
        $this->rules(['token_auto' => 1, 'token_target' => 500])->assertSessionHasNoErrors();
        $stock = app(TokenStock::class);
        $this->travelTo(now('Africa/Nairobi')->startOfDay()->addMinute());
        $stock->morning();
        $stock->morning();
        $this->assertSame([500, 1], [$stock->left(), TokenBatch::count()]);
        $this->sold(200, 180, 'MORNING001');
        $stock->morning();
        $this->assertSame(300, $stock->left(), 'Not during the day.');
        $this->travel(1)->days();
        $stock->morning();
        $this->assertSame([500, 200], [$stock->left(), TokenBatch::latest('id')->value('tokens')]);
    }

    public function test_any_number_of_tokens_at_the_single_price(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->withSession(['_token' => 't'])->actingAs($this->shop->user);
        $buy = fn ($amount) => $this->post('/agent/tokens/prompt', ['_token' => 't', 'package_id' => 'other', 'amount' => $amount, 'phone' => '0700555107']);
        $buy(75)->assertSessionHasErrors('package_id');
        $this->rules(['_token' => 't', 'token_price' => '0.95'])->assertSessionHasNoErrors();
        foreach (['0', '-1', '1.234', 'abc'] as $bad) {
            $this->rules(['_token' => 't', 'token_price' => $bad])->assertSessionHasErrors('token_price');
        }
        $this->actingAs($this->shop->user);
        $buy(9)->assertSessionHasErrors('amount');
        $buy('9999999')->assertSessionHasErrors('amount');
        $buy(75)->assertSessionHasNoErrors();
        $this->assertSame([75, 7200], [TokenPurchase::sole()->tokens, TokenPurchase::sole()->price_cents], '71.25 becomes 72 whole shillings.');
    }

    public function test_an_order_can_cost_more_than_one_token(): void
    {
        $this->rules(['tokens_per_order' => 3])->assertSessionHasNoErrors();
        $this->shop->forceFill(['selling_on' => true])->save();
        app(TokenService::class)->adjust($this->shop, 5 - 20, 'test', User::first());
        $phone = new Device(['name' => 'One']);
        $phone->forceFill(['agent_id' => $this->shop->id, 'token_hash' => hash('sha256', 'One')])->save();
        $orders = app(OrderService::class);
        foreach ([1, 2] as $n) {
            $at = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');
            $orders->receive($this->shop, 'MPESA', "COSTTEST0$n Confirmed. on $at Ksh20.00 received from JANE 0712345678. New Utility balance is Ksh1.00.");
        }
        $first = $orders->claim($phone);
        $orders->report($phone, $first->id, 1, 'delivered');
        $this->assertSame(2, $this->shop->fresh()->tokens);
        $this->assertNull($orders->claim($phone), 'Two tokens do not pay for a delivery that costs three.');
        $this->postJson('/api/device/orders/next', [], ['Authorization' => 'Bearer One'])->assertJson(['notice' => 'Not enough tokens left. Orders are waiting. Buy tokens in the portal.']);
        $this->assertSame(1, SmsLog::where('kind', 'notice')->count());
        $this->actingAs($this->shop->user)->get('/agent')->assertOk()->assertSee('do not have enough tokens');
        $this->get('/agent/tokens')->assertSee('3 tokens are used');
    }

    public function test_agent_is_told_and_gets_a_receipt(): void
    {
        config(['services.shanfix' => ['url' => 'https://sms.test', 'client_id' => 'c', 'key' => 'k', 'sender' => 'BingwaPap', 'daily_limit' => 100]]);
        Http::fake(['sms.test/*' => Http::response('{"success":true,"message_id":1}')]);
        $p = $this->sold(200, 180, 'RECEIPT001');
        // The text leaves after the page has loaded.
        $this->actingAs($this->shop->user)->get('/agent/tokens')->assertSee('200 tokens added');
        Http::assertSent(fn ($r) => $r['to'] === $this->shop->user->phone && $r['message'] === 'Bingwa Pap: you bought 200 tokens for KES 180, M-Pesa RECEIPT001. Your balance is 220 tokens. Thank you.');
        Http::assertSentCount(1);

        $this->get("/agent/tokens/receipt/$p->id")->assertOk()->assertSee($p->number())->assertSee('RECEIPT001')->assertSee('KES 180');
        $this->get("/control/finance/receipt/$p->id")->assertForbidden();
        $this->actingAs(Agent::where('status', 'pending')->firstOrFail()->user)->get("/agent/tokens/receipt/$p->id")->assertNotFound();
        $this->as(Role::Finance)->get("/control/finance/receipt/$p->id")->assertOk();
        $unpaid = TokenPurchase::create(['agent_id' => $this->shop->id, 'tokens' => 5, 'price_cents' => 500, 'receipt' => 'UNPAID0001']);
        $this->get("/control/finance/receipt/$unpaid->id")->assertNotFound();
    }

    public function test_finance_figures_follow_nairobi_days(): void
    {
        // Sunday 23:30 and Monday 00:30 in Nairobi are both Sunday in UTC.
        $this->travelTo('2027-01-03 20:30:00');
        $this->sold(100, 90, 'SUNDAY0001');
        $this->travelTo('2027-01-03 21:30:00');
        $this->sold(200, 180, 'MONDAY0001');
        TokenBatch::create(['tokens' => 1000]);
        TokenPurchase::create(['agent_id' => $this->shop->id, 'tokens' => 5, 'price_cents' => 500, 'receipt' => 'UNPAID0001']);
        $this->travelTo('2027-01-05 09:00:00');

        $total = fn ($period, $date) => array_intersect_key((new FinanceStats($period, $date))->totals(), array_flip(['cents', 'sold', 'receipts', 'generated']));
        $this->assertEquals(['cents' => 9000, 'sold' => 100, 'receipts' => 1, 'generated' => 0], $total('day', '2027-01-03'));
        $this->assertEquals(['cents' => 18000, 'sold' => 200, 'receipts' => 1, 'generated' => 1000], $total('day', '2027-01-04'));
        $this->assertEquals(['cents' => 18000, 'sold' => 200, 'receipts' => 1, 'generated' => 1000], $total('week', '2027-01-05'));
        $this->assertEquals(['cents' => 27000, 'sold' => 300, 'receipts' => 2, 'generated' => 1000], $total('month', '2027-01-05'));
        foreach (['day', 'week', 'month'] as $period) {
            $stats = new FinanceStats($period, '2027-01-04');
            $this->assertSame($stats->totals()['cents'], array_sum(array_column($stats->rows(), 'cents')), 'The table adds up to the total.');
            $this->as(Role::Finance)->get("/control/finance?period=$period&date=2027-01-04")->assertOk()->assertSee('BP-')->assertSee('KES 180');
        }
        $this->get('/control/finance?period[]=x&date=2027-02-31')->assertOk();
        $csv = $this->get('/control/finance/export?period=month&date=2027-01-04')->assertOk()->streamedContent();
        $this->assertSame(3, substr_count(trim($csv), "\n") + 1);
        $this->assertStringContainsString('MONDAY0001', $csv);
        $this->assertStringNotContainsString('UNPAID0001', $csv);
    }

    public function test_sms_account_is_saved_only_after_a_real_message_was_accepted(): void
    {
        $file = storage_path('framework/testing/.env.account');
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, "APP_NAME=x\n");
        $this->app->useEnvironmentPath(dirname($file))->loadEnvironmentFrom(basename($file));
        config(['services.shanfix' => ['url' => SmsSender::PLATFORMS[0], 'client_id' => null, 'key' => null, 'sender' => null, 'daily_limit' => 100]]);
        Http::fake([
            '*/balance.php' => Http::sequence()->push('{"success":false,"error":"Invalid credentials"}', 401)->push('{"success":true,"sms_units":40}')->push('{"success":true,"sms_units":40}')->push('{"success":true,"sms_units":39}'),
            '*/sendsms.php' => Http::sequence()->push('{"success":false,"error":"Sender ID is not approved"}', 400)->push('{"success":true,"message_id":7}')->push('{"success":true,"message_id":8}'),
        ]);
        $form = ['url' => SmsSender::PLATFORMS[0], 'client_id' => 'cid_1', 'api_key' => 'sk_live_abc', 'sender' => 'BingwaPap', 'test_phone' => '0712345678'];
        $save = fn (array $change = []) => $this->from('/control/sms')->post('/control/sms/account', $change + $form);

        $this->as(Role::Finance);
        $save()->assertForbidden();
        $this->as(Role::Admin);
        $save(['url' => 'https://evil.test'])->assertSessionHasErrors('url');
        $save(['api_key' => "a\"\nAPP_KEY=x"])->assertSessionHasErrors('api_key');
        $save(['test_phone' => '123'])->assertSessionHasErrors('test_phone');
        Http::assertNothingSent();
        $save()->assertSessionHasErrors(['api_key' => 'Shanfix SMS said: Invalid credentials. Nothing was changed.'])->assertSessionMissing('_old_input.api_key');
        $save()->assertSessionHasErrors(['api_key' => 'Shanfix SMS said: Sender ID is not approved. Nothing was changed.']);
        $this->assertSame("APP_NAME=x\n", file_get_contents($file));
        $this->assertNull(config('services.shanfix.key'));

        $save()->assertSessionHasNoErrors();
        $this->assertSame(['sk_live_abc', 'BingwaPap'], [Dotenv::parse(file_get_contents($file))['SHANFIX_SMS_KEY'], Dotenv::parse(file_get_contents($file))['SHANFIX_SMS_SENDER']]);
        $this->get('/control/sms')->assertOk()->assertSee('Connected')->assertDontSee('sk_live_abc');
        $this->assertStringNotContainsString('sk_live', AuditLog::all()->toJson());

        // Changing only the sender keeps the key, but a saved key is never sent to the other platform.
        $save(['api_key' => '', 'url' => SmsSender::PLATFORMS[1]])->assertSessionHasErrors('api_key');
        $save(['api_key' => '', 'sender' => 'PAP'])->assertSessionHasNoErrors();
        $this->assertSame(['sk_live_abc', 'PAP'], [Dotenv::parse(file_get_contents($file))['SHANFIX_SMS_KEY'], Dotenv::parse(file_get_contents($file))['SHANFIX_SMS_SENDER']]);
        unlink($file);
    }
}
