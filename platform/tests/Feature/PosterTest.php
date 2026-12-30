<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Bundle;
use App\Models\User;
use App\Support\Poster;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosterTest extends TestCase
{
    use RefreshDatabase;

    private Agent $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->actingAs($this->shop->user);
    }

    private function picture(): string
    {
        $text = $this->get('/agent/poster/picture')->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->getContent();
        $this->assertNotFalse(simplexml_load_string($text), 'The picture must be valid.');

        return $text;
    }

    public function test_poster_follows_the_shop(): void
    {
        $this->post('/agent/offers', ['prices' => [Bundle::where('name', '1GB')->value('id') => 23, Bundle::where('name', '200 SMS')->value('id') => 12]]);
        $this->post('/agent/settings', ['pay_type' => 'till', 'pay_number' => '1663891']);
        $this->post('/agent/poster', ['contact_phone' => '0712 345 678', 'slogan' => 'Haraka & poa'])->assertSessionHasNoErrors();
        $text = $this->picture();
        foreach (['AMANI', 'AIRTIME', 'KSH 23', '1GB  1 HOUR', 'KSH 12', '200 SMS  24 HOURS', 'TILL NUMBER 1663891', '0712 345 678', 'HARAKA &amp; POA'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertStringNotContainsString('MINUTES DEALS', $text);
        $this->assertStringNotContainsString('PAYBILL', $text);
        $this->get(route('shop', $this->shop))->assertSee('0712 345 678');
    }

    public function test_contact_is_private_until_the_agent_saves_it(): void
    {
        $this->assertStringContainsString('0700 555 107', $this->picture());
        $this->get(route('shop', $this->shop))->assertDontSee('0700 555 107');
        $this->post('/agent/poster', ['contact_phone' => '12345'])->assertSessionHasErrors('contact_phone');
        $this->post('/agent/poster', ['contact_phone' => '0712345678', 'slogan' => str_repeat('a', 41)])->assertSessionHasErrors('slogan');
        $this->post('/logout');
        $this->get('/agent/poster/picture')->assertRedirect('/login');
    }

    public function test_no_poster_before_the_shop_is_ready(): void
    {
        $this->shop->offers()->delete();
        $this->get('/agent/poster')->assertOk()->assertSee('Set your prices');
        $this->get('/agent/poster/picture')->assertNotFound();
    }

    public function test_any_name_and_any_list_stays_on_the_page(): void
    {
        $offers = $this->shop->onSale();
        foreach (['A', 'Mama Wanjiku and Sons General Supplies Enterprises', '<b>"Q" & Ñ</b>', str_repeat('W', 60)] as $name) {
            foreach ([1, 9, 40] as $count) {
                $this->shop->shop_name = $name;
                $p = Poster::make($this->shop, collect(range(0, $count - 1))->map(fn ($i) => $offers[$i % 9]));
                $this->assertLessThanOrEqual(1383, $p['how']['y'] + $p['how']['height']);
                $this->assertLessThan($p['boxes'][0]['y'], $p['slogan']['y'] + 50);
                foreach ($p['title'] as $line) {
                    $this->assertLessThanOrEqual(501, Poster::width($line['text'], $line['size']));
                }
            }
            $this->shop->save();
            $this->picture();
        }
    }

    public function test_tunukiwa_may_share_a_size_with_data_and_says_how_often(): void
    {
        $data = ['kind' => 'data', 'name' => '750MB', 'validity' => '24 hours', 'once_daily' => '1', 'ussd_code' => '*180#', 'menu_steps' => 'x', 'is_active' => 1];
        $this->actingAs(User::where('phone', '254700555100')->first());
        $this->post('/control/bundles', $data)->assertSessionHasNoErrors();
        $this->post('/control/bundles', $data)->assertSessionHasErrors('validity');
        $this->post('/control/bundles', ['kind' => 'tunukiwa', 'once_daily' => '0'] + $data)->assertSessionHasNoErrors();
        $this->post('/control/bundles', ['name' => '900MB', 'once_daily' => ''] + $data)->assertSessionHasNoErrors();
        $this->get('/control/bundles')->assertOk();
        [$first, $second] = [Bundle::where('name', '750MB')->where('kind', 'data')->first(), Bundle::where('kind', 'tunukiwa')->first()];
        $this->assertSame([true, false, null], [$first->once_daily, $second->once_daily, Bundle::where('name', '900MB')->first()->once_daily]);
        $this->assertSame(['750MB, 24 hours', 'Tunukiwa 750MB, 24 hours'], [$first->title(), $second->title()]);

        $this->actingAs($this->shop->user)->post('/agent/offers', ['prices' => [$first->id => 55, $second->id => 52]])->assertSessionHasNoErrors();
        $text = $this->picture();
        $this->assertStringContainsString('BUY ONCE A DAY PER LINE', $text);
        $this->assertStringContainsString('BUY MANY TIMES A DAY', $text);
    }
}
