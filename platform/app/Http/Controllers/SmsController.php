<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Services\SmsFailed;
use App\Services\SmsSender;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SmsController extends Controller
{
    public function show(SmsSender $sms)
    {
        $today = SmsLog::where('created_at', '>=', now('Africa/Nairobi')->startOfDay()->utc())->toBase()->selectRaw('status, count(*) total')->groupBy('status')->pluck('total', 'status');

        return view('admin.sms', [
            'ready' => $sms->ready(),
            'balance' => cache()->remember('sms.balance', 60, fn () => $sms->balance()),
            'today' => $today,
            'notices' => Setting::read('sms_agent_notices') === '1',
            'receiptsBy' => Setting::read('receipts_by'),
            'logs' => SmsLog::latest('id')->paginate(25),
        ]);
    }

    public function settings(Request $request)
    {
        $data = $request->validate(['receipts_by' => ['required', 'in:phone,shanfix,none']]);
        $data['sms_agent_notices'] = $request->boolean('sms_agent_notices') ? '1' : '0';
        foreach ($data as $name => $value) {
            Setting::updateOrCreate(['name' => $name], ['value' => $value]);
        }
        AuditLog::record('sms.settings', null, $data);

        return back()->with('status', 'SMS settings saved.');
    }

    /** Connects or changes the Shanfix account. The saved key is never shown again. */
    public function account(Request $request, SmsSender $sms)
    {
        $data = $request->validate([
            'url' => ['required', Rule::in(SmsSender::PLATFORMS)],
            'client_id' => ['required', 'string', 'max:200'],
            'api_key' => [config('services.shanfix.key') ? 'nullable' : 'required', 'string', 'max:200'],
            'sender' => ['required', 'string', 'max:11'],
            'test_phone' => ['required', 'string', 'max:20'],
        ]);
        if (! $phone = Phone::normalize($data['test_phone'])) {
            return back()->withErrors(['test_phone' => 'Enter a Kenyan mobile number, such as 0712 345 678.'])->withInput($request->except('api_key'));
        }
        // A saved key belongs to one platform and must never be sent to the other.
        if (empty($data['api_key']) && $data['url'] !== config('services.shanfix.url')) {
            return back()->withErrors(['api_key' => 'Enter the API key of that platform.'])->withInput($request->except('api_key'));
        }

        $problem = $sms->connect(['url' => $data['url'], 'client_id' => trim($data['client_id']), 'key' => trim($data['api_key'] ?? '') ?: config('services.shanfix.key'), 'sender' => trim($data['sender'])], $phone);
        if ($problem) {
            return back()->withErrors(['api_key' => "$problem Nothing was changed."])->withInput($request->except('api_key'));
        }
        AuditLog::record('sms.account', null, ['platform' => $data['url'], 'sender' => trim($data['sender']), 'new key' => empty($data['api_key']) ? 'no' : 'yes']);

        return back()->with('status', 'Connected and saved. Check that the test message arrives on '.Phone::display($phone).'.');
    }

    public function test(Request $request, SmsSender $sms)
    {
        $phone = Phone::normalize($request->input('phone'));
        if (! $phone) {
            return back()->withErrors(['phone' => 'Enter a Kenyan mobile number, such as 0712 345 678.'])->withInput();
        }

        try {
            $sms->send($phone, 'Bingwa Pap test message. Your SMS system is working.', 'test', real: true);
        } catch (SmsFailed $e) {
            return back()->withErrors(['phone' => 'Not sent. '.$e->getMessage()])->withInput();
        } finally {
            cache()->forget('sms.balance');
        }
        AuditLog::record('sms.test');

        return back()->with('status', 'Shanfix SMS accepted the message. Check that it arrives on '.Phone::display($phone).'.');
    }
}
