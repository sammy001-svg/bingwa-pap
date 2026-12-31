<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\MpesaAccount;
use App\Models\Setting;
use App\Services\MpesaPush;
use App\Services\ShopCheckout;
use App\Support\EnvFile;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Where M-Pesa keys are entered: ours by the admin, and each shop's own by its agent. A saved key is never shown again. */
class MpesaController extends Controller
{
    private const SECRETS = ['consumer_key', 'consumer_secret', 'passkey'];

    private const WORDS = [
        '*.regex' => 'That key is too short or has characters that do not belong. Copy it again.',
        'shortcode.digits_between' => 'Enter 5 to 8 digits.',
        'till.digits_between' => 'Enter 5 to 8 digits.',
        'till.required' => 'Enter the Till number that customers see.',
        'shortcode.required' => 'Enter the number from your Daraja app.',
        'consumer_key.required' => 'Enter the consumer key and the consumer secret together.',
        'consumer_secret.required' => 'Enter the consumer key and the consumer secret together.',
        'passkey.required' => 'Enter the passkey.',
    ];

    public function __construct(private MpesaPush $mpesa) {}

    public function admin()
    {
        return view('admin.mpesa', [
            'set' => config('services.mpesa'),
            'ready' => $this->mpesa->ready(),
            'reachable' => MpesaPush::reachable(),
            'problem' => $this->mpesa->lastProblem(),
            'test' => $this->mpesa->tried(),
            'shops' => MpesaAccount::with('agent')->latest('updated_at')->get()->map(fn ($a) => [
                'account' => $a,
                'fits' => $a->fits($a->agent),
                'prompts' => $this->mpesa->for($a->agent)->ready(),
                'problem' => $this->mpesa->for($a->agent)->lastProblem(),
            ]),
        ]);
    }

    public function saveAdmin(Request $request)
    {
        $set = config('services.mpesa');
        $data = $request->validate([
            'env' => ['required', 'in:live,sandbox'],
            'type' => ['required', 'in:paybill,till'],
            'shortcode' => ['required', 'digits_between:5,8'],
            'till' => ['nullable', 'required_if:type,till', 'digits_between:5,8'],
        ], self::WORDS + ['till.required_if' => self::WORDS['till.required']]);
        // Keys belong to one app and one number. A new number, or going live, always needs all three again.
        $same = $this->mpesa->ready() && $set['live'] === ($data['env'] === 'live') && $set['type'] === $data['type'] && $set['shortcode'] === $data['shortcode']
            && ($data['type'] === 'paybill' || $set['till'] === $data['till']);
        $keys = $this->keys($request, $same, true);

        $problem = $this->mpesa->connect([
            'live' => $data['env'] === 'live', 'type' => $data['type'], 'shortcode' => $data['shortcode'], 'till' => $data['type'] === 'till' ? $data['till'] : null,
            'key' => $keys['consumer_key'] ?? $set['key'], 'secret' => $keys['consumer_secret'] ?? $set['secret'], 'passkey' => $keys['passkey'] ?? $set['passkey'],
        ]);
        if ($problem) {
            return back()->withErrors(['consumer_key' => "$problem Nothing was changed."])->withInput($request->except(self::SECRETS));
        }
        // The number for paying by hand is normally the same one.
        if (! Setting::read('company_pay_number')) {
            Setting::updateOrCreate(['name' => 'company_pay_type'], ['value' => $data['type']]);
            Setting::updateOrCreate(['name' => 'company_pay_number'], ['value' => $data['type'] === 'till' ? $data['till'] : $data['shortcode']]);
        }
        AuditLog::record('mpesa.keys', null, ['keys' => $data['env'], 'number' => $data['type'] === 'till' ? $data['till'] : $data['shortcode'], 'new keys' => $keys ? 'yes' : 'no']);

        return back()->with('status', 'Safaricom accepted the consumer key and secret, and everything is saved. Now send a KES 1 test to prove the passkey.');
    }

    public function removeAdmin()
    {
        $this->mpesa->forget();
        EnvFile::save(['MPESA_CONSUMER_KEY' => '', 'MPESA_CONSUMER_SECRET' => '', 'MPESA_PASSKEY' => '']);
        AuditLog::record('mpesa.removed');

        return back()->with('status', 'The keys are removed. Agents pay for tokens by hand until you add new ones.');
    }

    public function testAdmin(Request $request)
    {
        abort_unless($this->mpesa->ready(), 404);

        return $this->tryOut($request, $this->mpesa);
    }

    public function triedAdmin()
    {
        return $this->answer($this->mpesa);
    }

