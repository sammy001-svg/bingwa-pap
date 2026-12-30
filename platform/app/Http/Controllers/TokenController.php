<?php

namespace App\Http\Controllers;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\TokenBatch;
use App\Models\TokenEntry;
use App\Models\TokenPackage;
use App\Models\TokenPurchase;
use App\Services\FinanceStats;
use App\Services\MpesaPush;
use App\Services\TokenCheckout;
use App\Services\TokenService;
use App\Services\TokenStock;
use App\Support\Money;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TokenController extends Controller
{
    public function __construct(private TokenService $tokens, private TokenCheckout $checkout, private TokenStock $stock) {}

    public function show(Request $request)
    {
        $agent = $request->user()->agent()->firstOrFail();

        $packages = TokenPackage::where('is_active', true)->listed()->get();

        return view('agent.tokens', [
            'agent' => $agent,
            'packages' => $packages,
            'plans' => $packages->contains(fn ($package) => $package->isPlan()),
            'open' => $this->stock->open(),
            'each' => (int) Setting::read('token_price_cents'),
            'perOrder' => TokenService::perOrder(),
            'added' => TokenPurchase::where(['agent_id' => $agent->id, 'status' => 'approved'])->where('reviewed_at', '>', now()->subMinutes(10))->latest('reviewed_at')->first(),
            'payType' => Setting::read('company_pay_type'),
            'payNumber' => Setting::read('company_pay_number'),
            'prompt' => $this->checkout->available(),
            'waiting' => TokenPurchase::where(['agent_id' => $agent->id, 'method' => 'prompt', 'status' => 'pending'])->where('created_at', '>', now()->subMinutes(15))->latest('id')->first(),
            'purchases' => TokenPurchase::where('agent_id', $agent->id)->latest('id')->limit(5)->get(),
            'entries' => TokenEntry::where('agent_id', $agent->id)->latest('id')->paginate(25),
        ]);
    }

    /** Sends the M-Pesa prompt to the agent's phone. */
    public function prompt(Request $request)
    {
        abort_unless($this->checkout->available(), 404);
        Phone::tidy($request, 'phone');
        $package = $this->chosen($request);
        $data = $request->validate(['phone' => ['bail', 'required', Phone::rule()]], ['phone.required' => Phone::problem(null)]);
        $open = $this->stock->open();
        if ($open !== null && $package->tokens > $open) {
            return back()->withErrors(['package_id' => $open ? 'Only '.number_format($open).' tokens are left to buy just now. Choose a smaller number.' : 'All tokens for now are sold. Please try again later.'])->withInput();
        }
        $agent = $request->user()->agent()->firstOrFail();
        // The days would run while the shop cannot sell.
        if ($package->isPlan() && $agent->status !== AgentStatus::Approved) {
            return back()->withErrors(['package_id' => 'You can buy an unlimited plan as soon as your shop is approved.'])->withInput();
        }
        $problem = $this->checkout->start($agent, $package, $data['phone']);

        return $problem ? back()->withErrors(['phone' => $problem])->withInput() : redirect()->route('agent.tokens');
    }

    /** The waiting page asks this every few seconds. */
    public function payment(Request $request, int $purchase)
    {
        $found = TokenPurchase::where('agent_id', $request->user()->agent()->firstOrFail()->id)->where('method', 'prompt')->findOrFail($purchase);
        // M-Pesa normally tells us first. Asking too early only gets "still processing".
        if ($found->status === 'pending' && $found->created_at->lt(now()->subSeconds(app(MpesaPush::class)->practice() ? 5 : 15))) {
            $this->checkout->check($found);
            $found->refresh();
        }

        return response()->json(['status' => $found->status])->header('Cache-Control', 'no-store');
    }

    /** Safaricom's message about a prompt. It gets its answer at once; our own work happens after. */
    public function hear(Request $request, int $purchase, string $key)
    {
        abort_unless(hash_equals($this->checkout->key($purchase), $key), 404);
        $found = TokenPurchase::where('method', 'prompt')->findOrFail($purchase);
        $body = $request->json()->all();
        defer(fn () => rescue(fn () => $this->checkout->hear($found->fresh(), $body)))->always();

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    /** An item of the price list, or any number of tokens at the single price. */
    private function chosen(Request $request): TokenPackage
    {
        $each = (int) Setting::read('token_price_cents');
        if ($each > 0 && $request->input('package_id') === 'other') {
            $most = min(1000000, intdiv(25000000, $each)); // M-Pesa takes up to KES 250,000 at a time.
            $tokens = $request->validate(['amount' => ['required', 'integer', 'min:10', "max:$most"]], [], ['amount' => 'number of tokens'])['amount'];

            return TokenPackage::custom((int) $tokens, $each);
        }

        return TokenPackage::findOrFail($request->validate(['package_id' => ['required', 'integer', Rule::exists('token_packages', 'id')->where('is_active', true)]])['package_id']);
    }

    public function buy(Request $request)
    {
        $request->merge(['receipt' => strtoupper(trim((string) $request->input('receipt')))]);
        // Paid already, so the stock is not asked.
        $package = $this->chosen($request);
        $data = $request->validate([
            'receipt' => ['required', 'regex:/^(?=.*\d)[A-Z0-9]{10}$/'],
        ], ['receipt.regex' => 'Enter the 10-character code from your M-Pesa message.']);
        $agent = $request->user()->agent()->firstOrFail();

        return $this->tokens->claim($agent, $package, $data['receipt'])
            ? back()->with('status', 'Thank you. '.($package->isPlan() ? 'Your plan starts' : 'Your tokens are added').' as soon as our team finds the payment.')
            : back()->withErrors(['receipt' => 'That M-Pesa code was already used, or is already being checked.']);
    }

    public function admin()
    {
        return view('admin.tokens', [
            'pending' => TokenPurchase::with('agent.user')->toCheck()->oldest('id')->get(),
            'recent' => TokenPurchase::with('agent')->latest('id')->limit(15)->get(),
            // Prompts that were paid but came without a code. A typed code for the same price may be the same payment.
            'codeless' => TokenPurchase::where(['method' => 'prompt', 'status' => 'approved'])->whereNull('approved_receipt')->where('created_at', '>', now()->subDays(3))->get(),
            'mpesaReady' => app(MpesaPush::class)->ready(),
            'mpesaProblem' => cache('mpesa.problem'),
            'packages' => TokenPackage::listed()->get(),
            'perOrder' => TokenService::perOrder(),
            'agents' => Agent::orderBy('shop_name')->get(['id', 'shop_name', 'tokens', 'unlimited_until']),
            'left' => $this->stock->left(),
            'batches' => TokenBatch::with('user')->where('tokens', '!=', 0)->latest('id')->limit(6)->get(),
            'soldToday' => (int) (new FinanceStats('day'))->sales()->sum('tokens'),
            'plansToday' => (new FinanceStats('day'))->sales()->whereNotNull('days')->count(),
            'settings' => collect(Setting::DEFAULTS)->map(fn ($value, $name) => Setting::read($name)),
        ]);
    }

    public function review(Request $request, int $purchase)
    {
        $approve = $request->validate(['decision' => ['required', 'in:approve,reject']])['decision'] === 'approve';

        return $this->tokens->review($purchase, $approve, $request->user())
            ? back()->with('status', $approve ? 'Approved. The shop has what it paid for.' : 'Claim rejected.')
            : back()->withErrors(['decision' => 'This claim was already decided, or its M-Pesa code has been used.']);
    }

    public function adjust(Request $request)
    {
        $days = $request->input('unit') === 'days';
        $data = $request->validate([
            'agent_id' => ['required', 'exists:agents,id'],
            'unit' => ['nullable', 'in:tokens,days'],
            'change' => ['required', 'integer', $days ? 'between:-366,366' : 'between:-100000,100000', 'not_in:0'],
            'note' => ['required', 'string', 'max:160'],
        ], [], ['change' => $days ? 'number of days' : 'number of tokens', 'note' => 'reason']);
        $agent = Agent::findOrFail($data['agent_id']);
        if (! $days) {
            $this->tokens->adjust($agent, (int) $data['change'], $data['note'], $request->user());

            return back()->with('status', 'Balance changed.');
        }
        if (! $this->tokens->adjustDays($agent, (int) $data['change'], $data['note'], $request->user())) {
            return back()->withErrors(['change' => 'This shop has no unlimited plan now, so there are no days to take back.'])->withInput();
        }

        return back()->with('status', $agent->refresh()->onPlan() ? "$agent->shop_name now has unlimited orders until {$agent->planEnds()}." : "The unlimited plan of $agent->shop_name has ended.");
    }

    public function generate(Request $request)
    {
        $tokens = (int) $request->validate(['tokens' => ['required', 'integer', 'between:-1000000,1000000', 'not_in:0']])['tokens'];

        return $this->stock->generate($tokens, $request->user())
            ? back()->with('status', $tokens > 0 ? number_format($tokens).' tokens generated. They are ready to sell.' : number_format(-$tokens).' unsold tokens taken back.')
            : back()->withErrors(['tokens' => 'There are not that many unsold tokens to take back.']);
    }

    public function rules(Request $request)
    {
        $data = $request->validate([
            'token_price' => ['nullable', 'regex:/^\d{1,4}(\.\d{1,2})?$/', 'numeric', 'min:0.01'],
            'tokens_per_order' => ['required', 'integer', 'between:1,100'],
            'token_target' => ['required', 'integer', 'between:0,1000000'],
        ], ['token_price.regex' => 'Enter the price of one token in KES, such as 0.90.']);
        $auto = $request->boolean('token_auto');
        if ($auto && $data['token_target'] < 1) {
            return back()->withErrors(['token_target' => 'Set a daily target first. The stock is filled up to that number each morning.'])->withInput();
        }
        $values = ['token_price_cents' => $data['token_price'] ? (string) Money::cents($data['token_price']) : null, 'tokens_per_order' => $data['tokens_per_order'], 'token_target' => $data['token_target'], 'token_auto' => $auto ? '1' : '0'];
        foreach ($values as $name => $value) {
            Setting::updateOrCreate(['name' => $name], ['value' => $value]);
        }
        AuditLog::record('tokens.rules', null, $values);

        return back()->with('status', 'Selling rules saved.');
    }

    public function settings(Request $request)
    {
        $data = $request->validate([
            'welcome_tokens' => ['required', 'integer', 'between:0,10000'],
            'company_pay_type' => ['required', 'in:paybill,till'],
            'company_pay_number' => ['nullable', 'digits_between:5,7'],
        ]);
        foreach ($data as $name => $value) {
            Setting::updateOrCreate(['name' => $name], ['value' => $value]);
        }
        AuditLog::record('billing.settings', null, $data);

        return back()->with('status', 'Settings saved.');
    }

    public function package(Request $request, ?TokenPackage $package = null)
    {
        $plan = $request->input('kind') === 'days';
        // Only the number that belongs to the chosen kind counts; the other one may still be in the form.
        $data = $request->validate([
            'kind' => ['nullable', 'in:tokens,days'],
            'name' => ['nullable', 'string', 'max:40'],
            'days' => $plan ? ['required', 'integer', 'between:1,366'] : ['exclude'],
            'tokens' => $plan ? ['exclude'] : ['required', 'integer', 'between:1,1000000'],
            'price' => ['required', 'integer', 'between:1,250000'],
        ], ['price.integer' => 'Enter the price in whole shillings, because M-Pesa takes no cents.'], ['days' => 'number of days', 'tokens' => 'number of tokens']);
        $package ??= new TokenPackage;
        $package->fill([
            'name' => filled($data['name'] ?? null) ? Str::squish($data['name']) : null, 'tokens' => $data['tokens'] ?? 0, 'days' => $data['days'] ?? null,
            'price_cents' => $data['price'] * 100, 'is_active' => $request->boolean('is_active'),
        ])->save();
        AuditLog::record('tokens.package', $package, ['item' => $package->title(), 'gives' => TokenPackage::words($package->tokens, $package->days), 'price' => $data['price'], 'on sale' => $package->is_active ? 'yes' : 'no']);

        return back()->with('status', $package->title().' saved. '.($package->is_active ? 'Shops can buy it now.' : 'Shops do not see it.'));
    }

    /** What was sold before keeps its own copy of the numbers, so an item can go at any time. */
    public function removePackage(TokenPackage $package)
    {
        $package->delete();
        AuditLog::record('tokens.package_removed', $package, ['item' => $package->title(), 'price' => $package->price_cents / 100]);

        return back()->with('status', $package->title().' is off the price list.');
    }

    /** Adds the ready-made price list, without a second line for something that is already there. */
    public function examples()
    {
        DB::transaction(function () {
            foreach (TokenPackage::EXAMPLES as [$tokens, $days, $price]) {
                TokenPackage::firstOrCreate(['tokens' => $tokens, 'days' => $days], ['price_cents' => $price * 100, 'is_active' => true]);
            }
        });
        AuditLog::record('tokens.examples');

        return back()->with('status', 'The price list is on sale now. Open any line to change its name or price.');
    }
}
