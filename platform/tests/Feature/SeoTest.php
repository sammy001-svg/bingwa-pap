<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\Seo;
use Database\Seeders\DatabaseSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** What Google and link previews see. */
class SeoTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC = ['/', '/app', '/login', '/register'];

    private Agent $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['app.url' => 'https://bingwapap.co.ke']);
        $this->shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
    }

    /** @return array<string, string> the title and every named tag of a page, and "h1" with how many it has */
    private function tags(string $url): array
    {
        $page = new DOMDocument;
        @$page->loadHTML('<?xml encoding="utf-8"?>'.$this->get($url)->assertOk()->getContent());
        $find = new DOMXPath($page);
        $head = ['title' => $find->evaluate('string(/html/head/title)'), 'canonical' => $find->evaluate('string(/html/head/link[@rel="canonical"]/@href)'), 'h1' => (string) $find->evaluate('count(//h1)'), 'facts' => $find->evaluate('string(//script[@type="application/ld+json"])')];
        foreach ($find->query('/html/head/meta[@content]') as $tag) {
            $name = $tag->getAttribute('name') ?: $tag->getAttribute('property');
            $this->assertArrayNotHasKey($name, $head, "$url has $name twice.");
            $head[$name] = $tag->getAttribute('content');
        }

        return $head;
    }

    public function test_every_public_page_has_its_own_words_one_address_and_a_picture(): void
    {
        $seen = [];
        foreach ([...self::PUBLIC, $this->shop->posterUrl(false)] as $url) {
            $head = $this->tags($url);
            $this->assertLessThanOrEqual(75, mb_strlen($head['title']), $head['title']);
            $this->assertGreaterThan(70, mb_strlen($head['description']), $head['description']);
            $this->assertLessThanOrEqual(Seo::ABOUT_MAX, mb_strlen($head['description']), $head['description']);
            $this->assertSame(["https://bingwapap.co.ke$url", "https://bingwapap.co.ke$url", '1'], [$head['canonical'], $head['og:url'], $head['h1']], $url);
            $this->assertStringStartsWith('index', $head['robots']);
            $this->assertSame([$head['description'], 'summary_large_image'], [$head['og:description'], $head['twitter:card']]);
            $this->assertStringStartsWith($head['og:title'], $head['title']);

            $file = public_path(parse_url($head['og:image'], PHP_URL_PATH));
            $this->assertStringStartsWith('https://bingwapap.co.ke/img/', $head['og:image']);
            $this->assertSame([1200, 630, 'image/png'], [...array_slice(getimagesize($file), 0, 2), getimagesize($file)['mime']]);
            $this->assertLessThan(300 * 1024, filesize($file), 'WhatsApp leaves out big pictures.');
            $seen[] = [$head['title'], $head['description']];
        }
        $this->assertCount(count($seen), array_unique(array_column($seen, 0)));
        $this->assertCount(count($seen), array_unique(array_column($seen, 1)));
        foreach (['favicon.ico', 'favicon.svg', 'apple-touch-icon.png', 'img/icon-512.png'] as $icon) {
            $this->assertFileExists(public_path($icon));
        }
    }

    public function test_the_address_is_the_same_however_a_visitor_came(): void
    {
        foreach (['https://www.bingwapap.co.ke/?utm_source=x', 'http://other.test/'] as $url) {
            $this->assertSame('https://bingwapap.co.ke/', $this->tags($url)['canonical']);
        }
        // The address of this page until January 2027. Google and shared links still use it.
        $this->assertSame('https://bingwapap.co.ke/register', $this->tags('/register?type=agent')['canonical']);
        $this->assertSame('https://bingwapap.co.ke'.$this->shop->posterUrl(false), $this->tags("/shop/{$this->shop->id}/an-old-name?bundle=1")['canonical']);
    }

    public function test_private_pages_stay_out_of_google(): void
    {
        $head = $this->tags('/password');
        $this->assertSame(['noindex', ''], [$head['robots'], $head['canonical']]);
        $this->actingAs($this->shop->user);
        $this->assertSame('noindex', $this->tags('/agent')['robots']);
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->assertSame('noindex', $this->tags('/control')['robots']);
    }

    public function test_facts_for_google_are_what_the_page_says(): void
    {
        $home = json_decode($this->tags('/')['facts'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('https://schema.org', $home['@context']);
        $this->assertSame(['Organization', 'WebSite', 'FAQPage'], array_column($home['@graph'], '@type'));
        $page = $this->get('/');
        foreach ($home['@graph'][2]['mainEntity'] as $question) {
            $page->assertSee($question['name'])->assertSee($question['acceptedAnswer']['text']);
        }
        $this->assertArrayNotHasKey('contactPoint', $home['@graph'][0]);
        Setting::updateOrCreate(['name' => 'support_phone'], ['value' => '254700555198']);
        $this->assertSame('+254700555198', json_decode($this->tags('/')['facts'], true)['@graph'][0]['contactPoint']['telephone']);

        $app = json_decode($this->tags('/app')['facts'], true);
        $this->assertSame(['MobileApplication', 'Pap Seller'], [$app['@type'], $app['name']]);
    }

    public function test_a_shop_speaks_to_its_own_customers(): void
    {
        $head = $this->tags($this->shop->posterUrl(false));
        $this->assertStringContainsString('Amani Airtime', $head['title']);
        $this->assertStringContainsString($this->shop->town, $head['description']);
        $this->assertStringContainsString($this->shop->pay_number, $head['description']);
        $this->assertStringContainsString('/share-shop.png', $head['og:image']);
        $this->assertStringNotContainsString('agent', strtolower($head['title'].$head['description']));
        $facts = json_decode($head['facts'], true);
        $offers = $this->shop->onSale();
        $this->assertSame(['Store', 'Amani Airtime', $offers->count()], [$facts['@type'], $facts['name'], count($facts['makesOffer'])]);
        $this->assertEquals($offers->first()->price_cents / 100, $facts['makesOffer'][0]['price']);

        // A shop chooses its own name, so it must never become part of the page's code.
        $this->shop->update(['shop_name' => 'A"><script>x</script></script> & Sons']);
        $head = $this->tags($this->shop->posterUrl(false));
        $this->assertSame('A"><script>x</script></script> & Sons', json_decode($head['facts'], true)['name']);
        $this->assertStringStartsWith('A"><script>x', $head['og:title']);
        $this->get($this->shop->posterUrl(false))->assertDontSee('<script>x', false);
    }

    public function test_the_sitemap_lists_every_public_page_and_no_closed_shop(): void
    {
        $list = function () {
            $xml = simplexml_load_string($this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent());

            return array_map(fn ($url) => (string) $url->loc, iterator_to_array($xml->url, false));
        };
        $pages = $list();
        $this->assertContains('https://bingwapap.co.ke'.$this->shop->posterUrl(false), $pages);
        foreach ($pages as $url) {
            $path = substr($url, strlen('https://bingwapap.co.ke'));
            $path === '/guide' || $this->assertSame($url, $this->tags($path)['canonical']);
        }
        $this->assertSame(Agent::where('status', 'approved')->has('offers')->count(), count(array_filter($pages, fn ($url) => str_contains($url, '/shop/'))));

        $this->shop->offers()->delete();
        $this->assertNotContains('https://bingwapap.co.ke'.$this->shop->posterUrl(false), $list());
        $this->assertStringContainsString('Sitemap: https://bingwapap.co.ke/sitemap.xml', file_get_contents(public_path('robots.txt')));
    }

    public function test_the_admin_changes_the_words_and_proves_whose_site_it_is(): void
    {
        $form = ['seo_title' => 'Sell bundles', 'seo_about' => "Short  words\nof our own", 'google_code' => '<meta name="google-site-verification" content="abc_DEF-1234567890" />', 'bing_code' => 'ABCDEF1234567890'];
        $this->actingAs(User::where('role', 'finance')->firstOrFail())->post('/control/website/search', $form)->assertForbidden();
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $this->get('/control/website')->assertOk()->assertSee('Sell Bingwa Sokoni bundles automatically | Bingwa Pap')->assertSee('https://bingwapap.co.ke/sitemap.xml');
        $this->post('/control/website/search', $form)->assertSessionHasNoErrors();
        $head = $this->tags('/');
        $this->assertSame(['Sell bundles | Bingwa Pap', 'Short words of our own', 'abc_DEF-1234567890', 'ABCDEF1234567890'], [$head['title'], $head['description'], $head['google-site-verification'], $head['msvalidate.01']]);
        $this->assertArrayNotHasKey('google-site-verification', $this->tags('/app'));

        foreach ([['google_code' => 'x"><script>'], ['bing_code' => 'short'], ['seo_title' => str_repeat('a', 61)], ['seo_about' => str_repeat('a', 161)]] as $wrong) {
            $this->post('/control/website/search', $wrong + $form)->assertSessionHasErrors(array_key_first($wrong));
        }
        // Empty, or our own words sent back unchanged: ours count again.
        $this->post('/control/website/search', ['seo_title' => '', 'seo_about' => Seo::words()['seo_about']])->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], [Setting::read('seo_title'), Setting::read('seo_about'), Setting::read('google_code')]);
        $this->assertSame('Sell Bingwa Sokoni bundles automatically | Bingwa Pap', $this->tags('/')['title']);
        $this->assertSame(2, AuditLog::where('action', 'website.search')->count());
    }

    public function test_a_new_upload_drops_the_saved_copies_of_the_old_one(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bingwa-update-'.bin2hex(random_bytes(4));
        mkdir("$root/bootstrap/cache", recursive: true);
        mkdir("$root/storage/framework/views", recursive: true);
        copy(base_path('bootstrap/preflight.php'), "$root/bootstrap/preflight.php");
        $visit = fn () => (new Process([PHP_BINARY, '-r', 'require $argv[1];', "$root/bootstrap/preflight.php"]))->mustRun();
        $saved = fn () => array_map('basename', glob("$root/bootstrap/cache/*.php"));
        $put = function () use ($root) {
            file_put_contents("$root/bootstrap/cache/config.php", '<?php');
            file_put_contents("$root/bootstrap/cache/routes-v7.php", '<?php');
        };

        file_put_contents("$root/.env", 'APP_NAME=x');
        file_put_contents("$root/bootstrap/version.txt", 'one');
        file_put_contents("$root/storage/framework/views/page.php", 'old page');
        $put();
        $visit();
        $this->assertSame([], $saved());
        $this->assertFileDoesNotExist("$root/storage/framework/views/page.php");
        $put();
        $visit();
        $this->assertSame(['config.php', 'routes-v7.php'], $saved(), 'Only the first visit after an update clears them.');

        // With no settings file, the saved copy is what keeps the installer closed.
        unlink("$root/.env");
        file_put_contents("$root/bootstrap/version.txt", 'two');
        $visit();
        $this->assertSame(['config.php', 'routes-v7.php'], $saved());

        array_map('unlink', [...glob("$root/bootstrap/cache/*"), ...glob("$root/bootstrap/*.*")]);
        foreach (['bootstrap/cache', 'bootstrap', 'storage/framework/views', 'storage/framework', 'storage', ''] as $folder) {
            rmdir("$root/$folder");
        }
    }
}
