<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Setting;
use App\Models\User;
use App\Support\Qr;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebsiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_home_page_has_the_whole_menu_and_every_part_it_points_to(): void
    {
        $page = $this->get('/')->assertOk()
            ->assertSeeInOrder(['How it works', 'Features', 'Questions', 'Become an agent', 'Agent login', 'Download'])
            ->assertSee('Do I need to be a Bingwa Sokoni agent?')->assertSee(route('guide'))->getContent();

        foreach (['how', 'features', 'download', 'faq'] as $part) {
            $this->assertStringContainsString('href="'.route('home')."#$part\"", $page);
            $this->assertSame(1, substr_count($page, "id=\"$part\""));
        }
    }

    public function test_token_facts_follow_the_real_settings(): void
    {
        $this->get('/')->assertSee('uses 1 token,')->assertSee('starts with 20 free tokens');

        Setting::updateOrCreate(['name' => 'tokens_per_order'], ['value' => '3']);
        Setting::updateOrCreate(['name' => 'welcome_tokens'], ['value' => '0']);
        $this->get('/')->assertSee('uses 3 tokens,')->assertDontSee('starts with');
    }

    public function test_our_numbers_show_only_after_an_admin_saves_them_and_never_on_a_shop_page(): void
    {
        $this->get('/')->assertDontSee('wa.me')->assertDontSee('Talk to us');

        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->post('/control/website', ['support_whatsapp' => '12345', 'support_phone' => ''])->assertSessionHasErrors('support_whatsapp');
        $this->assertNull(Setting::read('support_whatsapp'));
        $this->post('/control/website', ['support_whatsapp' => '0700 555 199', 'support_phone' => '0700555198'])->assertSessionHasNoErrors();
        $this->get('/control/website')->assertOk()->assertSee('0700 555 199');
        $this->post('/logout');

        $this->get('/')->assertSee('https://wa.me/254700555199', false)->assertSee('tel:+254700555198', false);
        $this->get('/login')->assertSee('Need help setting up?');

        $shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        $this->get("/shop/$shop->id")->assertOk()->assertDontSee('wa.me/254700555199')->assertDontSee('0700 555 198');

        $this->actingAs(User::where('role', 'admin')->firstOrFail())->post('/control/website', ['support_whatsapp' => '', 'support_phone' => '']);
        $this->post('/logout');
        $this->get('/')->assertDontSee('wa.me');
    }

    public function test_only_an_admin_changes_the_website(): void
    {
        $this->get('/control/website')->assertRedirect('/login');
        $this->actingAs(Agent::firstOrFail()->user)->post('/control/website', ['support_phone' => '0700555198'])->assertForbidden();
        $this->assertNull(Setting::read('support_phone'));
    }

    public function test_guide_is_a_real_pdf_that_follows_the_settings(): void
    {
        $first = $this->get('/guide')->assertOk()->assertHeader('Content-Type', 'application/pdf')->baseResponse->getFile();
        $this->assertStringStartsWith('%PDF-', $first->getContent());
        $path = $first->getPathname();
        $this->assertSame($path, $this->get('/guide')->baseResponse->getFile()->getPathname());

        Setting::updateOrCreate(['name' => 'support_phone'], ['value' => '254700555198']);
        $second = $this->get('/guide')->assertOk()->baseResponse->getFile()->getPathname();
        $this->assertNotSame($path, $second);
        $this->assertFileDoesNotExist($path);
        unlink($second);
    }

    public function test_qr_code_is_square_with_the_three_corner_marks(): void
    {
        $svg = Qr::svg('https://example.test/app', 'Say <this>');
        $this->assertStringContainsString('aria-label="Say &lt;this&gt;"', $svg);
        preg_match('/viewBox="0 0 (\d+) \1"/', $svg, $m);
        $far = $m[1] - 11;
        foreach (['M4 4h7', "M$far 4h7", "M4 {$far}h7"] as $corner) {
            $this->assertStringContainsString($corner, $svg);
        }
    }
}
