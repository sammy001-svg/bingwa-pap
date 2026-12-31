<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Order;
use App\Models\TokenEntry;
use App\Models\TokenPackage;
use App\Models\TokenPurchase;
use App\Models\User;
use App\Services\FinanceStats;
use App\Services\OrderService;
use App\Services\ShopCheckout;
use App\Services\TokenService;
use App\Services\TokenStock;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\FakesOnfon;
use Tests\TestCase;

class PlanTest extends TestCase
{
    use FakesOnfon, RefreshDatabase;

    private Agent $shop;

    private Device $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-01 09:00:00'); // Noon in Nairobi.
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->shop->forceFill(['selling_on' => true])->save();
        $this->phone = new Device(['name' => 'One']);
        $this->phone->forceFill(['agent_id' => $this->shop->id, 'token_hash' => hash('sha256', 'One'), 'last_seen_at' => now()])->save();
    }

    protected function tearDown(): void
    {
        foreach (Agent::all() as $agent) {
            $this->assertSame((int) TokenEntry::where('agent_id', $agent->id)->sum('change'), $agent->tokens);
        }
        parent::tearDown();
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::where('role', $role)->firstOrFail());
    }

    private function plan(int $days = 1, int $price = 30): TokenPackage
    {
        return TokenPackage::create(['days' => $days, 'price_cents' => $price * 100, 'is_active' => true]);
    }

    /** A paid plan, as M-Pesa would leave it. */
    private function bought(int $days, string $receipt, int $price = 30): TokenPurchase
    {
        $p = TokenPurchase::create(['agent_id' => $this->shop->id, 'tokens' => 0, 'days' => $days, 'price_cents' => $price * 100, 'method' => 'prompt', 'phone' => '254700555107']);
        app(TokenService::class)->credit($p->id, $receipt);

        return $p->fresh();
    }

    private function noTokens(): void
    {
        app(TokenService::class)->adjust($this->shop, -$this->shop->fresh()->tokens, 'test', User::first());
    }

    private function order(int $n): void
    {
        $at = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');
        app(OrderService::class)->receive($this->shop, 'MPESA', "PLANTEST0$n Confirmed. on $at Ksh20.00 received from JANE 0712345678. New Utility balance is Ksh1.00.");
    }

    private function until(): ?string
    {
        return $this->shop->fresh()->unlimited_until?->toDateTimeString();
    }

    public function test_admin_builds_the_price_list(): void
    {
        $save = fn (array $data, $id = '') => $this->post("/control/tokens/packages/$id", $data + ['price' => 200, 'is_active' => 1]);
        $this->as(Role::Finance);
        $save(['kind' => 'days', 'days' => 7])->assertForbidden();
        $this->post('/control/tokens/examples')->assertForbidden();
        $this->delete('/control/tokens/packages/'.TokenPackage::first()->id)->assertForbidden();
        $this->get('/control/tokens')->assertOk()->assertDontSee('Add to the price list');

        $this->as(Role::Admin)->get('/control/tokens')->assertOk()->assertSee('Start with a ready-made list');
        foreach ([['kind' => 'days'], ['kind' => 'days', 'days' => 0], ['kind' => 'days', 'days' => 367], ['kind' => 'days', 'days' => '1.5']] as $bad) {
            $save($bad)->assertSessionHasErrors('days');
        }
        $save(['kind' => 'tokens', 'days' => 7])->assertSessionHasErrors('tokens');
        $save(['kind' => 'free', 'days' => 7])->assertSessionHasErrors('kind');
        $save(['item' => 'new', 'kind' => 'days', 'days' => 7, 'price' => '29.50'])->assertSessionHasErrors('price');
        $this->get('/control/tokens')->assertSee('value="29.50"', false);

        // The number of the other kind may still be in the form.
        $save(['kind' => 'days', 'days' => 7, 'tokens' => 55, 'name' => '  Wiki   nzima '])->assertSessionHasNoErrors();
        $plan = TokenPackage::latest('id')->first();
        $this->assertSame([0, 7, 20000, 'Wiki nzima', true], [$plan->tokens, $plan->days, $plan->price_cents, $plan->name, $plan->is_active]);
        $this->get('/control/tokens')->assertSee('Wiki nzima')->assertSee('KES 28.57 a day')->assertDontSee('Start with a ready-made list');
        $save(['kind' => 'tokens', 'days' => 7, 'tokens' => 100, 'price' => 15], $plan->id)->assertSessionHasNoErrors();
        $this->assertSame([100, null, 'plan off' => false], [$plan->refresh()->tokens, $plan->days, 'plan off' => $plan->isPlan()]);

        $this->delete("/control/tokens/packages/$plan->id")->assertSessionHasNoErrors();
        $this->assertModelMissing($plan);
        $this->assertSame(1, AuditLog::where('action', 'tokens.package_removed')->count());
    }

    public function test_the_ready_made_list_adds_each_line_once(): void
    {
        TokenPackage::query()->delete();
        TokenPackage::create(['tokens' => 100, 'price_cents' => 9900, 'is_active' => false]);
        $this->as(Role::Admin)->post('/control/tokens/examples')->assertSessionHasNoErrors();
        $this->post('/control/tokens/examples')->assertSessionHasNoErrors();
        $this->assertSame(['Daily plan' => 3000, '3 day plan' => 8000, '1 week plan' => 20000, '1 month plan' => 50000, '100 tokens' => 9900, '600 tokens' => 6000, '1,500 tokens' => 14000],
            TokenPackage::listed()->get()->mapWithKeys(fn ($p) => [$p->title() => $p->price_cents])->all());
        $this->actingAs($this->shop->user)->get('/agent/tokens')->assertSeeInOrder(['Daily plan', 'Unlimited orders for 24 hours', 'KES 30', '3 day plan', '1 week plan', '1 month plan', 'Unlimited orders for 30 days', 'KES 500', '600 tokens', 'Enough for 600 orders, no expiry', 'KES 60', '1,500 tokens'])
            ->assertDontSee('KES 99');
    }

    public function test_a_plan_is_paid_with_a_prompt_and_starts_by_itself(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->withSession(['_token' => 't'])->actingAs($this->shop->user);
        $plan = $this->plan(7, 200);
        $this->post('/agent/tokens/prompt', ['_token' => 't', 'package_id' => $plan->id, 'phone' => '0700555107'])->assertSessionHasNoErrors();
        $this->get('/agent/tokens')->assertSee('7 days of unlimited orders')->assertSee('Look at your phone');
        $this->assertNull($this->until());
        $this->travel(20)->seconds();
        $paid = TokenPurchase::sole();
        $this->get("/agent/tokens/payment/$paid->id")->assertJson(['status' => 'approved']);
        $this->assertSame(['2027-02-08 09:00:20', 20], [$this->until(), $this->shop->fresh()->tokens]);
        $this->assertSame('2027-02-08 09:00:20', $paid->fresh()->ends_at->toDateTimeString());

        $this->get('/agent/tokens')->assertSee('Your unlimited plan is on until 8 Feb, 12:00')->assertSee('Plan added')->assertSee('Your 20 tokens stay for later');
        $this->actingAs($this->shop->user->fresh())->get('/agent')->assertOk()->assertSee('Unlimited orders until')->assertSee('Until 8 Feb, 12:00');
        $this->get("/agent/tokens/receipt/$paid->id")->assertSee('7 days of unlimited orders')->assertSee('8 Feb 2027, 12:00')->assertSee('KES 200');

        // The same payment heard again changes nothing. A second payment adds its days after the first.
        app(TokenService::class)->credit($paid->id, $paid->fresh()->receipt);
        $this->assertSame('2027-02-08 09:00:20', $this->until());
        $this->travelTo('2027-02-05 09:00:00');
        $this->bought(1, 'SECONDPLA1');
        $this->assertSame('2027-02-09 09:00:20', $this->until());
        $this->travelTo('2027-02-20 09:00:00');
        $this->bought(1, 'THIRDPLAN1');
        $this->assertSame('2027-02-21 09:00:00', $this->until(), 'After a gap it starts now.');
    }

    public function test_orders_are_free_during_a_plan_and_wait_after_it(): void
    {
        $orders = app(OrderService::class);
        $this->noTokens();
        $this->order(1);
        $this->assertNull($orders->claim($this->phone));
        $this->assertFalse(app(ShopCheckout::class)->open($this->shop->fresh()));

        $this->bought(1, 'DAILYPLAN1');
        $this->assertTrue(app(ShopCheckout::class)->open($this->shop->fresh()));
        $first = $orders->claim($this->phone);
        $orders->report($this->phone, $first->id, 1, 'delivered');
        $orders->report($this->phone, $first->id, 1, 'delivered');
        $entry = TokenEntry::where('order_id', $first->id)->sole();
        $this->assertSame([0, 0, 'Unlimited plan', 'Free'], [$entry->change, $entry->balance, $entry->note, $entry->amount()]);
        $this->postJson('/api/device/orders/next', [], ['Authorization' => 'Bearer One'])->assertOk()->assertJson(['notice' => null]);

        // Begun during the plan, reported just after it.
        $this->travelTo('2027-02-02 08:59:30');
        $this->order(2);
        $this->order(3);
        $second = $orders->claim($this->phone);
        $this->travel(1)->minutes();
        $orders->report($this->phone, $second->id, 1, 'delivered');
        $this->assertSame([0, 2], [$this->shop->fresh()->tokens, TokenEntry::where('kind', 'order')->count()]);

        $this->assertNull($orders->claim($this->phone), 'The plan is over and there are no tokens.');
        $this->assertSame('queued', Order::latest('id')->first()->status->value);
        app(TokenService::class)->adjust($this->shop, 1, 'test', User::first());
        $third = $orders->claim($this->phone);
        $orders->report($this->phone, $third->id, 1, 'delivered');
        $this->assertSame(0, $this->shop->fresh()->tokens, 'Without a plan an order costs a token again.');
    }

    public function test_the_agent_hears_once_before_the_end_and_once_at_the_end(): void
    {
        $this->connected();
        $this->onfon();
        $texts = function () {
            app(TokenService::class)->watchPlans();
            app(TokenService::class)->watchPlans();
            $this->get('/up'); // Texts leave after a request.

            return array_column($this->sentTexts(), 'text');
        };
        $this->bought(1, 'DAILYPLAN1');
        $this->travelTo('2027-02-02 06:59:00');
        $this->assertSame(['Bingwa Pap: you bought 1 day of unlimited orders for KES 30, M-Pesa DAILYPLAN1. It runs until 2 Feb, 12:00. Thank you.'], $texts());
        $this->travelTo('2027-02-02 07:00:00');
        $this->assertSame('Bingwa Pap: your unlimited plan ends at 12:00. Orders then use your 20 tokens. Buy more days in the portal to go on.', $texts()[1]);
        $this->actingAs($this->shop->user)->get('/agent')->assertSee('Your unlimited plan ends at 12:00');
        $this->noTokens();
        $this->travelTo('2027-02-02 09:00:00');
        $this->assertSame([3, 'Bingwa Pap: your unlimited plan has ended. You have no tokens, so new orders wait. Buy a plan or tokens in the portal.'], [count($all = $texts()), end($all)]);
        $this->assertLessThanOrEqual(160, max(array_map(strlen(...), $all)), 'Each text costs one SMS.');

        // A new plan is watched again, and days we take back ourselves are not announced.
        $this->bought(1, 'DAILYPLAN2');
        $this->assertCount(4, $texts());
        $this->assertTrue(app(TokenService::class)->adjustDays($this->shop, -3, 'Refunded', User::first()));
        $this->assertFalse($this->shop->fresh()->onPlan());
        $this->assertCount(4, $texts());
    }

    public function test_a_plan_paid_by_hand_starts_when_our_team_finds_the_payment(): void
    {
        $plan = $this->plan();
        $this->actingAs($this->shop->user)->post('/agent/tokens', ['package_id' => $plan->id, 'receipt' => 'TLT4X1ABCD'])->assertSessionHas('status', 'Thank you. Your plan starts as soon as our team finds the payment.');
        $this->travel(5)->hours();
        $id = TokenPurchase::sole()->id;
        $this->as(Role::Finance)->get('/control/tokens')->assertSee('1 day of unlimited orders');
        $this->post("/control/tokens/$id/review", ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->post("/control/tokens/$id/review", ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->assertSame('2027-02-02 14:00:00', $this->until());
    }

    public function test_our_team_gives_and_takes_back_days(): void
    {
        $change = fn ($days) => $this->post('/control/tokens/adjust', ['agent_id' => $this->shop->id, 'unit' => 'days', 'change' => $days, 'note' => 'Sorry']);
        $this->as(Role::Finance);
        $change(2)->assertForbidden();
        $this->as(Role::Admin);
        $change(-1)->assertSessionHasErrors('change');
        $change(367)->assertSessionHasErrors('change');
        $change(2)->assertSessionHas('status', 'Amani Airtime now has unlimited orders until 3 Feb, 12:00.');
        $change(-1)->assertSessionHas('status', 'Amani Airtime now has unlimited orders until 2 Feb, 12:00.');
        $this->assertSame(['2027-02-02 09:00:00', 20], [$this->until(), $this->shop->fresh()->tokens]);
        $this->get("/control/agents/{$this->shop->id}")->assertSee('Unlimited')->assertSee('until 2 Feb, 12:00, plus 20 tokens')->assertSee('Sorry. Unlimited until 2 Feb, 12:00');
        $this->get('/control/agents')->assertOk()->assertSee('Unlimited');
        $change(-9)->assertSessionHas('status', 'The unlimited plan of Amani Airtime has ended.');
        $this->assertFalse($this->shop->fresh()->onPlan());
    }

    public function test_plans_need_no_stock_but_an_approved_shop(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->withSession(['_token' => 't']);
        $this->as(Role::Admin)->post('/control/tokens/generate', ['_token' => 't', 'tokens' => 1])->assertSessionHasNoErrors();
        $plan = $this->plan();
        $ask = fn () => $this->post('/agent/tokens/prompt', ['_token' => 't', 'package_id' => $plan->id, 'phone' => '0700555107']);
        $new = Agent::where('status', 'pending')->firstOrFail();
        $this->actingAs($new->user)->get('/agent/tokens')->assertSee('You can buy this once your shop is approved');
        $ask()->assertSessionHasErrors('package_id');
        $this->actingAs($this->shop->user);
        $ask()->assertSessionHasNoErrors();
        $this->bought(1, 'NOSTOCKPL1');
        $this->assertSame(1, app(TokenStock::class)->left());
    }

    public function test_finance_counts_plans_apart_from_tokens(): void
    {
        $this->bought(7, 'WEEKPLAN01', 200);
        $p = TokenPurchase::create(['agent_id' => $this->shop->id, 'tokens' => 50, 'price_cents' => 5000, 'method' => 'prompt', 'phone' => '254700555107']);
        app(TokenService::class)->credit($p->id, 'TOKENS0001');
        $totals = (new FinanceStats('day'))->totals();
        $this->assertSame([25000, 50, 2, 1, 20000, 5000], [$totals['cents'], $totals['sold'], $totals['receipts'], $totals['plans'], $totals['plan_cents'], $totals['token_cents']]);
        $this->as(Role::Finance)->get('/control/finance')->assertOk()->assertSee('about KES 1.00 each')->assertSee('1 for unlimited plans')->assertSee('7 days of unlimited orders');
        $rows = array_map(str_getcsv(...), explode("\n", trim($this->get('/control/finance/export')->streamedContent())));
        $this->assertSame([['0', '7', '200.00'], ['50', '', '50.00']], array_map(fn ($r) => array_slice($r, 4, 3), array_slice($rows, 1)));
    }

    public function test_visitors_read_about_plans_only_when_there_are_some(): void
    {
        $this->get('/')->assertOk()->assertDontSee('unlimited plan');
        $this->plan();
        $this->get('/')->assertOk()->assertSee('unlimited plan');
    }
}
