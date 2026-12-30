<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agent;
use App\Models\Device;
use App\Models\Order;
use App\Models\TokenEntry;
use App\Models\TokenPackage;
use App\Models\TokenPurchase;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TokenService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenTest extends TestCase
{
    use RefreshDatabase;

    private Agent $shop;

    private Device $phone;

    private OrderService $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->shop->forceFill(['selling_on' => true])->save();
        $this->phone = $this->addPhone('One');
        $this->orders = app(OrderService::class);
    }

    protected function tearDown(): void
    {
        // Whatever a test did, every balance must equal the sum of its history.
        foreach (Agent::all() as $agent) {
            $this->assertSame((int) TokenEntry::where('agent_id', $agent->id)->sum('change'), $agent->tokens);
        }
        parent::tearDown();
    }

    private function addPhone(string $name): Device
    {
        $phone = new Device(['name' => $name]);
        $phone->forceFill(['agent_id' => $this->shop->id, 'token_hash' => hash('sha256', $name)])->save();

        return $phone;
    }

    private function pay(int $n): void
    {
        $at = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');
        $this->orders->receive($this->shop, 'MPESA', "TOKENTES0$n Confirmed. on $at Ksh20.00 received from JANE 0712345678. New Utility balance is Ksh1.00.");
    }

    private function tokens(): int
    {
        return $this->shop->fresh()->tokens;
    }

    private function setTokens(int $to): void
    {
        app(TokenService::class)->adjust($this->shop, $to - $this->tokens(), 'test', User::first());
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::where('role', $role)->firstOrFail());
    }

    private function claim(string $receipt, ?Agent $agent = null)
    {
        return $this->actingAs(($agent ?? $this->shop)->user)->post('/agent/tokens', ['package_id' => TokenPackage::where('tokens', 50)->first()->id, 'receipt' => $receipt]);
    }

    public function test_only_delivered_orders_use_a_token_and_only_once(): void
    {
        $this->assertSame(20, $this->tokens());
        $this->pay(1);
        $order = $this->orders->claim($this->phone);
        $this->orders->report($this->phone, $order->id, 1, 'failed');
        $this->assertSame(20, $this->tokens());

        $this->orders->settle($this->shop, $order->id, 'send');
        $this->orders->claim($this->phone);
        $this->orders->report($this->phone, $order->id, 2, 'unknown');
        $this->assertSame(20, $this->tokens());
        $this->orders->settle($this->shop, $order->id, 'arrived');
        $this->orders->report($this->phone, $order->id, 2, 'delivered');
        $this->assertSame(19, $this->tokens());
    }

    public function test_orders_wait_when_tokens_run_out(): void
    {
        $this->setTokens(1);
        $this->pay(1);
        $this->pay(2);
        $first = $this->orders->claim($this->phone);
        $second = $this->addPhone('Two');
        $this->assertNull($this->orders->claim($second), 'The last token is already spoken for.');
        $this->orders->report($this->phone, $first->id, 1, 'delivered');
        $this->assertSame(0, $this->tokens());
        $this->assertNull($this->orders->claim($second));
        $this->assertSame('queued', Order::latest('id')->first()->status->value);
        $this->postJson('/api/device/orders/next', [], ['Authorization' => 'Bearer Two'])->assertOk()->assertJsonPath('order', null)->assertJson(['notice' => 'No tokens left. Orders are waiting. Buy tokens in the portal.']);

        $this->setTokens(5);
        $this->assertNotNull($this->orders->claim($second));
    }

    public function test_welcome_gift_comes_once(): void
    {
        $new = Agent::where('status', 'pending')->firstOrFail();
        $this->as(Role::Admin);
        foreach (['approved', 'suspended', 'approved'] as $status) {
            $this->patch("/control/agents/$new->id", ['status' => $status])->assertSessionHasNoErrors();
        }
        $this->assertSame(20, $new->fresh()->tokens);
    }

    public function test_purchase_is_credited_once_after_review(): void
    {
        $this->claim('tlt4x1abcd')->assertSessionHasNoErrors();
        $this->claim('TLT4X1ABCD')->assertSessionHasErrors('receipt');
        $this->claim('NOTACODEXX')->assertSessionHasErrors('receipt');
        $this->assertSame(20, $this->tokens());

        $id = TokenPurchase::first()->id;
        $this->post("/control/tokens/$id/review", ['decision' => 'approve'])->assertForbidden();
        $this->as(Role::Support)->post("/control/tokens/$id/review", ['decision' => 'approve'])->assertForbidden();
        $this->as(Role::Finance)->post("/control/tokens/$id/review", ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->post("/control/tokens/$id/review", ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->assertSame(70, $this->tokens());
        $this->claim('TLT4X1ABCD')->assertSessionHasErrors('receipt');
    }

    public function test_a_false_claim_does_not_block_the_real_payer(): void
    {
        $thief = Agent::where('status', 'pending')->firstOrFail();
        $this->claim('TLT4X1ABCD', $thief)->assertSessionHasNoErrors();
        $this->claim('TLT4X1ABCD')->assertSessionHasNoErrors();
        [$false, $real] = TokenPurchase::orderBy('id')->pluck('id');
        $this->as(Role::Finance)->post("/control/tokens/$real/review", ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->post("/control/tokens/$false/review", ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->assertSame([70, 0], [$this->tokens(), $thief->fresh()->tokens]);
    }

    public function test_only_admin_changes_prices_and_balances(): void
    {
        $adjust = ['agent_id' => $this->shop->id, 'change' => -5, 'note' => 'Correction'];
        $settings = ['welcome_tokens' => 7, 'company_pay_type' => 'till', 'company_pay_number' => '123456'];
        $this->as(Role::Finance);
        $this->post('/control/tokens/adjust', $adjust)->assertForbidden();
        $this->post('/control/tokens/settings', $settings)->assertForbidden();
        $this->post('/control/tokens/packages', ['tokens' => 1, 'price' => 1])->assertForbidden();
        $this->as(Role::Admin);
        $this->post('/control/tokens/adjust', $adjust)->assertSessionHasNoErrors();
        $this->post('/control/tokens/settings', $settings)->assertSessionHasNoErrors();
        $package = TokenPackage::first();
        $this->post("/control/tokens/packages/$package->id", ['tokens' => 60, 'price' => 55])->assertSessionHasNoErrors();
        $this->assertSame([60, 5500, false], [$package->fresh()->tokens, $package->fresh()->price_cents, $package->fresh()->is_active]);
        $this->assertSame(15, $this->tokens());
        $this->actingAs($this->shop->user)->get('/agent/tokens')->assertSee('Till')->assertSee('123456');
    }
}
