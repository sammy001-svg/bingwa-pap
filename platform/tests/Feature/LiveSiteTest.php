<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Device;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\BackupService;
use App\Services\OrderService;
use App\Services\SmsSender;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\FakesOnfon;
use Tests\TestCase;

class LiveSiteTest extends TestCase
{
    use FakesOnfon, RefreshDatabase;

    private function live(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->withSession(['_token' => 't']);
    }

    public function test_a_developers_computer_sends_nothing_unless_a_real_test_is_asked_for(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $this->onfon();
        $this->app->detectEnvironment(fn () => 'local');
        app(SmsSender::class)->send('254712345678', 'x');
        Http::assertNothingSent();

        $this->withSession(['_token' => 't'])->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->post('/control/sms/test', ['_token' => 't', 'phone' => '0712345678'])->assertSessionHas('status');
        Http::assertSentCount(1);
        $this->get('/control/sms')->assertSee('KES 1,234.56')->assertSee('0712 *** 678')->assertDontSee('secret-key');
    }

    public function test_agents_are_told_once_and_a_failed_text_undoes_nothing(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $this->onfon(fn () => Http::response('', 500));
        $agent = Agent::where('status', 'pending')->firstOrFail();
        $admin = User::where('role', 'admin')->firstOrFail();
        $this->actingAs($admin)->patch("/control/agents/$agent->id", ['status' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $agent->fresh()->status->value);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('sms_logs', ['phone' => $agent->user->phone, 'kind' => 'notice', 'status' => 'failed']);

        $this->post('/control/sms/settings', ['receipts_by' => 'phone'])->assertSessionHasNoErrors();
        $this->patch("/control/agents/$agent->id", ['status' => 'suspended'])->assertSessionHasNoErrors();
        Http::assertSentCount(1);
    }

    public function test_receipt_is_sent_by_the_phone_or_by_us_but_never_both(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $this->onfon();
        $shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $shop->forceFill(['selling_on' => true, 'tokens' => 10])->save();
        $device = (new Device(['name' => 'One']))->forceFill(['agent_id' => $shop->id, 'token_hash' => hash('sha256', 'token')]);
        $device->save();
        $sell = function (string $code) use ($shop, $device) {
            $at = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');
            app(OrderService::class)->receive($shop, 'MPESA', "$code Confirmed. on $at Ksh20.00 received from JANE 0712345678. New Utility balance is Ksh1.00.");
            $order = app(OrderService::class)->claim($device);

            return $this->postJson("/api/device/orders/$order->id/result", ['attempt' => $order->attempt, 'result' => 'delivered'], ['Authorization' => 'Bearer token'])->assertOk();
        };

        Setting::updateOrCreate(['name' => 'receipts_by'], ['value' => 'phone']);
        $this->assertSame('254712345678', $sell('RECEIPT001')->json('receipt_sms.to'));
        $this->assertSame(['notice'], SmsLog::pluck('kind')->all()); // the 9 tokens left warning
        Setting::updateOrCreate(['name' => 'receipts_by'], ['value' => 'platform']);
        $this->assertNull($sell('RECEIPT002')->json('receipt_sms'));
        $this->assertCount(2, $this->sentTexts());
        $this->assertSame('254712345678', $this->sentTexts()[1]['to']);
        $this->assertStringContainsString('RECEIPT002', $this->sentTexts()[1]['text']);
    }

    public function test_live_site_never_shows_codes_and_explains_a_failed_sms(): void
    {
        $this->live();
        $form = ['_token' => 't', 'name' => 'T', 'shop_name' => 'Duka', 'town' => 'Thika', 'phone' => '0712345678', 'password' => 'password-123', 'password_confirmation' => 'password-123'];
        $this->post('/register', $form)->assertSessionHasErrors(['phone' => 'We could not send your code just now. Please try again in a few minutes.'])->assertSessionMissing('dev_code');

        $this->connected();
        $this->onfon();
        $this->post('/register', $form)->assertRedirect('/register/code')->assertSessionMissing('dev_code');
    }

    public function test_password_reset_looks_the_same_with_or_without_an_account_when_sms_fails(): void
    {
        User::factory()->create(['phone' => '254712345678', 'name' => 'T']);
        $this->connected();
        $this->onfon(fn () => Http::response('', 500));
        $this->live();
        foreach (['0712345678', '0712345679'] as $phone) {
            $this->post('/password', ['_token' => 't', 'phone' => $phone])->assertRedirect('/password/new')->assertSessionHasNoErrors();
        }
        $this->assertSame(['254712345678'], array_values(array_unique(array_column($this->sentTexts(), 'to'))), 'Only the number with an account is ever tried.');
    }

    public function test_one_connection_cannot_request_codes_for_endless_numbers(): void
    {
        RateLimiter::increment('otp-from:127.0.0.1', 3600, 190);
        for ($i = 10; $i < 20; $i++) {
            $this->post('/password', ['phone' => "07110000$i"])->assertSessionHasNoErrors();
        }
        $this->post('/password', ['phone' => '0711000099'])->assertSessionHasErrors('phone');
    }

    public function test_https_is_remembered_only_on_the_live_site(): void
    {
        $this->get('https://localhost/')->assertHeaderMissing('Strict-Transport-Security');
        $this->live();
        $this->get('https://localhost/')->assertHeader('Strict-Transport-Security');
        $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_backup_is_complete_and_old_ones_are_removed(): void
    {
        $this->seed(DatabaseSeeder::class);
        User::factory()->create(['name' => "O'Brien \\ \"Q\"\n家", 'phone' => '254712345678']);
        $folder = storage_path('framework/testing/backups');
        File::deleteDirectory($folder);
        File::ensureDirectoryExists($folder);
        foreach (range(1, 16) as $day) {
            touch("$folder/bingwa-pap-2020-01-".str_pad((string) $day, 2, '0', STR_PAD_LEFT).'-000000.sql.gz');
        }
        $file = (new BackupService($folder))->run();
        $sql = gzdecode(file_get_contents($file));
        $this->assertStringEndsWith("-- complete\n", $sql);
        $this->assertStringContainsString("O\\'Brien \\\\ \\\"Q\\\"\\n家", $sql);
        $this->assertStringContainsString('CREATE TABLE `token_entries`', $sql);
        $this->assertStringNotContainsString('INSERT INTO `sessions`', $sql);
        $this->assertCount(14, glob("$folder/*"));
        $this->assertFileExists($file);
        File::deleteDirectory($folder);
    }

    public function test_check_command_refuses_a_practice_setup(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->artisan('bingwa:check')->expectsOutputToContain('Practice accounts')->expectsOutputToContain('APP_ENV=production')->assertFailed();
    }
}
