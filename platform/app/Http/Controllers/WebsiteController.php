<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\TokenService;
use App\Support\Contact;
use App\Support\Phone;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/** The public pages, and the settings they show. */
class WebsiteController extends Controller
{
    private const NUMBERS = ['support_whatsapp', 'support_phone'];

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

    public function show()
    {
        return view('admin.website', ['numbers' => collect(self::NUMBERS)->mapWithKeys(fn ($name) => [$name => Setting::read($name)])]);
    }

    public function save(Request $request)
    {
        $data = $request->validate(array_fill_keys(self::NUMBERS, ['nullable', 'string', 'max:20']));
        foreach ($data as $name => $typed) {
            $data[$name] = $typed === null ? null : Phone::normalize($typed);
            if ($typed !== null && ! $data[$name]) {
                throw ValidationException::withMessages([$name => 'Enter a Kenyan mobile number, such as 0712 345 678.']);
            }
        }
        foreach ($data as $name => $value) {
            Setting::updateOrCreate(['name' => $name], ['value' => $value]);
        }
        AuditLog::record('website.contacts', null, array_map(fn ($value) => $value ?? 'none', $data));

        return back()->with('status', 'Saved. The website shows it now.');
    }

    /** What a visitor is told about the price of using the site. */
    private static function facts(): array
    {
        return ['each' => TokenService::perOrder(), 'gift' => max(0, (int) Setting::read('welcome_tokens'))];
    }
}
