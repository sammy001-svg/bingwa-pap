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
    private const SHOP = ['shop_name' => ['required', 'string', 'max:100'], 'town' => ['required', 'string', 'max:100']];

    private const SHOP_WORDS = ['shop_name.required' => 'Enter your shop name.', 'town.required' => 'Enter your town.'];

    public function create()
    {
        return view('auth.register');
    }

    public function store(Request $request, OtpService $otp)
    {
        Phone::tidy($request, 'phone');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['bail', 'required', Phone::rule(), 'unique:users,phone'],
            'password' => ['required', 'confirmed', 'max:72', Password::min(8)->letters()->numbers()],
        ] + self::SHOP, [
            'phone.required' => Phone::problem(null),
            'phone.unique' => 'This number already has an account. Sign in instead.',
        ] + self::SHOP_WORDS);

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
        // Somebody who was halfway when the site was updated may not have been asked for a shop yet.
        if (! isset($data['shop_name'])) {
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
            $user->forceFill(['phone_verified_at' => now(), 'last_login_at' => now()]);
            $this->giveShop($user, $data);
            AuditLog::record('account.created', $user, ['role' => $user->role->value], $user);

            return $user;
        });

        $request->session()->forget('pending_registration');
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route($user->role->homeRoute());
    }

    /** People could once sign up as a customer, and many sellers did so by mistake. Their account only lacks a shop. */
    public function shop(Request $request)
    {
        return $request->user()->role === Role::Customer
            ? view('auth.shop')
            : redirect()->route($request->user()->role->homeRoute());
    }

    public function openShop(Request $request)
    {
        $data = $request->validate(self::SHOP, self::SHOP_WORDS);
        $user = DB::transaction(function () use ($request, $data) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            if ($user->role === Role::Customer) {
                $this->giveShop($user, $data);
                AuditLog::record('shop.opened', $user->agent, ['shop' => $data['shop_name']], $user);
            }

            return $user;
        });

        return redirect()->route($user->role->homeRoute());
    }

    /** The shop waits for our team, but its owner can sign in and set everything up at once. */
    private function giveShop(User $user, array $data): void
    {
        $user->forceFill(['role' => Role::Agent])->save();
        $agent = new Agent(['shop_name' => $data['shop_name'], 'town' => $data['town']]);
        $agent->user()->associate($user)->save();
    }
}
