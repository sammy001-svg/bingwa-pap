<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::where('role', $role)->firstOrFail());
    }

    public function test_public_pages_open(): void
    {
        foreach (['/', '/login', '/register', '/password', '/up'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/')->assertHeader('X-Frame-Options', 'DENY')->assertSee('Not made by or affiliated with Safaricom');
    }

    public function test_each_role_reaches_only_its_own_area(): void
    {
        $shop = Agent::firstOrFail()->id;
        $allowed = [
            'customer' => ['/account'],
            'agent' => ['/agent', '/agent/poster', '/agent/poster/picture', '/agent/offers', '/agent/phones', '/agent/tokens', '/agent/orders', '/agent/orders/export', '/agent/customers', '/agent/settings', '/agent/mpesa'],
            'finance' => ['/control', '/control/finance', '/control/agents', '/control/agents/'.$shop, '/control/orders', '/control/tokens'],
            'support' => ['/control', '/control/agents', '/control/agents/'.$shop, '/control/orders'],
            'admin' => ['/control', '/control/finance', '/control/agents', '/control/agents/'.$shop, '/control/orders', '/control/bundles', '/control/sms', '/control/mpesa', '/control/audit', '/control/tokens'],
        ];
        $urls = ['/agent/mpesa', '/control/mpesa', '/control/finance', '/agent/poster', '/agent/poster/picture', '/control/sms', '/agent/orders', '/agent/orders/export', '/agent/customers', '/agent/settings', '/control/orders', '/control/agents/'.$shop, '/agent/tokens', '/control/tokens', '/account', '/agent', '/agent/offers', '/agent/phones', '/control', '/control/agents', '/control/bundles', '/control/audit'];

        foreach ($urls as $url) {
            $this->get($url)->assertRedirect('/login');
        }
        foreach ($allowed as $role => $open) {
            foreach ($urls as $url) {
                $page = $this->as(Role::from($role))->get($url);
                match (true) {
                    in_array($url, $open) => $page->assertOk(),
                    // An account without a shop is asked to open one, and an account that needs none goes to its own first page.
                    $role === 'customer' && str_starts_with($url, '/agent') => $page->assertRedirect('/account'),
                    $url === '/account' => $page->assertRedirect($open[0]),
                    default => $page->assertForbidden(),
                };
            }
        }
    }

    public function test_dark_is_the_normal_look_and_light_is_remembered(): void
    {
        $this->as(Role::Admin)->get('/control')->assertOk()->assertDontSee('data-theme', false);
        $this->withUnencryptedCookie('theme', 'light')->get('/control')->assertSee('data-theme="light"', false);
        $this->withUnencryptedCookie('theme', '"><script>')->get('/control')->assertDontSee('data-theme', false);
    }

    public function test_only_admin_approves_and_it_is_logged(): void
    {
        $agent = Agent::where('status', 'pending')->firstOrFail();
        $this->as(Role::Support)->patch("/control/agents/$agent->id", ['status' => 'approved'])->assertForbidden();
        $this->as(Role::Agent)->patch("/control/agents/$agent->id", ['status' => 'approved'])->assertForbidden();

        $this->as(Role::Admin)->patch("/control/agents/$agent->id", ['status' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $agent->fresh()->status->value);
        $this->assertDatabaseHas('audit_logs', ['action' => 'agent.approved', 'subject_id' => $agent->id]);

        $this->patch("/control/agents/$agent->id", ['status' => 'rejected'])->assertSessionHasErrors('status');
        $this->assertSame('approved', $agent->fresh()->status->value);
    }

    public function test_audit_entries_cannot_be_changed(): void
    {
        $log = AuditLog::record('test');
        $this->expectException(LogicException::class);
        $log->update(['action' => 'edited']);
    }
}
