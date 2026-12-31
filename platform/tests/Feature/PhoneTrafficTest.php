<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Agent;
use App\Models\Bundle;
use App\Models\Checkout;
use App\Models\Device;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\OtpService;
use App\Services\PhoneWatch;
use App\Services\SmsDelayed;
use App\Services\SmsFailed;
use App\Services\SmsSender;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\FakesOnfon;
use Tests\TestCase;

/** What must keep working when thousands of phones and customers use the site together. */
class PhoneTrafficTest extends TestCase
{
    use FakesOnfon, RefreshDatabase;

    private Agent $shop;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('bootstrap/phones.php');
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $this->onfon();
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        Device::where('agent_id', $this->shop->id)->delete();
        Order::where('agent_id', $this->shop->id)->update(['created_at' => now()->subDays(2), 'status' => OrderStatus::Delivered]);
        $this->phone($this->shop, 'one');
        $this->freezeSecond();
    }

    private function phone(Agent $agent, string $token): Device
    {
        return tap((new Device(['name' => $token]))->forceFill(['agent_id' => $agent->id, 'token_hash' => hash('sha256', $token), 'last_seen_at' => now(), 'ready_at' => now()]))->save();
    }

    private function quick(string $token = 'one', int $online = 0): ?array
    {
        return bingwa_phone_answer($this->facts($token), now()->timestamp, $online);
    }

    private function facts(string $token = 'one'): ?array
    {
        return bingwa_phone_facts(DB::connection()->getPdo(), $token, now()->timestamp);
    }

    private function site(string $token = 'one')
    {
        return $this->postJson('/api/device/orders/next', [], ['Authorization' => "Bearer $token"]);
    }

    private function order(OrderStatus $status = OrderStatus::Queued, array $more = []): Order
    {
        $payment = Payment::create(['agent_id' => $this->shop->id, 'receipt' => strtoupper(Str::random(10)), 'amount_cents' => 2000, 'payer_phone' => '254712345678', 'paid_at' => now()]);

        return Order::create($more + ['agent_id' => $this->shop->id, 'payment_id' => $payment->id, 'bundle_id' => Bundle::whereNotNull('menu_steps')->value('id'), 'recipient' => '254712345678', 'status' => $status]);
    }

    public function test_the_quick_answer_never_differs_from_the_answer_of_the_site(): void
    {
        Setting::updateOrCreate(['name' => 'tokens_per_order'], ['value' => '3']);
        $device = Device::where('name', 'one')->firstOrFail();
        $order = $this->order();
        $orders = [
            'none' => ['status' => OrderStatus::Delivered],
            'waiting' => ['status' => OrderStatus::Queued],
            'due now' => ['status' => OrderStatus::Queued, 'next_try_at' => now()],
            'later' => ['status' => OrderStatus::Queued, 'next_try_at' => now()->addSeconds(12)],
            'being sent' => ['status' => OrderStatus::Sending, 'device_id' => $device->id, 'claimed_at' => now()],
            'never finished' => ['status' => OrderStatus::Sending, 'device_id' => $device->id, 'claimed_at' => now()->subMinutes(6)],
            'needs the agent' => ['status' => OrderStatus::Choose],
        ];
        [$quickly, $given] = [0, 0];

        foreach (['approved', 'suspended'] as $status) {
            foreach ([true, false] as $on) {
                foreach ([0, 2, 3] as $tokens) {
                    foreach ([null, now()->subMinute(), now()->addHour()] as $plan) {
                        foreach ($orders as $name => $set) {
                            $case = json_encode([$status, $on, $tokens, $plan, $name]);
                            $this->shop->forceFill(['status' => $status, 'selling_on' => $on, 'tokens' => $tokens, 'unlimited_until' => $plan])->save();
                            $order->fresh()->forceFill($set + ['next_try_at' => null, 'device_id' => null, 'claimed_at' => null, 'attempt' => 1])->save();

                            $quick = $this->quick();
                            $real = $this->site()->assertOk()->json();
                            if ($real['order']) {
                                $this->assertNull($quick, "An order was missed: $case");
                                $given++;
                            } elseif ($quick) {
                                $this->assertSame($real, $quick, $case);
                                $quickly++;
                            } else {
                                $this->assertContains($name, ['never finished'], "The site was started for nothing: $case");
                            }
                        }
                    }
                }
            }
        }
        $this->assertGreaterThan(150, $quickly);
        $this->assertGreaterThan(30, $given);
    }

    public function test_a_strange_or_removed_phone_is_left_to_the_site(): void
    {
        $this->assertNull($this->quick('wrong'));
        $this->site('wrong')->assertUnauthorized();

        $this->shop->user->forceFill(['is_active' => false])->save();
        $this->assertNull($this->quick());
        $this->site()->assertUnauthorized();

        $this->shop->user->forceFill(['is_active' => true])->save();
        $this->assertNotNull($this->quick());
        Device::where('name', 'one')->update(['revoked_at' => now()]);
        $this->assertNull($this->quick());
        $this->site()->assertUnauthorized();
    }

    public function test_a_quick_answer_still_notes_that_the_phone_is_there(): void
    {
        $device = Device::where('name', 'one')->firstOrFail();
        $see = function () use ($device) {
            DB::enableQueryLog();
            bingwa_phone_seen(DB::connection()->getPdo(), $this->facts(), now()->timestamp);

            return $device->refresh();
        };
        $first = $device->fresh()->last_seen_at;
        $this->travel(55)->seconds();
        $this->assertEquals($first, $see()->last_seen_at); // A moment ago is good enough.
        $this->travel(10)->seconds();
        $this->assertEquals(now(), $see()->last_seen_at);
        $this->assertEquals(now(), $device->ready_at);

        $device->forceFill(['trouble' => 'locked'])->save();
        $this->assertNull($see()->trouble);
        $device->forceFill(['stopped_at' => now()])->save();
        $this->assertNull($see()->stopped_at);
        $this->assertTrue($device->isOnline());
    }

    public function test_phones_ask_less_often_when_there_are_many_and_never_later_than_an_order_is_due(): void
    {
        $wait = fn (int $online) => $this->quick(online: $online)['wait'];
        $this->assertSame([30, 30, 60, 90, 90], array_map($wait, [0, 100, 3000, 6000, 50000]));

        // Payments that the website hears first.
        $this->shop->forceFill(['direct_at' => now()])->save();
        $this->assertSame([15, 60], array_map($wait, [100, 3000]));

        // A customer is typing the PIN on the shop's page.
        $paying = Checkout::create(['agent_id' => $this->shop->id, 'bundle_id' => Bundle::value('id'), 'token' => Str::random(40), 'amount_cents' => 2000, 'payer' => '254712345678', 'recipient' => '254712345678']);
        $this->assertSame([5, 15, 20], array_map($wait, [100, 3000, 50000]));
        $paying->delete();

        $order = $this->order(more: ['next_try_at' => now()->addSeconds(8)]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subHour()]);
        $this->assertSame([8, 8], array_map($wait, [100, 50000]));
    }

    public function test_the_phones_that_are_on_are_counted_every_minute(): void
    {
        $file = storage_path('framework/phones.txt');
        $before = is_file($file) ? file_get_contents($file) : null;
        try {
            Device::query()->update(['last_seen_at' => now()->subHour()]);
            foreach (['two', 'three'] as $name) {
                $this->phone($this->shop, $name);
            }
            app(PhoneWatch::class)->run();
            $this->assertSame(2, bingwa_phones_online());
        } finally {
            $before === null ? @unlink($file) : file_put_contents($file, $before);
        }
    }

    public function test_when_nearly_all_phones_go_silent_together_nobody_is_texted(): void
    {
        $phones = [];
        foreach (range(1, 12) as $i) {
            $user = User::factory()->create(['role' => 'agent', 'phone' => '2547001'.str_pad((string) $i, 5, '0', STR_PAD_LEFT)]);
            $shop = (new Agent)->forceFill(['user_id' => $user->id, 'shop_name' => "Many $i", 'town' => 'Nairobi', 'status' => 'approved', 'selling_on' => true]);
            $shop->save();
            $phones[] = $this->phone($shop, "many$i");
        }
        $texts = function () {
            app(PhoneWatch::class)->run();
            defer()->invoke();

            return SmsLog::where('kind', 'notice')->count();
        };

        $this->travel(20)->minutes();
        $this->assertSame(0, $texts());

        // All but one are back.
        Device::whereKey(collect($phones)->skip(1)->pluck('id'))->orWhere('name', 'one')->update(['ready_at' => now(), 'last_seen_at' => now()]);
        $this->assertSame(1, $texts());
        $this->assertSame(1, $texts());
        $this->assertSame('254700100001', SmsLog::latest('id')->first()->phone);
    }

    public function test_people_behind_one_address_do_not_block_each_other(): void
    {
        $key = fn (string $path) => RateLimiter::limiter('safaricom')(Request::create($path, 'POST'))->key;
        $this->assertNotSame($key('/api/paid/1/abc'), $key('/api/paid/2/abc'));

        // Customers of many shops on one mobile network, each following a payment.
        foreach (range(1, 130) as $i) {
            $this->getJson('/buy/'.Str::random(40).'/stage')->assertNotFound();
        }

        $otp = app(OtpService::class);
        foreach (range(100, 199) as $i) {
            $otp->throttle("254711000$i", 'register');
            foreach (range(1, 3) as $again) {
                $otp->throttle("254711000$i", 'login');
            }
        }
        $this->assertSame(100, RateLimiter::attempts('otp-from:127.0.0.1'));
    }

    public function test_receipts_do_not_wait_for_an_sms_service_that_is_away_but_codes_still_try(): void
    {
        $this->app->forgetInstance('http');
        $away = true;
        $this->onfon(function () use (&$away) {
            return $away ? throw new ConnectionException('away') : self::accepted();
        });
        $send = function (string $kind) {
            try {
                app(SmsSender::class)->send('254712345678', 'Hello', $kind);
            } catch (SmsFailed $e) {
                return $e instanceof SmsDelayed ? 'tried' : $e->getMessage();
            }

            return 'sent';
        };

        $this->assertSame(array_fill(0, 5, 'tried'), array_map($send, array_fill(0, 5, 'receipt')));
        $this->assertSame('The SMS service was not answering.', $send('receipt'));
        $this->assertSame('The SMS service was not answering.', $send('notice'));
        $this->assertSame('tried', $send('code'));

        $away = false;
        $this->assertSame('sent', $send('code'));
        $this->travel(61)->seconds();
        $this->assertSame('sent', $send('receipt'));
    }

    public function test_the_admin_sets_the_daily_limit_and_is_warned_before_it_is_reached(): void
    {
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->assertSame(100, SmsSender::limit());
        $this->get('/control/sms')->assertOk()->assertSee('Most texts in a day')->assertDontSee('of your daily SMS limit is used');

        $form = ['receipts_by' => 'platform', 'sms_agent_notices' => '1'];
        $this->post('/control/sms/settings', $form + ['sms_daily_limit' => '50'])->assertSessionHasErrors('sms_daily_limit');
        $this->post('/control/sms/settings', $form + ['sms_daily_limit' => '200'])->assertSessionHasNoErrors();
        $this->assertSame(200, SmsSender::limit());

        foreach (range(1, 160) as $i) {
            RateLimiter::hit('sms:other', 86400);
        }
        $this->get('/control/sms')->assertSee('80% of your daily SMS limit is used');
        $this->get('/control')->assertSee('80% of your daily SMS limit is used')->assertSee('Raise the limit');
        $this->post('/control/sms/settings', $form + ['sms_daily_limit' => '5000'])->assertSessionHasNoErrors();
        $this->get('/control')->assertDontSee('of your daily SMS limit');
    }

    public function test_settings_are_read_once_for_a_page_and_never_stale(): void
    {
        DB::enableQueryLog();
        Setting::read('support_phone');
        Setting::read('welcome_tokens');
        Setting::read('token_target');
        $this->assertCount(1, DB::getQueryLog());

        Setting::updateOrCreate(['name' => 'support_phone'], ['value' => '254700555198']);
        $this->assertSame('254700555198', Setting::read('support_phone'));
        Setting::findOrFail('support_phone')->delete();
        $this->assertNull(Setting::read('support_phone'));
    }
}
