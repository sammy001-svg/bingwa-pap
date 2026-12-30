<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TokenEntry;
use App\Models\User;
use App\Services\SalesStats;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PracticeHistorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PortalTest extends TestCase
{
    use RefreshDatabase;

    private Agent $shop;

    private Agent $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->other = Agent::where('shop_name', 'Pwani Top Up')->firstOrFail();
    }

    private function order(Agent $shop, string $receipt, string $status, string $nairobi, int $kes = 20, string $name = 'JANE WANJIKU', string $phone = '254700555120'): Order
    {
        $at = Carbon::parse($nairobi, 'Africa/Nairobi')->utc();
        $payment = (new Payment)->forceFill(['agent_id' => $shop->id, 'receipt' => $receipt, 'amount_cents' => $kes * 100, 'payer_name' => $name, 'payer_phone' => $phone, 'created_at' => $at] + $this->paymentExtras($at));
        $payment->save();
        $order = (new Order)->forceFill(['agent_id' => $shop->id, 'payment_id' => $payment->id, 'recipient' => $phone, 'status' => $status, 'created_at' => $at, 'delivered_at' => $status === 'delivered' ? $at : null]);
        $order->save();

        return $order;
    }

    private function paymentExtras(Carbon $at): array
    {
        return collect(\Schema::getColumns('payments'))->reject(fn ($c) => $c['nullable'] || $c['default'] !== null || $c['auto_increment'])
            ->pluck('name')->diff(['agent_id', 'receipt', 'amount_cents'])->mapWithKeys(fn ($name) => [$name => str_ends_with($name, '_at') ? $at : 'x'])->all();
    }

    public function test_figures_use_nairobi_days_and_only_delivered_orders_of_that_shop(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 12:30', 'Africa/Nairobi'));
        $this->order($this->shop, 'AAAAAAAAA1', 'delivered', '2026-12-10 00:10', 50); // still 9 December in UTC
        $this->order($this->shop, 'AAAAAAAAA2', 'delivered', '2026-12-09 23:50', 20);
        $this->order($this->shop, 'AAAAAAAAA3', 'failed', '2026-12-10 09:00', 99);
        $this->order($this->other, 'AAAAAAAAA4', 'delivered', '2026-12-10 09:00', 500);

        $today = new SalesStats($this->shop->id, 'today');
        $this->assertSame([1, 5000, 50.0], [$today->summary()['orders'], $today->summary()['cents'], $today->summary()['success']]);
        $this->assertNull($today->summary()['change']['cents']); // yesterday's sale came after 12:30
        $this->assertSame([5000, 0, null], [$today->series()[0]['cents'], $today->series()[12]['cents'], $today->series()[13]['cents']]);

        $week = (new SalesStats($this->shop->id, '7'))->series();
        $this->assertCount(7, $week);
        $this->assertSame([['9 Dec', 2000], ['10 Dec', 5000]], array_map(fn ($d) => [$d['label'], $d['cents']], array_slice($week, -2)));
        $this->assertSame(57000, (new SalesStats(null, '7'))->summary()['cents']);
        $this->assertSame('7', (new SalesStats(null, "1'; drop"))->range);
    }

    public function test_shop_searches_and_downloads_only_its_own_orders(): void
    {
        $this->order($this->shop, 'MINE000001', 'delivered', '2026-12-01 10:00');
        $this->order($this->shop, 'MINE000002', 'check', '2026-12-02 10:00', 55, '=HYPERLINK("x")', '254700555121');
        $this->order($this->other, 'THEIRS0001', 'delivered', '2026-12-01 10:00');
        $this->actingAs($this->shop->user);

        $this->get('/agent/orders')->assertSee('MINE000001')->assertSee('MINE000002')->assertDontSee('THEIRS0001');
        foreach (['THEIRS', '0700555120', 'jane', '%'] as $search) {
            $this->get('/agent/orders?q='.urlencode($search))->assertOk()->assertDontSee('THEIRS0001');
        }
        $this->get('/agent/orders?q=0700555121')->assertSee('MINE000002')->assertDontSee('MINE000001');
        $this->get('/agent/orders?q=%25')->assertDontSee('MINE000001');
        $this->get('/agent/orders?status=attention')->assertSee('MINE000002')->assertSee('It arrived')->assertDontSee('MINE000001');
        $this->get('/agent/orders?from=2026-12-02&to=2026-12-02')->assertSee('MINE000002')->assertDontSee('MINE000001');
        $this->get('/agent/orders?status=nonsense&from=2026-99-99&page=x')->assertOk()->assertSee('MINE000001');
        $this->get('/agent/orders?status[]=a&q[]=b&range[]=c')->assertOk();
        $this->get('/agent?range[]=c')->assertOk();
        $this->get('/agent/customers?q[]=c')->assertOk();

        $csv = $this->get('/agent/orders/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('MINE000001', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('THEIRS0001', $csv);
        $this->assertSame(3, substr_count($csv, "\n"));

        $this->get('/agent/customers')->assertSee('Jane Wanjiku')->assertDontSee('HYPERLINK');
        $this->get('/agent/customers?q=0700555120')->assertSee('Jane Wanjiku');
        $this->get('/agent/customers?q=nobody')->assertSee('No customers found');
    }

    public function test_staff_see_every_shop_but_cannot_act_on_orders(): void
    {
        $order = $this->order($this->shop, 'MINE000002', 'check', '2026-12-02 10:00');
        $this->order($this->other, 'THEIRS0001', 'delivered', '2026-12-01 10:00');
        $this->actingAs(User::where('role', 'support')->firstOrFail());
        $this->get('/control/orders')->assertSee('MINE000002')->assertSee('THEIRS0001')->assertDontSee('It arrived');
        $this->get('/control/agents?q=pwani')->assertSee('Pwani Top Up')->assertDontSee('Amani Airtime');
        $this->get('/control')->assertDontSee('Our token income');
        $this->get("/control/agents/{$this->shop->id}")->assertSee('Amani Airtime')->assertDontSee('Suspend')->assertDontSee('It arrived');
        $this->get('/control/agents?status[]=a&q[]=b')->assertOk();
        $this->get('/control/agents/999999')->assertNotFound();
        $this->post("/agent/orders/$order->id", ['action' => 'arrived'])->assertForbidden();
    }

    public function test_practice_history_keeps_the_token_ledger_right_and_never_runs_twice(): void
    {
        $run = fn () => $this->app->call([tap(new PracticeHistorySeeder, fn ($s) => $s->days = 5), 'run']);
        $run();
        $orders = Order::count();
        $run();
        $this->assertSame($orders, Order::count());
        $this->assertGreaterThan(30, $orders);
        $this->assertSame((int) $this->shop->fresh()->tokens, (int) TokenEntry::where('agent_id', $this->shop->id)->sum('change'));

        $this->actingAs($this->shop->user);
        foreach (['/agent', '/agent?range=today', '/agent?range=30', '/agent/orders?page=2', '/agent/customers', '/agent/tokens'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_practice_sale_can_wait_for_a_real_phone(): void
    {
        $this->shop->forceFill(['selling_on' => true])->save();
        $this->actingAs($this->shop->user)->post('/agent/practice', ['amount' => 20, 'result' => 'phone', 'recipient' => '0700555129'])->assertSessionHasNoErrors();
        $order = Order::sole();
        $this->assertSame(['queued', '254700555129'], [$order->status->value, $order->recipient]);
        $this->post('/agent/practice', ['amount' => 20, 'result' => 'phone', 'recipient' => 'x'])->assertSessionHasErrors('recipient');
    }

    public function test_practice_history_refuses_to_run_on_a_live_site(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->expectException(\RuntimeException::class);
        $this->app->call([new PracticeHistorySeeder, 'run']);
    }

    public function test_app_page_offers_a_download_only_when_there_is_an_app(): void
    {
        $public = sys_get_temp_dir().'/pap-'.bin2hex(random_bytes(4));
        foreach (['css', 'js', 'files'] as $folder) {
            mkdir("$public/$folder", recursive: true);
        }
        foreach (['css/app.css', 'js/app.js', 'css/portal.css', 'js/portal.js'] as $file) {
            touch("$public/$file");
        }
        $this->app->usePublicPath($public);

        $this->get('/app')->assertOk()->assertSee('not ready to download')->assertDontSee('PapSeller.apk');
        $this->actingAs($this->shop->user)->get('/agent/phones')->assertOk()->assertDontSee('No app on it yet');

        $this->get('/app/practice')->assertNotFound();
        $this->get('/')->assertOk()->assertSee(route('app'));

        file_put_contents("$public/files/PapSeller.apk", 'x');
        $this->get('/app')->assertOk()->assertSee('files/PapSeller.apk')->assertDontSee('not ready to download');
        $this->get('/agent/phones')->assertSee('No app on it yet');
        File::deleteDirectory($public);
    }
}
