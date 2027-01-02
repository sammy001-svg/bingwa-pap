<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Bundle;
use App\Models\OtpCode;
use App\Models\SmsAccount;
use App\Models\User;
use App\Services\OtpService;
use App\Services\SmsSender;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private object $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sms = new class extends SmsSender
        {
            public ?string $code = null;

            public function send(string $phone, string $message, string $kind = 'code', bool $real = false, ?SmsAccount $shop = null): void
            {
                preg_match('/\d{6}/', $message, $m);
                $this->code = $m[0] ?? $this->code;
            }
        };
        $this->app->instance(SmsSender::class, $this->sms);
    }

    private function details(array $extra = []): array
    {
        return $extra + ['name' => 'Test', 'shop_name' => 'Duka', 'town' => 'Thika', 'phone' => '0712 345 678', 'password' => 'password-123', 'password_confirmation' => 'password-123'];
    }

    private function wrong(): string
    {
        return $this->sms->code === '000000' ? '111111' : '000000';
    }

    public function test_people_can_look_at_the_password_they_type(): void
    {
        $this->withSession(['pending_reset' => '254712345678']);
        foreach (['/login' => 1, '/register' => 2, '/password/new' => 2] as $page => $boxes) {
            $this->assertSame($boxes, preg_match_all('/type="password"[^>]* data-peek/', $this->get($page)->assertOk()->getContent()));
        }
    }

    public function test_an_account_exists_only_after_the_code(): void
    {
        $this->post('/register', $this->details())->assertRedirect('/register/code');
        $this->assertDatabaseCount('users', 0);
        $this->post('/register/code', ['code' => $this->wrong()])->assertSessionHasErrors('code');
        $this->post('/register/code', ['code' => $this->sms->code])->assertRedirect('/agent');
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['phone' => '254712345678', 'role' => 'agent']);
    }

    public function test_everybody_who_signs_up_gets_a_shop_that_waits_for_us(): void
    {
        $this->get('/register')->assertOk()->assertDontSee('name="type"', false)->assertSee('name="shop_name"', false);
        $this->post('/register', $this->details(['shop_name' => '', 'town' => ' ']))->assertSessionHasErrors(['shop_name' => 'Enter your shop name.', 'town' => 'Enter your town.']);
        // The old form, still open in somebody's browser, could ask for a customer account.
        $this->post('/register', $this->details(['type' => 'customer', 'role' => 'admin', 'status' => 'approved']));
        $this->post('/register/code', ['code' => $this->sms->code])->assertRedirect('/agent');
        $this->get('/agent')->assertOk()->assertSee('reviewing your shop');
        $this->assertDatabaseHas('agents', ['shop_name' => 'Duka', 'status' => 'pending']);
        $this->assertSame(Role::Agent, User::first()->role);
    }

    public function test_a_seller_sets_everything_up_while_waiting_and_sells_once_approved(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->post('/register', $this->details());
        $this->post('/register/code', ['code' => $this->sms->code]);
        $this->post('/logout');

        // Signing in again works long before anybody has approved the shop.
        $this->post('/login', ['phone' => '0712345678', 'password' => 'password-123'])->assertRedirect('/login/code');
        $this->post('/login/code', ['code' => $this->sms->code])->assertRedirect('/agent');
        foreach (['', '/orders', '/customers', '/offers', '/bundles/new', '/poster', '/phones', '/tokens', '/mpesa', '/sms', '/settings'] as $page) {
            $this->get("/agent$page")->assertOk()->assertSee('In review')->assertDontSee('id="selling"', false);
        }

        $shop = Agent::where('shop_name', 'Duka')->firstOrFail();
        $this->post('/agent/settings', ['pay_type' => 'till', 'pay_number' => '555123'])->assertSessionHasNoErrors();
        $this->post('/agent/offers', ['prices' => [Bundle::whereNull('agent_id')->where('is_active', true)->value('id') => 20]])->assertSessionHasNoErrors();
        $this->post('/agent/phones', ['name' => 'My phone'])->assertSessionHasNoErrors();
        $shop->devices()->firstOrFail()->forceFill(['token_hash' => hash('sha256', 'x')])->save();
        $this->assertSame([], $shop->fresh()->setupLeft());
        $this->post('/agent/selling', ['on' => 1])->assertSessionHasErrors(['on' => 'You can switch on selling once our team has approved your shop.']);
        $this->assertFalse($shop->fresh()->canSell());

        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->get('/control')->assertSee('Duka');
        $this->patch("/control/agents/$shop->id", ['status' => 'approved'])->assertSessionHasNoErrors();
        $this->actingAs($shop->user->fresh())->get('/agent')->assertOk()->assertDontSee('In review')->assertSee('id="selling"', false);
        $this->post('/agent/selling', ['on' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($shop->fresh()->canSell());
    }

    public function test_an_account_without_a_shop_opens_one_and_lands_in_its_portal(): void
    {
        $user = User::factory()->create(['name' => 'Asha', 'phone' => '254712345678']);
        $this->get('/agent/offers')->assertRedirect('/login');
        $this->post('/login', ['phone' => '0712345678', 'password' => 'password-123'])->assertRedirect('/agent/offers');
        $this->get('/agent/offers')->assertRedirect('/account');
        $this->get('/account')->assertOk()->assertSee('Hello Asha.')->assertSee('name="shop_name"', false)->assertDontSee('Buy from an agent');
        $this->post('/agent/selling', ['on' => 1])->assertForbidden();

        $this->post('/account', ['shop_name' => 'Asha Deals'])->assertSessionHasErrors(['town' => 'Enter your town.']);
        $this->assertSame(Role::Customer, $user->fresh()->role);
        $this->post('/account', ['shop_name' => 'Asha Deals', 'town' => 'Kisumu', 'role' => 'admin', 'status' => 'approved'])->assertRedirect('/agent');
        $this->actingAs($user->fresh())->get('/agent')->assertOk()->assertSee('reviewing your shop');
        $this->assertDatabaseHas('agents', ['user_id' => $user->id, 'shop_name' => 'Asha Deals', 'town' => 'Kisumu', 'status' => 'pending']);

        // Sent twice, or by our own staff: nothing more happens.
        $this->post('/account', ['shop_name' => 'Second', 'town' => 'Kisumu'])->assertRedirect('/agent');
        $this->get('/account')->assertRedirect('/agent');
        $admin = User::factory()->role(Role::Admin)->create();
        $this->actingAs($admin)->post('/account', ['shop_name' => 'Second', 'town' => 'Kisumu'])->assertRedirect('/control');
        $this->assertSame(Role::Admin, $admin->fresh()->role);
        $this->assertDatabaseCount('agents', 1);
        $this->assertSame(1, AuditLog::where('action', 'shop.opened')->count());
    }

    public function test_somebody_halfway_during_the_update_is_asked_for_the_shop(): void
    {
        $this->withSession(['pending_registration' => ['type' => 'customer', 'name' => 'T', 'phone' => '254712345678', 'shop_name' => null, 'town' => null, 'password' => 'x']])
            ->post('/register/code', ['code' => '123456'])->assertRedirect('/register');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_wrong_passwords_are_limited(): void
    {
        $user = User::factory()->create(['phone' => '254712345678']);
        foreach (range(1, 5) as $i) {
            $this->post('/login', ['phone' => '0712345678', 'password' => 'nope'])->assertSessionHasErrors('phone');
        }
        $this->post('/login', ['phone' => '0712345678', 'password' => 'password-123'])->assertSessionHasErrors('phone');
        $this->assertGuest();
        $this->travel(11)->minutes();
        $this->post('/login', ['phone' => '+254 712 345 678', 'password' => 'password-123'])->assertRedirect('/account');
        $this->assertAuthenticatedAs($user);
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_staff_and_agents_need_a_code_after_the_password(): void
    {
        $admin = User::factory()->role(Role::Admin)->create();
        $this->post('/login', ['phone' => $admin->phone, 'password' => 'password-123'])->assertRedirect('/login/code');
        $this->assertGuest();
        $this->get('/control')->assertRedirect('/login');
        $this->post('/login/code', ['code' => $this->sms->code])->assertRedirect('/control');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_code_expires_locks_and_works_once(): void
    {
        $admin = User::factory()->role(Role::Admin)->create();
        $login = fn () => $this->post('/login', ['phone' => $admin->phone, 'password' => 'password-123']);

        $login();
        $this->travel(11)->minutes();
        $this->post('/login/code', ['code' => $this->sms->code])->assertSessionHasErrors('code');

        $login();
        foreach (range(1, 5) as $i) {
            $this->post('/login/code', ['code' => $this->wrong()]);
        }
        $this->post('/login/code', ['code' => $this->sms->code])->assertSessionHasErrors('code');
        $this->assertGuest();

        $login();
        $used = $this->sms->code;
        $this->post('/login/code', ['code' => $used])->assertRedirect('/control');
        $this->assertNotNull(OtpCode::first()->used_at);
        $this->assertFalse(app(OtpService::class)->verify($admin->phone, 'login', $used));
    }

    public function test_password_reset_changes_password_but_never_for_staff(): void
    {
        $user = User::factory()->create();
        $this->post('/password', ['phone' => $user->phone])->assertRedirect('/password/new');
        $new = ['password' => 'new-pass-456', 'password_confirmation' => 'new-pass-456'];
        $this->post('/password/new', $new + ['code' => $this->sms->code])->assertRedirect('/login');
        $this->post('/login', ['phone' => $user->phone, 'password' => 'new-pass-456'])->assertRedirect('/account');
        $this->post('/logout');

        $this->sms->code = null;
        $admin = User::factory()->role(Role::Admin)->create();
        $this->post('/password', ['phone' => $admin->phone])->assertRedirect('/password/new');
        $this->assertNull($this->sms->code);
    }

    public function test_deactivated_account_is_signed_out(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/account')->assertOk();
        $user->forceFill(['is_active' => false])->save();
        $this->get('/account')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(0, AuditLog::where('action', 'login.succeeded')->count());
    }
}
