<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Setting;
use App\Services\Notices;
use App\Services\OrderService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Everything the Pap Seller app calls. */
class DeviceController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function pair(Request $request)
    {
        $code = strtoupper(str_replace([' ', '-'], '', $request->validate(['code' => ['required', 'string', 'max:20']])['code']));

        $paired = DB::transaction(function () use ($code) {
            $device = Device::where('pair_hash', hash('sha256', $code))->where('pair_expires_at', '>', now())->whereNull('revoked_at')->lockForUpdate()->first();
            if (! $device) {
                return null;
            }
            $token = Str::random(60);
            $device->forceFill(['token_hash' => hash('sha256', $token), 'pair_hash' => null, 'pair_expires_at' => null, 'last_seen_at' => now(), 'ready_at' => now(), 'stopped_at' => null, 'trouble' => null])->save();

            return ['token' => $token, 'device' => $device->name, 'shop' => $device->agent->shop_name];
        });

        return $paired ? response()->json($paired) : response()->json(['message' => 'That code is wrong or has expired.'], 422);
    }

    public function message(Request $request)
    {
        $data = $request->validate(['sender' => ['required', 'string', 'max:30'], 'text' => ['required', 'string', 'max:1000']]);
        $device = $request->attributes->get('device');
        $result = $this->orders->receive($device->agent, $data['sender'], $data['text'], $device);

        return response()->json(['outcome' => $result['outcome'], 'status' => $result['order']?->status->value]);
    }

    /** Most of these questions never come this far; see bootstrap/phones.php, which must say the same as this. */
    public function next(Request $request)
    {
        $device = $request->attributes->get('device');
        $device->forceFill(['ready_at' => now(), 'stopped_at' => null, 'trouble' => null])->save();
        $order = $this->orders->claim($device);

        $agent = $device->agent->fresh();
        require_once base_path('bootstrap/phones.php');
        $facts = $order ? null : bingwa_phone_facts(DB::connection()->getPdo(), (string) $request->bearerToken(), now()->timestamp);

        return response()->json([
            'selling' => $agent->canSell(),
            'notice' => $agent->canSell() && ! $agent->hasTokens() ? ($agent->tokens < 1 ? 'No' : 'Not enough').' tokens left. Orders are waiting. Buy tokens in the portal.' : null,
            'order' => $order ? [
                'id' => $order->id,
                'attempt' => $order->attempt,
                // False means the phone was already given this one: it must report it, never dial again.
                'dial' => $order->wasChanged('attempt'),
                'recipient' => $order->recipient,
                'bundle' => $order->bundle->title(),
                'ussd_code' => $order->bundle->ussd_code,
                'menu_steps' => $order->bundle->menu_steps,
            ] : null,
            // Seconds until the phone should ask again. The first version of the app has its own rhythm and ignores this.
            'wait' => $facts ? bingwa_phone_wait($facts, now()->timestamp, bingwa_phones_online()) : null,
            'app' => bingwa_phone_app(),
        ]);
    }

    /** What the phone says about itself while it is not asking for orders. "Stopped" was done by hand, so it is not a problem. */
    public function state(Request $request)
    {
        $state = $request->validate(['state' => ['required', Rule::in(['stopped', ...array_keys(Device::TROUBLES)])]])['state'];
        $request->attributes->get('device')->forceFill($state === 'stopped' ? ['stopped_at' => now(), 'trouble' => null] : ['stopped_at' => null, 'trouble' => $state])->save();

        return response()->json(['ok' => true]);
    }

    public function result(Request $request, int $order, Notices $notices)
    {
        $data = $request->validate(['attempt' => ['required', 'integer', 'min:1'], 'result' => ['required', 'in:delivered,busy,failed,unknown'], 'reason' => ['nullable', 'string', 'max:200']]);
        $done = $this->orders->report($request->attributes->get('device'), $order, $data['attempt'], $data['result'], $data['reason'] ?? null);
        if (! $done) {
            return response()->json(['message' => 'This attempt is already settled.'], 409);
        }

        // Safaricom can hide the payer's number. Then the person who got the bundle gets the text, without the payer's name.
        $payer = $done->payment->payer_phone;
        $name = $payer ? Str::title(Str::before((string) $done->payment->payer_name, ' ')) : '';
        $hello = $name !== '' ? "Hi $name," : 'Hello,';

        $receipt = $done->status->value === 'delivered' ? [
            'to' => $payer ?? $done->recipient,
            'text' => "$hello {$done->bundle->title()} has been sent to 0".substr($done->recipient, 3).'. Paid '.Money::kes($done->payment->amount_cents).($done->payment->code() ? ", M-Pesa {$done->payment->receipt}" : '').". Thank you, {$done->agent->shop_name}.",
        ] : null;
        // A shop that connected its own SMS account pays for its receipts, so our setting does not count for it.
        $own = $receipt && $done->agent->sms?->keys() ? $done->agent->sms : null;
        $by = $own ? 'shop' : Setting::read('receipts_by');
        if ($receipt && $by !== 'phone') {
            if ($by !== 'none') {
                $notices->receipt($receipt['to'], $receipt['text'], $own);
            }
            $receipt = null; // Tells the phone not to send it as well.
        }

        return response()->json(['status' => $done->status->value, 'receipt_sms' => $receipt]);
    }
}
