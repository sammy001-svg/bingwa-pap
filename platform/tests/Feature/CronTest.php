<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Device;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\OrderService;
use App\Support\CronJob;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CronTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['services.shanfix' => ['url' => 'https://sms.test', 'client_id' => 'c', 'key' => 'k', 'sender' => 'BingwaPap', 'daily_limit' => 100]]);
        Http::fake(['sms.test/*' => Http::response('{"success":true,"message_id":1,"units_charged":1,"remaining_units":"99"}')]);
    }

    private function staff(string $role): User
    {
        return User::where('role', $role)->first() ?? User::factory()->create(['role' => $role, 'phone' => '254700999'.random_int(100, 999)]);
    }

    private function phone(Agent $agent, string $token): Device
    {
        return tap((new Device(['name' => $token]))->forceFill(['agent_id' => $agent->id, 'token_hash' => hash('sha256', $token), 'last_seen_at' => now(), 'ready_at' => now()]))->save();
    }

    /** A real command sends its waiting texts as it ends; the test tool leaves that to us. */
    private function cron(): void
    {
        $this->artisan('schedule:run')->assertSuccessful()->run();
        defer()->invoke();
    }

    private function texts(): int
    {
        return SmsLog::where('kind', 'notice')->count();
    }

    public function test_admin_sees_the_line_to_paste_and_whether_it_runs(): void
    {
        $this->actingAs($this->staff('admin'));
        $this->get('/control/cron')->assertOk()->assertSee('never run on this site')->assertSee('artisan schedule:run')->assertSee('Settings')->assertSee(CronJob::key());
        $this->get('/control')->assertSee('The cron job is not running every minute');

        $this->cron();
        $this->get('/control/cron')->assertSee('The cron job is running')->assertSee('Done');
        $this->get('/control')->assertDontSee('The cron job is not running every minute');

        $this->travel(15)->minutes();
        $this->cron();
        $this->assertSame('slow', CronJob::state());
        $this->get('/control/cron')->assertSee('It should run every minute')->assertSee('15 min');
        $this->travel(1)->minutes();
        $this->cron();
        $this->assertSame('on', CronJob::state());
        $this->travel(1)->hours();
        $this->get('/control/cron')->assertSee('is not running');

        foreach (['support', 'finance', 'agent'] as $role) {
            $this->actingAs($this->staff($role))->get('/control/cron')->assertForbidden();
        }
    }

    public function test_one_broken_job_is_shown_and_does_not_stop_the_others(): void
    {
        $this->mock(OrderService::class)->shouldReceive('flagStale')->andThrow(new \RuntimeException('broken'));
        $this->cron();
        $this->assertFalse(CronJob::last('flag-stale-orders')['ok']);
        $this->assertTrue(CronJob::last('watch-phones')['ok']);
        $this->assertTrue(CronJob::last('finish-shop-payments')['ok']);
        $this->assertSame('on', CronJob::state());
    }

    public function test_the_web_address_does_the_same_work_only_with_its_key(): void
    {
        $this->get('/api/cron/'.str_repeat('a', 40))->assertNotFound();
        $this->assertSame('off', CronJob::state());
        $this->get('/api/cron/'.CronJob::key())->assertOk()->assertCookieMissing('bingwa-pap-session');
        $this->assertSame('on', CronJob::state());
        $this->assertTrue(CronJob::last('finish-token-payments')['ok']);
    }

    public function test_an_agent_is_told_once_when_an_open_shop_loses_its_phone(): void
    {
        $agent = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        Device::where('agent_id', $agent->id)->delete();
        $agent->forceFill(['selling_on' => true])->save();
        $this->phone($agent, 'one');

        $this->travel(10)->minutes();
        $this->cron();
        $this->assertSame(0, $this->texts());

        $this->travel(6)->minutes();
        $this->cron();
        $this->travel(30)->minutes();
        $this->cron();
        $this->assertSame(1, $this->texts());
        Http::assertSent(fn ($r) => $r['to'] === $agent->user->phone && str_contains($r['message'], 'silent') && strlen($r['message']) <= 160);

        // It comes back and is lost again, which is a new problem.
        $this->postJson('/api/device/orders/next', [], ['Authorization' => 'Bearer one'])->assertOk();
        $this->travel(16)->minutes();
        $this->cron();
        $this->assertSame(2, $this->texts());
    }

    public function test_a_locked_phone_says_so_in_the_portal_and_in_one_text(): void
    {
        $agent = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        Device::where('agent_id', $agent->id)->delete();
        $agent->forceFill(['selling_on' => true])->save();
        $phone = $this->phone($agent, 'one');
        $say = fn (string $state) => $this->postJson('/api/device/state', ['state' => $state], ['Authorization' => 'Bearer one']);
        $say('nonsense')->assertStatus(422);

        // It still answers every minute, so it is online, but it cannot sell.
        for ($i = 0; $i < 20; $i++) {
            $this->travel(1)->minutes();
            $say('locked')->assertOk();
            $this->cron();
        }
        $this->assertSame(1, $this->texts());
        Http::assertSent(fn ($r) => str_contains($r['message'], 'because it is locked') && strlen($r['message']) <= 160);
        $this->actingAs($agent->user)->get('/agent')->assertSee('no phone is sending bundles')->assertSee('Locked');
        $this->get('/agent/phones')->assertSee('Remove its screen lock');
        $this->assertFalse(Device::able()->whereKey($phone->id)->exists());

        $this->postJson('/api/device/orders/next', [], ['Authorization' => 'Bearer one'])->assertOk();
        $this->get('/agent')->assertDontSee('no phone is sending bundles')->assertSee('Online');
        foreach (Device::TROUBLES as [, $why, $do]) {
            $this->assertLessThanOrEqual(160, strlen("Bingwa Pap: your selling phone is not sending bundles because $why. $do"));
        }
    }

    public function test_no_text_when_the_silence_is_on_purpose_or_another_phone_sells(): void
    {
        $agent = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        Device::where('agent_id', $agent->id)->delete();
        $agent->forceFill(['selling_on' => true])->save();
        $one = $this->phone($agent, 'one');

        // Stopped in the app.
        $this->postJson('/api/device/state', ['state' => 'stopped'], ['Authorization' => 'Bearer one'])->assertOk();
        $this->travel(20)->minutes();
        $this->cron();

        // Started again, then the shop is switched off in the portal.
        $this->postJson('/api/device/orders/next', [], ['Authorization' => 'Bearer one'])->assertOk();
        $this->assertNull($one->fresh()->stopped_at);
        $agent->forceFill(['selling_on' => false])->save();
        $this->travel(20)->minutes();
        $this->cron();

        // Open again, with a second phone that still answers.
        $agent->forceFill(['selling_on' => true])->save();
        $this->phone($agent, 'two');
        $this->cron();

        // Both gone for more than a day before the cron job first ran.
        $this->travel(2)->days();
        $this->cron();
        $this->assertSame(0, $this->texts());
    }
}
