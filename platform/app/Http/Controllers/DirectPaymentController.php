<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Services\DirectPayments;
use Illuminate\Http\Request;

class DirectPaymentController extends Controller
{
    public function __construct(private DirectPayments $payments) {}

    /** The agent connects the shop's own Paybill. */
    public function connect(Request $request)
    {
        $agent = $request->user()->agent()->firstOrFail();
        if ($agent->pay_type !== 'paybill' || ! $agent->pay_number) {
            return back()->withErrors(['direct' => 'Save your Paybill number first. This does not work with a Till.']);
        }
        $keys = $agent->mpesa?->fits($agent) ? $agent->mpesa->keys() : null;
        if (! $keys) {
            return back()->withErrors(['direct' => 'Save your consumer key and secret first.']);
        }
        $problem = $this->payments->connect($agent, $keys['key'], $keys['secret']);

        return $problem
            ? back()->withErrors(['direct' => $problem])
            : back()->with('status', 'Connected. Pay a small amount to your Paybill and check that it appears under Orders.');
    }

    /** Safaricom reports a payment. It is saved before we answer, so an answer means we have it. */
    public function hear(Request $request, int $agent, string $key)
    {
        $this->payments->hear($this->find($agent, $key), $request->json()->all(), (string) $request->ip());

        return $this->accepted();
    }

    /** Safaricom asks this before a payment, if the shop has asked for that service. We never stop a customer from paying. */
    public function check(int $agent, string $key)
    {
        $this->find($agent, $key);

        return $this->accepted();
    }

    private function find(int $agent, string $key): Agent
    {
        abort_unless(hash_equals($this->payments->key($agent), $key), 404);

        return Agent::findOrFail($agent);
    }

    private function accepted()
    {
        return response()->json(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);
    }
}
