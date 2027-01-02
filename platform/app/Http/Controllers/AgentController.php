<?php

namespace App\Http\Controllers;

use App\Enums\AgentStatus;
use App\Enums\OrderStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Bundle;
use App\Models\Device;
use App\Models\Offer;
use App\Services\OrderService;
use App\Services\SalesStats;
use App\Support\OrderFilter;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AgentController extends Controller
{
    private function shop(Request $request): Agent
    {
        return $request->user()->agent()->firstOrFail();
    }

    public function dashboard(Request $request, OrderService $service)
    {
        $agent = $this->shop($request);
        $service->flagStale($agent);
        $stats = new SalesStats($agent->id, OrderFilter::text($request, 'range'));

        return view('agent.dashboard', [
            'agent' => $agent,
            'range' => $stats->range,
            'summary' => $stats->summary(),
            'series' => $stats->series(),
            'best' => $stats->bestSellers(),
            'attention' => $agent->orders()->with('payment', 'bundle')->whereIn('status', OrderStatus::attention())->oldest('id')->limit(4)->get(),
            'attentionCount' => $agent->orders()->whereIn('status', OrderStatus::attention())->count(),
            'waiting' => $agent->orders()->whereIn('status', [OrderStatus::Queued, OrderStatus::Sending])->count(),
            'recent' => $agent->orders()->with('payment', 'bundle')->latest('id')->limit(8)->get(),
            'devices' => $agent->devices()->whereNotNull('token_hash')->whereNull('revoked_at')->latest('last_seen_at')->limit(4)->get(),
            'left' => $agent->setupLeft(),
            'unsent' => $agent->sms?->lastProblem(),
        ]);
    }

    public function orders(Request $request, OrderService $service)
    {
        $agent = $this->shop($request);
        $service->flagStale($agent);
        $filter = new OrderFilter($request);

        return view('agent.orders', [
            'filter' => $filter,
            'counts' => $filter->apply($agent->orders()->getQuery(), false)->toBase()->selectRaw('orders.status, count(*) total')->groupBy('orders.status')->pluck('total', 'status'),
            'orders' => $filter->apply($agent->orders()->getQuery())->with('payment', 'bundle')->latest('orders.id')->paginate(25)->withQueryString(),
            'offers' => $agent->onSale(),
        ]);
    }

    public function export(Request $request)
    {
        $agent = $this->shop($request);
        $query = (new OrderFilter($request))->apply($agent->orders()->getQuery())->with('payment', 'bundle');
        AuditLog::record('orders.exported', $agent);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Date', 'M-Pesa code', 'Customer', 'Paid by', 'Sent to', 'Bundle', 'Amount (KES)', 'Status', 'Note'], escape: '');
            foreach ($query->lazyByIdDesc(500, 'orders.id', 'id') as $order) {
                $row = [
                    $order->created_at->timezone('Africa/Nairobi')->format('Y-m-d H:i'), $order->payment->receipt, $order->payment->payer_name,
                    $order->payment->payer_phone ? Phone::display($order->payment->payer_phone) : '', $order->recipient ? Phone::display($order->recipient) : '',
                    $order->bundle?->title(), number_format($order->payment->amount_cents / 100, 2, '.', ''), $order->status->label(), $order->reason,
                ];
                // Names and notes come from outside; a leading = would run as a formula in Excel.
                fputcsv($out, array_map(fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'$v" : $v, $row), escape: '');
            }
            fclose($out);
        }, 'orders-'.now('Africa/Nairobi')->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function customers(Request $request)
    {
        $search = OrderFilter::text($request, 'q');
        $digits = ltrim(preg_replace('/\D/', '', $search), '0');

        return view('agent.customers', [
            'search' => $search,
            'customers' => $this->shop($request)->payments()->join('orders', 'orders.payment_id', '=', 'payments.id')
                ->where('orders.status', OrderStatus::Delivered)->whereNotNull('payments.payer_phone')
                ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('payments.payer_name', 'like', '%'.addcslashes($search, '%_\\').'%')
                    ->when($digits !== '', fn ($q) => $q->orWhere('payments.payer_phone', 'like', "%$digits%"))))
                ->selectRaw('payments.payer_phone, max(payments.payer_name) name, count(*) orders, sum(payments.amount_cents) cents, max(orders.delivered_at) last_at')
                ->groupBy('payments.payer_phone')->orderByDesc('orders')->orderByDesc('last_at')->paginate(25)->withQueryString(),
        ]);
    }

    public function shopSettings(Request $request)
    {
        return view('agent.settings', ['agent' => $this->shop($request)]);
    }

    public function selling(Request $request)
    {
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];
        $agent = $this->shop($request);
        if ($on && $agent->status !== AgentStatus::Approved) {
            return back()->withErrors(['on' => 'You can switch on selling once our team has approved your shop.']);
        }
        if ($on && $agent->setupLeft()) {
            return back()->withErrors(['on' => 'Finish setting up your shop first.']);
        }
        $agent->forceFill(['selling_on' => $on])->save();
        AuditLog::record($on ? 'selling.on' : 'selling.off', $agent);

        return back()->with('status', $on ? 'Selling is on.' : 'Selling is paused. New payments will wait.');
    }

    public function settings(Request $request)
    {
        $agent = $this->shop($request);
        $data = $request->validate([
            'pay_type' => ['required', 'in:paybill,till'],
            'pay_number' => ['required', 'digits_between:5,7'],
        ], ['pay_number.digits_between' => 'A Paybill or Till number has 5 to 7 digits.']);
        $old = $agent->pay_number;
        $agent->update($data);
        AuditLog::record('shop.paynumber', $agent, ['from' => $old, 'to' => $data['pay_number']]);

        return back()->with('status', 'Payment number saved.');
    }

    public function order(Request $request, OrderService $service, int $order)
    {
        $data = $request->validate([
            'action' => ['required', 'in:send,arrived,refunded'],
            'offer_id' => ['nullable', 'integer'],
            'recipient' => ['nullable', 'string', 'max:40'],
        ]);
        $to = null;
        if (! empty($data['recipient']) && ! $to = Phone::normalize($data['recipient'])) {
            throw ValidationException::withMessages(['recipient' => Phone::problem($data['recipient'])]);
        }

        return $service->settle($this->shop($request), $order, $data['action'], isset($data['offer_id']) ? (int) $data['offer_id'] : null, $to)
            ? back()->with('status', 'Order updated.')
            : back()->withErrors(['action' => 'That is not possible for this order now. Check its latest status, bundle and number.']);
    }

    public function offers(Request $request)
    {
        $agent = $this->shop($request);

        return view('agent.offers', [
            'agent' => $agent,
            'bundles' => Bundle::forShop($agent)->orderBy('id')->get(),
            'prices' => $agent->offers()->pluck('price_cents', 'bundle_id'),
        ]);
    }

    public function saveOffers(Request $request)
    {
        $agent = $this->shop($request);
        $data = $request->validate(
            ['prices' => ['array'], 'prices.*' => ['nullable', 'integer', 'min:1', 'max:100000', 'distinct']],
            ['prices.*.distinct' => 'Two bundles have the same price. The amount paid tells us what to send, so every price must be different, also between data, minutes and SMS.', 'prices.*.integer' => 'Enter prices in whole shillings.'],
        );
        $active = Bundle::forShop($agent)->pluck('id');

        DB::transaction(function () use ($agent, $data, $active) {
            Agent::lockForUpdate()->findOrFail($agent->id);
            $agent->offers()->delete();
            foreach ($data['prices'] ?? [] as $bundle => $price) {
                if ($price && $active->contains($bundle)) {
                    Offer::make(['bundle_id' => $bundle, 'price_cents' => $price * 100])->forceFill(['agent_id' => $agent->id])->save();
                }
            }
            AuditLog::record('offers.saved', $agent, ['count' => $agent->offers()->count()]);
        });

        return back()->with('status', 'Prices saved. Your poster is up to date.');
    }

    public function phones(Request $request)
    {
        return view('agent.phones', ['devices' => $this->shop($request)->devices()->whereNull('revoked_at')->latest('id')->get()]);
    }

    public function addPhone(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $agent = $this->shop($request);
        // No 0/O or 1/I, because people type this by hand.
        $code = collect(range(1, 8))->map(fn () => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'[random_int(0, 31)])->implode('');
        $agent->devices()->whereNull('token_hash')->whereNull('revoked_at')->delete();
        $device = new Device($data);
        $device->forceFill(['agent_id' => $agent->id, 'pair_hash' => hash('sha256', $code), 'pair_expires_at' => now()->addMinutes(10)])->save();
        AuditLog::record('phone.added', $device, ['name' => $device->name]);

        return back()->with('pair_code', implode('-', str_split($code, 4)));
    }

    public function removePhone(Request $request, int $device)
    {
        $device = $this->shop($request)->devices()->whereNull('revoked_at')->findOrFail($device);
        $device->forceFill(['revoked_at' => now(), 'token_hash' => null, 'pair_hash' => null])->save();
        AuditLog::record('phone.removed', $device, ['name' => $device->name]);

        return back()->with('status', "$device->name can no longer sell for your shop.");
    }

    /** Development only: acts out a customer payment and the phone's answer. */
    public function practice(Request $request, OrderService $service)
    {
        abort_unless(app()->environment('local', 'testing'), 404);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'between:1,100000'],
            'result' => ['required', Rule::in(['delivered', 'busy', 'failed', 'unknown', 'phone'])],
            'recipient' => ['nullable', 'regex:/^0[17]\d{8}$/'],
        ], ['recipient.regex' => 'Enter the customer number as 07XX XXX XXX without spaces.']);
        $to = $data['recipient'] ?? '0700555678';
        $agent = $this->shop($request);
        $device = $agent->devices()->firstOrNew(['name' => 'Practice phone']);
        $device->forceFill(['agent_id' => $agent->id, 'token_hash' => $device->token_hash ?? hash('sha256', random_bytes(32)), 'revoked_at' => null, 'last_seen_at' => now()])->save();

        $receipt = 'P'.strtoupper(substr(bin2hex(random_bytes(5)), 0, 8)).'7';
        $time = now('Africa/Nairobi')->format('j/n/y \a\t g:i A');
        $service->receive($agent, 'MPESA', "$receipt Confirmed. on $time Ksh{$data['amount']}.00 received from ".($agent->pay_type === 'till' ? "$to JANE PRACTICE." : "JANE PRACTICE 0700555678. Account Number $to").' New Utility balance is Ksh1,000.00.', $device);
        if ($data['result'] === 'phone') {
            return back()->with('status', 'Practice payment added. It is waiting for your paired phone.');
        }
        if ($order = $service->claim($device)) {
            $service->report($device, $order->id, $order->attempt, $data['result']);
        }

        return back()->with('status', 'Practice payment added. No real money or bundle was involved.');
    }
}
