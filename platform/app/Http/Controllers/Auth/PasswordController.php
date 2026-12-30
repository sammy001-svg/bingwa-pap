<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\OtpService;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    public function create()
    {
        return view('auth.forgot');
    }

    public function store(Request $request, OtpService $otp)
    {
        $request->merge(['phone' => Phone::normalize($request->string('phone'))]);
        $request->validate(['phone' => ['required']], ['phone.required' => 'Enter a Kenyan mobile number, such as 0712 345 678.']);
        $phone = $request->input('phone');

        $otp->throttle($phone, 'reset');
        $request->session()->put('pending_reset', $phone);

        // Staff passwords are changed on the server, so a stolen SIM cannot open the control room.
        $user = User::where('phone', $phone)->where('is_active', true)->first();
        if ($user && ! $user->role->isStaff()) {
            $otp->send($phone, 'reset', quiet: true);
        } else {
            Hash::make($phone); // Takes as long as making a real code.
        }

        return redirect()->route('password.edit');
    }

    public function edit(Request $request)
    {
        $phone = $request->session()->get('pending_reset');

        return $phone ? view('auth.reset', ['phone' => $phone]) : redirect()->route('password.request');
    }

    public function update(Request $request, OtpService $otp)
    {
        if (! $phone = $request->session()->get('pending_reset')) {
            return redirect()->route('password.request');
        }

        $request->validate([
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'confirmed', 'max:72', Password::min(8)->letters()->numbers()],
        ]);

        $user = User::where('phone', $phone)->where('is_active', true)->first();
        if (! $otp->verify($phone, 'reset', $request->string('code')) || ! $user || $user->role->isStaff()) {
            return back()->withErrors(['code' => 'That code is wrong or has expired.']);
        }

        DB::transaction(function () use ($user, $request) {
            $user->forceFill(['password' => (string) $request->input('password'), 'remember_token' => Str::random(60)])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            AuditLog::record('password.reset', $user, [], $user);
        });
        $request->session()->forget('pending_reset');

        return redirect()->route('login')->with('status', 'Password changed. Sign in with the new one.');
    }
}
