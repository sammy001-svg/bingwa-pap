<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\OtpService;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/** The account is only created after the phone number is proven, so nobody can reserve another person's number. */
class RegisterController extends Controller
{
    public function create(Request $request)
    {
        return view('auth.register', ['type' => $request->query('type') === 'agent' ? 'agent' : 'customer']);
    }

    public function store(Request $request, OtpService $otp)
    {
        $request->merge(['phone' => Phone::normalize($request->string('phone'))]);
        $data = $request->validate([
            'type' => ['required', 'in:customer,agent'],
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'unique:users,phone'],
            'shop_name' => ['required_if:type,agent', 'nullable', 'string', 'max:100'],
            'town' => ['required_if:type,agent', 'nullable', 'string', 'max:100'],
            'password' => ['required', 'confirmed', 'max:72', Password::min(8)->letters()->numbers()],
        ], [
            'phone.required' => 'Enter a Kenyan mobile number, such as 0712 345 678.',
            'phone.unique' => 'This number already has an account. Sign in instead.',
            'shop_name.required_if' => 'Enter your shop name.',
            'town.required_if' => 'Enter your town.',
        ]);

        $otp->throttle($data['phone'], 'register');
        $data['password'] = Hash::make($data['password']);
        $request->session()->put('pending_registration', $data);
        $otp->send($data['phone'], 'register');

        return redirect()->route('register.code');
    }

    public function code(Request $request)
    {
        $data = $request->session()->get('pending_registration');

        return $data
            ? view('auth.code', ['message' => OtpService::sentTo($data['phone']), 'action' => route('register.verify'), 'back' => route('register')])
            : redirect()->route('register');
    }

    public function verify(Request $request, OtpService $otp)
    {
        $data = $request->session()->get('pending_registration');
        if (! $data) {
            return redirect()->route('register');
        }

        $request->validate(['code' => ['required', 'digits:6']]);
        if (! $otp->verify($data['phone'], 'register', $request->string('code'))) {
            return back()->withErrors(['code' => 'That code is wrong or has expired.']);
        }

        if (User::where('phone', $data['phone'])->exists()) {
            $request->session()->forget('pending_registration');

            return redirect()->route('login')->withErrors(['phone' => 'This number already has an account. Sign in instead.']);
        }

        $user = DB::transaction(function () use ($data) {
            $user = new User(['name' => $data['name'], 'phone' => $data['phone'], 'password' => $data['password']]);
            $user->forceFill(['role' => Role::from($data['type']), 'phone_verified_at' => now(), 'last_login_at' => now()])->save();

            if ($user->role === Role::Agent) {
                $agent = new Agent(['shop_name' => $data['shop_name'], 'town' => $data['town']]);
                $agent->user()->associate($user)->save();
            }

            AuditLog::record('account.created', $user, ['role' => $user->role->value], $user);

            return $user;
        });

        $request->session()->forget('pending_registration');
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route($user->role->homeRoute());
    }
}
