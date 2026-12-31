<?php

namespace App\Http\Controllers;

use App\Enums\AgentStatus;
use App\Enums\BundleKind;
use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Bundle;
use App\Models\Device;
use App\Models\Order;
use App\Models\SmsLog;
use App\Models\TokenEntry;
use App\Models\TokenPurchase;
use App\Services\Notices;
use App\Services\SalesStats;
use App\Services\SmsSender;
use App\Services\TokenService;
use App\Support\OrderFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    public function dashboard(Request $request)
    {
        $stats = new SalesStats(null, OrderFilter::text($request, 'range'));
        $figures = $this->figures($stats);
        $phones = Device::paired();

        return view('admin.dashboard', [
            'range' => $stats->range,
            'summary' => $figures['summary'],
            'series' => $figures['series'],
            'shops' => collect($figures['shops'])->map(fn ($shop) => (object) $shop),
            'income' => (int) TokenPurchase::where('status', 'approved')->where('reviewed_at', '>=', now('Africa/Nairobi')->startOfMonth()->utc())->sum('price_cents'),
            // Somebody could not sign up or sign in, and nobody else would tell us.
            'lostCodes' => $request->user()->role === Role::Admin ? SmsLog::whereNull('agent_id')->where('kind', 'code')->where('status', 'failed')->where('created_at', '>', now()->subDay())->latest('id')->get() : collect(),
            'smsUsed' => SmsSender::used(),
            'slow' => app()->isProduction() && ! filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL),
            'pending' => Agent::with('user')->where('status', AgentStatus::Pending)->oldest()->limit(4)->get(),
            'pendingCount' => Agent::where('status', AgentStatus::Pending)->count(),
            'claims' => TokenPurchase::toCheck()->count(),
            'stuck' => Order::whereIn('status', OrderStatus::attention())->count(),
            'phones' => (clone $phones)->count(),
            'online' => (clone $phones)->able()->where('last_seen_at', '>', now()->subMinutes(3))->count(),
            'recent' => Order::with('payment', 'bundle', 'agent')->latest('id')->limit(8)->get(),
        ]);
    }

    /** The figures of all shops. When there are so many orders that adding them up takes long, the result is kept for ten minutes. */
    private function figures(SalesStats $stats): array
    {
        $key = 'admin.figures.'.$stats->range.now('Africa/Nairobi')->format('.Y-m-d');
        if ($kept = cache($key)) {
            return $kept;
        }
        $began = microtime(true);
        $figures = ['summary' => $stats->summary(), 'series' => $stats->series(), 'shops' => $stats->topShops()->map(fn ($shop) => (array) $shop)->all()];
        if (microtime(true) - $began > 0.7) {
            cache()->put($key, $figures, 600);
        }

        return $figures;
    }

    public function orders(Request $request)
    {
        $filter = new OrderFilter($request);

        return view('admin.orders', [
            'filter' => $filter,
            'counts' => $filter->apply(Order::query(), false)->toBase()->selectRaw('orders.status, count(*) total')->groupBy('orders.status')->pluck('total', 'status'),
            'orders' => $filter->apply(Order::query())->with('payment', 'bundle', 'agent')->latest('orders.id')->paginate(25)->withQueryString(),
        ]);
    }

    public function agents(Request $request)
    {
        $status = AgentStatus::tryFrom(OrderFilter::text($request, 'status'));
        $search = OrderFilter::text($request, 'q');
        $like = '%'.addcslashes($search, '%_\\').'%';
        $digits = ltrim(preg_replace('/\D/', '', $search), '0');

        return view('admin.agents', [
            'status' => $status,
            'search' => $search,
            'counts' => Agent::toBase()->selectRaw('status, count(*) total')->groupBy('status')->pluck('total', 'status'),
            'agents' => Agent::with('user')->withCount(['orders as delivered' => fn ($q) => $q->where('status', OrderStatus::Delivered)])->withMax('devices', 'last_seen_at')
                ->when($status, fn ($q) => $q->where('status', $status))
                ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('shop_name', 'like', $like)->orWhere('town', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->when($digits !== '', fn ($u) => $u->orWhere('phone', 'like', "%$digits%")))))
                ->latest('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function agent(Request $request, Agent $agent)
    {
        $stats = new SalesStats($agent->id, OrderFilter::text($request, 'range') ?: '30');

        return view('admin.agent', [
            'agent' => $agent,
            'range' => $stats->range,
            'summary' => $stats->summary(),
            'series' => $stats->series(),
            'devices' => $agent->devices()->whereNotNull('token_hash')->whereNull('revoked_at')->get(),
            'offers' => $agent->offers()->with('bundle')->orderBy('price_cents')->get(),
            'entries' => TokenEntry::where('agent_id', $agent->id)->where('kind', '!=', 'order')->latest('id')->limit(6)->get(),
            'recent' => $agent->orders()->with('payment', 'bundle', 'agent')->latest('id')->limit(8)->get(),
        ]);
    }

    public function updateAgent(Request $request, Agent $agent, TokenService $tokens, Notices $notices)
    {
        $data = $request->validate(['status' => ['required', Rule::enum(AgentStatus::class)]]);
        $to = AgentStatus::from($data['status']);

        $changed = DB::transaction(function () use ($agent, $to, $request, $tokens, $notices) {
            $agent = Agent::lockForUpdate()->findOrFail($agent->id);
            if (! in_array($to, $agent->status->next(), true)) {
                return false;
            }
            $from = $agent->status;
            $agent->forceFill(['status' => $to, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
            if ($to === AgentStatus::Approved) {
                $tokens->welcome($agent);
            }
            AuditLog::record('agent.'.$to->value, $agent, ['from' => $from->value, 'shop' => $agent->shop_name]);
            $notices->agentStatus($agent);

            return true;
        });

        return $changed
            ? back()->with('status', "{$agent->shop_name} is now {$to->value}.")
            : back()->withErrors(['status' => 'This agent was already updated. Check the current status.']);
    }

    public function audit()
    {
        return view('admin.audit', ['logs' => AuditLog::with('user')->latest('id')->paginate(50)]);
    }

    public function bundles()
    {
        return view('admin.bundles', ['bundles' => Bundle::with('agent')->orderBy('id')->get()]);
    }

    public function saveBundle(Request $request, ?Bundle $bundle = null)
    {
        $bundle ??= new Bundle;
        $data = $request->validate([
            'kind' => ['required', Rule::enum(BundleKind::class)],
            'name' => ['required', 'string', 'max:60'],
            'validity' => ['required', 'string', 'max:60', Rule::unique('bundles')->where('agent_id', $bundle->agent_id)->where('kind', $request->input('kind'))->where('name', $request->input('name'))->ignore($bundle->id)],
            'once_daily' => ['nullable', 'boolean'],
            'ussd_code' => ['required', 'regex:/^\*\d{2,4}(\*\d+)*#$/'],
            // A customer could pay for a bundle that the phone has no way to send.
            'menu_steps' => ['nullable', 'required_if_accepted:is_active', 'string', 'max:1000'],
            'is_active' => ['boolean'],
        ], ['validity.unique' => 'That bundle is already on the list.', 'menu_steps.required_if_accepted' => 'Add the menu steps before you put this bundle on sale.', 'ussd_code.regex' => 'Enter a USSD code such as *180#.']);
        $data['menu_steps'] = Bundle::readSteps($data['menu_steps'] ?? null);
        $data['is_active'] = $request->boolean('is_active');
        $bundle->fill($data)->save();
        AuditLog::record('bundle.saved', $bundle, ['name' => $bundle->title(), 'steps' => implode(' > ', $bundle->menu_steps ?? [])]);

        return redirect()->route('admin.bundles')->with('status', $bundle->title().' saved.');
    }
}
