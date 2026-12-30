<?php

namespace App\Http\Controllers;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\Checkout;
use App\Services\MpesaPush;
use App\Services\ShopCheckout;
use App\Support\Phone;
use Illuminate\Http\Request;

/** The public page of a shop: its prices, and buying with an M-Pesa prompt. */
class ShopController extends Controller
{
    public function __construct(private ShopCheckout $checkout) {}

    public function show(Request $request, Agent $agent)
    {
        $this->findable($agent);
        $prompt = $this->checkout->available($agent);

        return view('shop', [
            'agent' => $agent,
            'offers' => $offers = $agent->onSale(),
            'prompt' => $prompt,
            'open' => $prompt && $this->checkout->open($agent),
            'chosen' => (int) old('offer_id', $offers->firstWhere('bundle_id', (int) $request->query('bundle'))?->id),
        ]);
    }

    public function buy(Request $request, Agent $agent)
    {
        $this->findable($agent);
        abort_unless($this->checkout->available($agent), 404);
        $payer = Phone::normalize($request->string('payer')->value() ?: $request->string('recipient')->value());
        $recipient = Phone::normalize($request->string('recipient')->value() ?: $request->string('payer')->value());
        $wrong = array_filter([
            'recipient' => $recipient ? null : 'Enter the number that gets the bundle as 07XX XXX XXX.',
            'payer' => $payer ? null : 'Enter the M-Pesa number as 07XX XXX XXX.',
        ]);
        if ($wrong) {
            return back()->withErrors($wrong)->withInput();
        }
        // Saving prices makes new offers, so an old page can never charge an old price.
        $offer = $agent->onSale()->firstWhere('id', $request->integer('offer_id'));
        if (! $offer) {
            return back()->withErrors(['offer_id' => $request->filled('offer_id') ? 'The prices have just changed. Choose your bundle again.' : 'Choose a bundle first.'])->withInput($request->except('offer_id'));
        }
        $result = $this->checkout->start($agent, $offer, $recipient, $payer);

        return $result instanceof Checkout
            ? redirect()->route('buy', $result->token)
            : back()->withErrors(['offer_id' => $result])->withInput();
    }

    /** The customer follows the payment and the bundle here. Only this customer has the address. */
    public function follow(string $token)
    {
        $checkout = Checkout::with('agent', 'bundle', 'order.payment')->where('token', $token)->firstOrFail();

        return response()->view('buy', ['checkout' => $checkout, 'agent' => $checkout->agent, 'stage' => $checkout->stage(), 'open' => $this->checkout->available($checkout->agent)])
            ->header('Cache-Control', 'no-store, private')->header('X-Robots-Tag', 'noindex');
    }

    public function stage(string $token)
    {
        $checkout = Checkout::with('agent', 'order')->where('token', $token)->firstOrFail();
        $early = now()->subSeconds(app(MpesaPush::class)->for($checkout->agent)->practice() ? 5 : 15);
        if (! $checkout->order_id && $checkout->status !== 'failed' && $checkout->created_at->lt($early)) {
            $this->checkout->check($checkout);
            $checkout = $checkout->fresh('order');
        }

        return response()->json(['stage' => $checkout->stage()])->header('Cache-Control', 'no-store, private');
    }

    /** Safaricom's message about a prompt. It gets its answer at once; our own work happens after. */
    public function hear(Request $request, int $checkout, string $key)
    {
        abort_unless(hash_equals($this->checkout->key($checkout), $key), 404);
        $found = Checkout::findOrFail($checkout);
        [$body, $ip] = [$request->json()->all(), (string) $request->ip()];
        defer(fn () => rescue(fn () => $this->checkout->hear($found->fresh('agent'), $body, $ip)))->always();

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    private function findable(Agent $agent): void
    {
        abort_unless($agent->status === AgentStatus::Approved && $agent->pay_number && $agent->user->is_active, 404);
    }
}