    public function shop(Request $request, ShopCheckout $checkout)
    {
        $agent = $this->agent($request);
        $mpesa = $this->mpesa->for($agent);

        return view('agent.mpesa', [
            'agent' => $agent,
            'account' => $agent->mpesa,
            'fits' => (bool) $agent->mpesa?->fits($agent),
            'readable' => (bool) $agent->mpesa?->keys(),
            'ready' => $mpesa->ready(),
            'practice' => $mpesa->practice(),
            'open' => $checkout->open($agent),
            'reachable' => MpesaPush::reachable(),
            'problem' => $mpesa->lastProblem(),
            'test' => $mpesa->tried(),
            'recent' => $agent->checkouts()->with('bundle', 'order')->latest('id')->limit(8)->get(),
        ]);
    }

    public function saveShop(Request $request)
    {
        $agent = $this->agent($request);
        if (! $agent->pay_number) {
            return back()->withErrors(['consumer_key' => 'Save your Paybill or Till number under Shop settings first.']);
        }
        $till = $agent->pay_type === 'till';
        $shortcode = $till ? $request->validate(['shortcode' => ['required', 'digits_between:5,8']], self::WORDS)['shortcode'] : $agent->pay_number;
        $old = $agent->mpesa?->fits($agent) && $agent->mpesa->shortcode === $shortcode ? $agent->mpesa->keys() : null;
        $keys = $this->keys($request, (bool) $old, false);

        $new = ['consumer_key' => $keys['consumer_key'] ?? $old['key'], 'consumer_secret' => $keys['consumer_secret'] ?? $old['secret'], 'passkey' => $keys['passkey'] ?? $old['passkey'] ?? null];
        $mpesa = $this->mpesa->for($agent, ['key' => $new['consumer_key'], 'secret' => $new['consumer_secret']]);
        if ($problem = $mpesa->login()) {
            $mpesa->forget();

            return back()->withErrors(['consumer_key' => "$problem Nothing was changed."])->withInput($request->except(self::SECRETS));
        }
        // Replaced, not updated: an update has to open the old keys first, and those may be unreadable.
        DB::transaction(function () use ($agent, $shortcode, $new) {
            Agent::whereKey($agent->id)->lockForUpdate()->first();
            $agent->mpesa()->delete();
            MpesaAccount::create(['agent_id' => $agent->id, 'pay_type' => $agent->pay_type, 'pay_number' => $agent->pay_number, 'shortcode' => $shortcode] + $new);
        });
        $mpesa->forget();
        AuditLog::record('shop.mpesa', $agent, ['number' => $agent->pay_number, 'prompts' => $new['passkey'] ? 'yes' : 'no', 'new keys' => $keys ? 'yes' : 'no']);

        return back()->with('status', $new['passkey']
            ? 'Safaricom accepted your consumer key and secret, and they are saved. Now send a KES 1 test to prove the passkey.'
            : 'Safaricom accepted your consumer key and secret, and they are saved. Add the passkey later to let customers buy on your page.');
    }

    public function removeShop(Request $request)
    {
        $agent = $this->agent($request);
        $this->mpesa->for($agent)->forget();
        $agent->mpesa()->delete();
        AuditLog::record('shop.mpesa_removed', $agent);

        return back()->with('status', 'Your keys are deleted. Customers can still pay you by hand.');
    }

    public function testShop(Request $request)
    {
        $mpesa = $this->mpesa->for($this->agent($request));
        abort_unless($mpesa->ready(), 404);

        return $this->tryOut($request, $mpesa);
    }

    public function triedShop(Request $request)
    {
        return $this->answer($this->mpesa->for($this->agent($request)));
    }

    /** Safaricom's message about a KES 1 test. We ask for the result ourselves, so it is only thanked. */
    public function thanks()
    {
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    private function agent(Request $request): Agent
    {
        return $request->user()->agent()->firstOrFail();
    }

    /** The keys that were typed. An empty field keeps the saved key, but only while there is one. @return array<string, string> */
    private function keys(Request $request, bool $saved, bool $passkey): array
    {
        $pair = ! $saved || $request->filled('consumer_key') || $request->filled('consumer_secret') ? 'required' : 'nullable';
        $rule = ['string', 'regex:'.MpesaPush::KEY];
        $request->merge(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $request->only(self::SECRETS)));

        return array_filter($request->validate([
            'consumer_key' => [$pair, ...$rule],
            'consumer_secret' => [$pair, ...$rule],
            'passkey' => [! $saved && $passkey ? 'required' : 'nullable', ...$rule],
        ], self::WORDS));
    }

    private function tryOut(Request $request, MpesaPush $mpesa)
    {
        if (! $phone = Phone::normalize($request->string('test_phone')->value())) {
            return back()->withErrors(['test_phone' => Phone::problem($request->string('test_phone')->value())])->withInput();
        }
        $problem = $mpesa->tryOut($phone);

        return $problem ? back()->withErrors(['test_phone' => $problem])->withInput() : back();
    }

    private function answer(MpesaPush $mpesa)
    {
        $test = $mpesa->tried(true);

        return response()->json(['status' => ($test['state'] ?? null) === 'waiting' ? 'pending' : 'done'])->header('Cache-Control', 'no-store');
    }
}
