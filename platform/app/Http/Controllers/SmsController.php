<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\SmsAccount;
use App\Models\SmsLog;
use App\Services\SmsFailed;
use App\Services\SmsSender;
use App\Support\Phone;
use App\Support\SmsForm;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The SMS account of the platform, and the optional one of each shop. The pages never name the company behind it. */
class SmsController extends Controller
{
    public function __construct(private SmsSender $sms) {}

    public function show()
    {
        return view('admin.sms', [
            'ready' => $this->sms->ready(),
            'account' => config('services.onfon'),
            'balance' => $this->sms->balance(),
            'today' => $this->today(null),
            'notices' => Setting::read('sms_agent_notices') === '1',
            'receiptsBy' => Setting::read('receipts_by'),
            'limit' => SmsSender::limit(),
            'used' => SmsSender::used(),
            'shops' => SmsAccount::count(),
            'logs' => SmsLog::whereNull('agent_id')->latest('id')->paginate(25),
        ]);
    }

    public function settings(Request $request)
    {
        $data = $request->validate(['receipts_by' => ['required', 'in:phone,platform,none'], 'sms_daily_limit' => ['sometimes', 'required', 'integer', 'between:100,1000000']],
            ['sms_daily_limit.*' => 'The most texts in a day is a number from 100 to 1,000,000.']);
        $data['sms_agent_notices'] = $request->boolean('sms_agent_notices') ? '1' : '0';
        foreach ($data as $name => $value) {
            Setting::updateOrCreate(['name' => $name], ['value' => $value]);
        }
        AuditLog::record('sms.settings', null, $data);

        return back()->with('status', 'SMS settings saved.');
    }

    /** Connects or changes our account. The saved keys are never shown again. */
    public function account(Request $request)
    {
        $account = SmsForm::read($request, config('services.onfon'));
        $phone = $this->number($request, 'test_phone');
        if ($problem = $this->sms->connect($account, $phone)) {
            return back()->withErrors(['api_key' => "$problem Nothing was changed."])->withInput($request->except(SmsForm::SECRETS));
        }
        AuditLog::record('sms.account', null, ['client ID' => $account['client_id'], 'sender' => $account['sender'], 'new keys' => $request->filled('api_key') || $request->filled('access_key') ? 'yes' : 'no']);

        return back()->with('status', 'Connected and saved. Check that the test message arrives on '.Phone::display($phone).'.');
    }

    public function test(Request $request)
    {
        $phone = $this->number($request, 'phone');
        try {
            $this->sms->test($phone);
        } catch (SmsFailed $e) {
            return back()->withErrors(['phone' => 'Not sent. '.$e->getMessage()])->withInput();
        }
        AuditLog::record('sms.test');

        return back()->with('status', 'The message is on its way. Check that it arrives on '.Phone::display($phone).'.');
    }

    public function shop(Request $request)
    {
        $agent = $this->agent($request);
        $keys = $agent->sms?->keys();

        return view('agent.sms', [
            'agent' => $agent,
            'saved' => $agent->sms,
            'account' => $keys,
            'balance' => $keys ? $this->sms->balance($agent->sms) : null,
            'today' => $this->today($agent->id),
            'unsent' => $keys ? $agent->sms->lastProblem() : null,
            'receiptsBy' => Setting::read('receipts_by'),
            'logs' => SmsLog::where('agent_id', $agent->id)->latest('id')->limit(10)->get(),
        ]);
    }

    public function saveShop(Request $request)
    {
        $agent = $this->agent($request);
        $account = SmsForm::read($request, $agent->sms?->keys());
        $phone = $this->number($request, 'test_phone');
        $new = new SmsAccount(['agent_id' => $agent->id, 'client_id' => $account['client_id'], 'api_key' => $account['key'], 'access_key' => $account['access_key'] ?: null, 'sender' => $account['sender']]);
        $problem = $new->onfon()->flaw();
        if (! $problem) {
            try {
                $this->sms->test($phone, $new);
            } catch (SmsFailed $e) {
                $problem = $e->getMessage();
            }
        }
        if ($problem) {
            return back()->withErrors(['api_key' => "$problem Nothing was changed."])->withInput($request->except(SmsForm::SECRETS));
        }

        // Replaced, not updated: an update has to open the old keys first, and those may be unreadable.
        DB::transaction(function () use ($agent, $new) {
            Agent::whereKey($agent->id)->lockForUpdate()->first();
            $agent->sms()->delete();
            $new->save();
        });
        AuditLog::record('shop.sms', $agent, ['client ID' => $account['client_id'], 'sender' => $account['sender'], 'new keys' => $request->filled('api_key') || $request->filled('access_key') ? 'yes' : 'no']);

        return back()->with('status', 'Connected. From now on your customers get their receipts from '.$account['sender'].'. Check that the test message arrives on '.Phone::display($phone).'.');
    }

    public function removeShop(Request $request)
    {
        $agent = $this->agent($request);
        $agent->sms()->delete();
        AuditLog::record('shop.sms_removed', $agent);

        return back()->with('status', 'Your SMS account is disconnected and its keys are deleted.');
    }

    private function agent(Request $request): Agent
    {
        return $request->user()->agent()->firstOrFail();
    }

    private function number(Request $request, string $field): string
    {
        $typed = is_string($request->input($field)) ? $request->input($field) : null;

        return Phone::normalize($typed) ?? throw ValidationException::withMessages([$field => Phone::problem($typed)]);
    }

    /** @return Collection<string, int> how many texts were sent and failed today */
    private function today(?int $agent): Collection
    {
        return SmsLog::where('agent_id', $agent)->where('created_at', '>=', now('Africa/Nairobi')->startOfDay()->utc())->toBase()->selectRaw('status, count(*) total')->groupBy('status')->pluck('total', 'status');
    }
}
