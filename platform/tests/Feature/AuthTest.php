<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\OtpCode;
use App\Models\SmsAccount;
use App\Models\User;
use App\Services\OtpService;
use App\Services\SmsSender;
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
                $this->code = $m[0];
            }
        };
        $this->app->instance(SmsSender::class, $this->sms);
    }

    private function details(array $extra = []): array
    {
        return $extra + ['type' => 'customer', 'name' => 'Test', 'phone' => '0712 345 678', 'password' => 'password-123', 'password_confirmation' => 'password-123'];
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

    public function test_customer_account_exists_only_after_the_code(): void
    {
        $this->post('/register', $this->details())->assertRedirect('/register/code');
        $this->assertDatabaseCount('users', 0);
        $this->post('/register/code', ['code' => $this->wrong()])->assertSessionHasErrors('code');
        $this->post('/register/code', ['code' => $this->sms->code])->assertRedirect('/account');
        $this->assertAuthenticated();
        $this->get('/account')->assertOk()->assertSee('0712 345 678');
        $this->assertDatabaseHas('users', ['phone' => '254712345678', 'role' => 'customer']);
    }

    public function test_agent_starts_pending_and_cannot_choose_a_staff_role(): void
    {
        $this->post('/register', $this->details(['type' => 'admin']))->assertSessionHasErrors('type');
        $this->post('/register', $this->details(['type' => 'agent']))->assertSessionHasErrors(['shop_name', 'town']);
        $this->post('/register', $this->details(['type' => 'agent', 'shop_name' => 'Duka', 'town' => 'Thika', 'role' => 'admin', 'status' => 'approved']));
        $this->post('/register/code', ['code' => $this->sms->code])->assertRedirect('/agent');
        $this->get('/agent')->assertOk()->assertSee('reviewing your shop');
        $this->assertDatabaseHas('agents', ['shop_name' => 'Duka', 'status' => 'pending']);
        $this->assertSame(Role::Agent, User::first()->role);
    }

    public function test_customer_signs_in_and_wrong_passwords_are_limited(): void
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
