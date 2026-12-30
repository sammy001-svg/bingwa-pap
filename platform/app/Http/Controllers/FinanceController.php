<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\TokenPurchase;
use App\Services\FinanceStats;
use App\Services\TokenStock;
use App\Support\Csv;
use App\Support\OrderFilter;
use App\Support\Phone;
use Illuminate\Http\Request;

class FinanceController extends Controller
{
    private function stats(Request $request): FinanceStats
    {
        return new FinanceStats(OrderFilter::text($request, 'period'), OrderFilter::text($request, 'date'));
    }

    public function show(Request $request, TokenStock $stock)
    {
        $stats = $this->stats($request);

        return view('admin.finance', [
            'stats' => $stats,
            'totals' => $stats->totals(),
            'rows' => $stats->rows(),
            'left' => $stock->left(),
            'held' => (int) Agent::sum('tokens'),
            'onPlan' => Agent::where('unlimited_until', '>', now())->count(),
            'target' => (int) Setting::read('token_target'),
            'soldToday' => (int) (new FinanceStats('day'))->sales()->sum('tokens'),
            'toCheck' => TokenPurchase::toCheck()->count(),
            'receipts' => $stats->sales()->with('agent')->latest('reviewed_at')->latest('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function export(Request $request)
    {
        $stats = $this->stats($request);
        AuditLog::record('finance.exported', null, ['period' => $stats->title()]);

        return Csv::download('bingwa-pap-receipts-'.$stats->period.'-'.$stats->start->toDateString().'.csv',
            ['Receipt', 'Date', 'Shop', 'Shop phone', 'Tokens', 'Unlimited days', 'Amount (KES)', 'M-Pesa code', 'Paid by'],
            $stats->sales()->with('agent.user')->lazyById(500)->map(fn ($p) => [
                $p->number(), $p->reviewed_at->timezone('Africa/Nairobi')->format('Y-m-d H:i'), $p->agent->shop_name, Phone::display($p->agent->user->phone), $p->tokens, $p->days ?? '',
                number_format($p->price_cents / 100, 2, '.', ''), $p->receipt, $p->method === 'prompt' ? 'M-Pesa prompt' : 'By hand',
            ]));
    }

    /** One paid receipt, for our team or for the shop that paid. */
    public function receipt(Request $request, int $purchase)
    {
        $agent = $request->user()->agent;
        $paid = TokenPurchase::with('agent.user')->where('status', 'approved')->when(! $request->user()->role->isStaff(), fn ($q) => $q->where('agent_id', $agent->id))->findOrFail($purchase);

        return view('receipt', ['p' => $paid]);
    }
}
