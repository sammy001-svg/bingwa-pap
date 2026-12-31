<?php

namespace Tests\Feature;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Bundle;
use App\Models\Device;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShopBundleTest extends TestCase
{
    use RefreshDatabase;

    private const NEW = ['kind' => 'data', 'name' => '1.5GB', 'validity' => '3 hours', 'price' => '49', 'once_daily' => '1', 'menu_steps' => "*180#\r\n5:Bingwa Sokoni\r\n2) Data\r\n1:1.5GB\r\n{Phone}\r\n"];

    private Agent $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->actingAs($this->shop->user);
    }

    private function add(array $change = []): Bundle
    {
        $this->post('/agent/bundles', $change + self::NEW)->assertSessionHasNoErrors()->assertRedirect('/agent/offers');

        return Bundle::latest('id')->first();
    }

    private function neighbour(): Agent
    {
        $other = Agent::where('shop_name', 'Pwani Top Up')->firstOrFail();
        $other->forceFill(['status' => AgentStatus::Approved, 'pay_number' => '555001'])->save();

        return $other;
    }

    public function test_a_shop_adds_a_bundle_and_its_phone_sells_it(): void
    {
        $this->get('/agent/offers')->assertOk()->assertSee('Add a bundle');
        $this->get('/agent/bundles/new')->assertOk();
        $bundle = $this->add();
        $this->assertSame(['Bingwa Sokoni', 'Data', '1.5GB', '{phone}'], $bundle->menu_steps);
        $this->assertSame([$this->shop->id, '*180#', true, true], [$bundle->agent_id, $bundle->ussd_code, $bundle->is_active, $bundle->once_daily]);
        $this->get('/agent/offers')->assertSee('is on sale for KES 49')->assertSee('Added by you');
        $this->get(route('shop', $this->shop))->assertOk()->assertSee('1.5GB')->assertSee('KES 49');
        $this->get('/agent/poster/picture')->assertOk()->assertSee('1.5GB  3 HOURS');

        $phone = new Device(['name' => 'P']);
        $phone->forceFill(['agent_id' => $this->shop->id, 'token_hash' => 'x', 'last_seen_at' => now()])->save();
        $this->shop->forceFill(['selling_on' => true])->save();
        $orders = app(OrderService::class);
        $orders->receive($this->shop, 'MPESA', 'TLT4X1ABCD Confirmed. on '.now('Africa/Nairobi')->format('j/n/y \a\t g:i A').' Ksh49.00 received from JANE 0712345678. Account Number 0711222333 New Utility balance is Ksh1.00.', $phone);
        $order = $orders->claim($phone);
        $this->assertSame([$bundle->id, '254711222333'], [$order->bundle_id, $order->recipient]);

        // The steps can hold an operator code, so the log only counts them.
        $this->assertSame(4, AuditLog::where('action', 'shop.bundle_added')->sole()->details['steps']);
    }

    public function test_nobody_else_can_see_price_or_change_it(): void
    {
        $bundle = $this->add();
        $this->get('/agent/offers')->assertSee('1.5GB');
        $this->flushSession();
        $other = $this->neighbour();
        $this->actingAs($other->user)->get('/agent/offers')->assertOk()->assertDontSee('1.5GB')->assertDontSee('Added by you');
        $this->get("/agent/bundles/$bundle->id")->assertNotFound();
        $this->put("/agent/bundles/$bundle->id", self::NEW)->assertNotFound();
        $this->delete("/agent/bundles/$bundle->id")->assertNotFound();
        $ours = Bundle::whereNull('agent_id')->first();
        $this->put("/agent/bundles/$ours->id", self::NEW)->assertNotFound();
        $this->post('/agent/offers', ['prices' => [$bundle->id => 5, $ours->id => 6]])->assertSessionHasNoErrors();
        $this->assertSame([$ours->id], $other->offers()->pluck('bundle_id')->all());

        // The same bundle in another shop is that shop's own.
        $this->add(['menu_steps' => "Other words\n{phone}"]);
        $this->assertSame(2, Bundle::where('name', '1.5GB')->count());
        $this->actingAs(User::where('role', 'support')->firstOrFail())->post('/agent/bundles', self::NEW)->assertForbidden();
    }

    public function test_mistakes_are_explained(): void
    {
        $wrong = [
            [['price' => ''], 'Enter the price that your customer pays.'],
            [['price' => '20'], '1GB, 1 hour already costs KES 20. The amount paid tells us what to send, so every price must be different.'],
            [['price' => '19.50'], 'Enter the price in whole shillings.'],
            [['name' => '1GB', 'validity' => '1 hour'], '1GB, 1 hour is already on your list. Set its price there.'],
            [['name' => '<b>1GB</b>'], 'Write the bundle in plain letters and numbers, such as 1GB.'],
            [['menu_steps' => "5\n2\n{phone}"], 'Write the words beside the number, not the number itself. If Safaricom moves its menu, the words still find the right place.'],
            [['menu_steps' => "Data\n1.5GB"], 'Write {phone} on a line of its own, once, where the menu asks for the customer\'s number.'],
            [['menu_steps' => "{phone}\nData\n{phone}"], 'Write {phone} on a line of its own, once, where the menu asks for the customer\'s number.'],
            [['menu_steps' => str_repeat("Data\n", 12).'{phone}'], 'A bundle has at most 12 menu steps.'],
            [['menu_steps' => str_repeat('x', 61)."\n{phone}"], 'A menu step has at most 60 letters. Write one step on each line.'],
        ];
        foreach ($wrong as [$change, $why]) {
            $this->from('/agent/bundles/new')->followingRedirects()->post('/agent/bundles', $change + self::NEW)->assertOk()->assertSee('<p>'.e($why).'</p></div>', false)->assertSee('role="alert"><p>'.e($why), false);
        }
        $this->post('/agent/bundles', ['kind' => 'airtime'] + self::NEW)->assertSessionHasErrors('kind');
        $this->assertSame(0, $this->shop->bundles()->count());
        // What was typed is still there.
        $this->from('/agent/bundles/new')->followingRedirects()->post('/agent/bundles', ['price' => '20'] + self::NEW)->assertSee('5:Bingwa Sokoni')->assertSee('value="1.5GB"', false);
    }

    public function test_without_menu_steps_it_waits_and_customers_do_not_see_it(): void
    {
        $bundle = $this->add(['menu_steps' => '']);
        $this->assertFalse($bundle->is_active);
        $this->get('/agent/offers')->assertSee('It goes on sale when you add its menu steps.')->assertSee('Add menu steps');
        $this->get(route('shop', $this->shop))->assertDontSee('1.5GB');
        // Saving the other prices keeps the price of the one that waits.
        $this->post('/agent/offers', ['prices' => $this->shop->offers()->pluck('price_cents', 'bundle_id')->map(fn ($c) => $c / 100)->all()])->assertSessionHasNoErrors();
        $this->assertSame(4900, $this->shop->offers()->where('bundle_id', $bundle->id)->value('price_cents'));

        $this->put("/agent/bundles/$bundle->id", ['menu_steps' => "Bingwa Sokoni\n=4411\n{phone}"] + self::NEW)->assertSessionHasNoErrors();
        $this->assertSame([true, ['Bingwa Sokoni', '=4411', '{phone}']], [$bundle->fresh()->is_active, $bundle->fresh()->menu_steps]);
        $this->get(route('shop', $this->shop))->assertSee('1.5GB');
        $this->put("/agent/bundles/$bundle->id", ['price' => ''] + self::NEW)->assertSessionHasNoErrors();
        $this->get(route('shop', $this->shop))->assertDontSee('1.5GB');

        // A shop with nothing that can be sold cannot start selling.
        $this->shop->offers()->delete();
        $this->put("/agent/bundles/$bundle->id", ['menu_steps' => ''] + self::NEW)->assertSessionHasNoErrors();
        $this->assertContains('Set a price for at least one bundle', $this->shop->fresh()->setupLeft());
    }

    public function test_sold_bundles_keep_their_name_and_unsold_ones_can_go(): void
    {
        $bundle = $this->add();
        $this->post('/agent/practice', ['amount' => 49, 'result' => 'delivered'])->assertSessionHasNoErrors();
        $this->get("/agent/bundles/$bundle->id")->assertOk()->assertSee('so its name stays as it is')->assertDontSee('Remove this bundle');
        $this->put("/agent/bundles/$bundle->id", ['name' => '9GB', 'price' => '52'] + self::NEW)->assertSessionHasNoErrors();
        $this->assertSame(['1.5GB', 5200], [$bundle->fresh()->name, $this->shop->offers()->where('bundle_id', $bundle->id)->value('price_cents')]);
        $this->delete("/agent/bundles/$bundle->id")->assertSessionHasErrors('name');

        $free = $this->add(['name' => '2GB', 'price' => '99']);
        $this->get("/agent/bundles/$free->id")->assertSee('Remove this bundle');
        $this->delete("/agent/bundles/$free->id")->assertSessionHasNoErrors();
        $this->assertModelMissing($free);
        $this->assertSame(0, $this->shop->offers()->where('bundle_id', $free->id)->count());
    }

    public function test_the_admin_sees_corrects_and_hides_them(): void
    {
        $bundle = $this->add();
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin)->get('/control/bundles')->assertOk()->assertSeeInOrder(['Add a bundle', 'Added by shops', '1.5GB, 3 hours', 'Amani Airtime']);
        $form = ['kind' => 'data', 'name' => '1.5GB', 'validity' => '3 hours', 'ussd_code' => '*180#', 'menu_steps' => "Bingwa Sokoni\nInternet\n{phone}"];
        $this->put("/control/bundles/$bundle->id", $form + ['is_active' => 0])->assertSessionHasNoErrors();
        $this->assertSame([$this->shop->id, false, 'Internet'], [$bundle->fresh()->agent_id, $bundle->fresh()->is_active, $bundle->fresh()->menu_steps[1]]);
        // Ours may have the same name as one of theirs, but not twice.
        $this->post('/control/bundles', $form + ['is_active' => 1])->assertSessionHasNoErrors();
        $this->post('/control/bundles', $form + ['is_active' => 1])->assertSessionHasErrors('validity');

        // The shop cannot put back what we hid.
        $this->actingAs($this->shop->user)->get("/agent/bundles/$bundle->id")->assertSee('Our team has hidden this bundle');
        $this->put("/agent/bundles/$bundle->id", ['name' => '1.6GB'] + self::NEW)->assertSessionHasNoErrors();
        $this->assertFalse($bundle->fresh()->is_active);
        $this->get('/agent/offers')->assertSee('Hidden by our team');
    }
}
