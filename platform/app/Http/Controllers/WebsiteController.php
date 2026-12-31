<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\TokenPackage;
use App\Services\TokenService;
use App\Support\Contact;
use App\Support\Phone;
use App\Support\Seo;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The public pages, and the settings they show. */
class WebsiteController extends Controller
{
    private const NUMBERS = ['support_whatsapp', 'support_phone'];

    private const CODES = ['google_code', 'bing_code'];

    public function home()
    {
        return view('home', self::facts());
    }

    /** The how-it-works guide. It holds this site's own address and numbers, so it is made here and kept until they change. */
    public function guide()
    {
        $facts = self::facts() + ['site' => preg_replace('#^https?://#', '', url('/')), 'call' => Contact::call()];
        $folder = storage_path('framework/cache/guide');
        $file = "$folder/".hash('sha256', json_encode([$facts, url('/'), filemtime(resource_path('views/guide.blade.php'))])).'.pdf';

        if (! is_file($file)) {
            File::ensureDirectoryExists($folder);
            $pdf = new Dompdf(['isRemoteEnabled' => false, 'chroot' => resource_path('fonts'), 'fontDir' => $folder, 'fontCache' => $folder, 'tempDir' => $folder, 'defaultFont' => 'Figtree']);
            $pdf->setPaper('A4');
            $pdf->loadHtml(view('guide', $facts)->render());
            $pdf->render();
            File::delete(File::glob("$folder/*.pdf"));
            // Moved into place whole, so that nobody can download half a guide.
            File::put("$file.new", $pdf->output());
            File::move("$file.new", $file);
        }

        return response()->file($file, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="Bingwa-Pap-guide.pdf"']);
    }

    /** Every public page, for search engines. */
    public function sitemap()
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach (self::pages() as [$path, $changed]) {
            $xml .= "\n<url><loc>".e(Seo::link($path)).'</loc>'.($changed ? '<lastmod>'.$changed->toDateString().'</lastmod>' : '').'</url>';
        }

        return response("$xml\n</urlset>\n", 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    public function show()
    {
        return view('admin.website', [
            'numbers' => collect(self::NUMBERS)->mapWithKeys(fn ($name) => [$name => Setting::read($name)]),
            'codes' => collect(self::CODES)->mapWithKeys(fn ($name) => [$name => Setting::read($name)]),
            'seo' => Seo::home(),
            'pages' => count(self::pages()),
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate(array_fill_keys(self::NUMBERS, ['nullable', 'string', 'max:40']));
        foreach ($data as $name => $typed) {
            $data[$name] = $typed === null ? null : Phone::normalize($typed);
            if ($typed !== null && ! $data[$name]) {
                throw ValidationException::withMessages([$name => Phone::problem($typed)]);
            }
        }
        foreach ($data as $name => $value) {
            Setting::updateOrCreate(['name' => $name], ['value' => $value]);
        }
        AuditLog::record('website.contacts', null, array_map(fn ($value) => $value ?? 'none', $data));

        return back()->with('status', 'Saved. The website shows it now.');
    }

    /** The words for Google and link previews, and the codes that prove to Google and Bing whose site this is. */
    public function search(Request $request)
    {
        $data = $request->validate([
            'seo_title' => ['nullable', 'string', 'max:'.Seo::TITLE_MAX],
            'seo_about' => ['nullable', 'string', 'max:'.Seo::ABOUT_MAX],
            ...array_fill_keys(self::CODES, ['nullable', 'string', 'max:300']),
        ], [], ['seo_title' => 'title', 'seo_about' => 'description', 'google_code' => 'Google code', 'bing_code' => 'Bing code']);
        // Our own words are not saved, so that better ones can still reach the site with an update.
        $ours = Seo::words();
        foreach (['seo_title', 'seo_about'] as $name) {
            $typed = $data[$name] ?? null;
            $data[$name] = $typed === null || ($typed = Str::squish($typed)) === $ours[$name] ? null : $typed;
        }
        foreach (self::CODES as $name) {
            $typed = $data[$name] ?? null;
            $data[$name] = $typed === null ? null : Seo::code($typed);
            if ($typed !== null && ! $data[$name]) {
                throw ValidationException::withMessages([$name => 'That is not a code we know. Copy the whole tag again, from <meta to the end.']);
            }
        }
        foreach ($data as $name => $value) {
            Setting::updateOrCreate(['name' => $name], ['value' => $value]);
        }
        AuditLog::record('website.search', null, ['title' => $data['seo_title'] ?? 'ours', 'description' => $data['seo_about'] ? 'changed' : 'ours', 'google' => $data['google_code'] ? 'yes' : 'no', 'bing' => $data['bing_code'] ? 'yes' : 'no']);

        return back()->with('status', 'Saved. Google shows the new words after its next visit.');
    }

    /** @return list<array{0: string, 1: ?Carbon}> each public page, and when its words last changed if we know that */
    private static function pages(): array
    {
        // Saving prices makes new offers, so the newest offer tells when a shop's page changed.
        $shops = Agent::findable()->whereHas('offers.bundle', fn ($bundle) => $bundle->where('is_active', true))->withMax('offers', 'created_at')->orderBy('id')->limit(40000)->get();

        return [
            ['/', null],
            [route('app', absolute: false), null],
            [route('register', ['type' => 'agent'], false), null],
            [route('login', absolute: false), null],
            [route('guide', absolute: false), null],
            ...$shops->map(fn (Agent $shop) => [$shop->posterUrl(false), Carbon::parse($shop->offers_max_created_at)->timezone('Africa/Nairobi')])->all(),
        ];
    }

    /** What a visitor is told about the price of using the site. */
    private static function facts(): array
    {
        return ['each' => TokenService::perOrder(), 'gift' => max(0, (int) Setting::read('welcome_tokens')), 'plans' => TokenPackage::where('is_active', true)->whereNotNull('days')->exists()];
    }
}
