<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\OtpService;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    public function create()
    {
        return view('auth.login');
    }

    public function store(Request $request, OtpService $otp)
    {
        $request->validate(['phone' => ['required', 'string', 'max:30'], 'password' => ['required', 'string', 'max:200']]);
        $phone = Phone::normalize($request->input('phone')) ?? throw ValidationException::withMessages(['phone' => Phone::problem($request->input('phone'))]);
        $key = "login:$phone:".$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages(['phone' => "Too many tries. Wait $minutes min and try again."]);
        }

        $user = User::where('phone', $phone)->first();
        // Always run one hash check, so response time does not reveal which numbers have accounts.
        $valid = Hash::check((string) $request->input('password'), $user->password ?? self::dummyHash());

        if (! $user || ! $valid || ! $user->is_active) {
            RateLimiter::hit($key, 600);
            if ($user) {
                AuditLog::record('login.failed', $user);
            }
            throw ValidationException::withMessages(['phone' => 'The phone number or password is not correct.']);
        }

        RateLimiter::clear($key);

        if (! $user->role->needsLoginCode()) {
            return $this->complete($request, $user);
        }

        $otp->throttle($user->phone, 'login');
        $request->session()->put('pending_login', ['id' => $user->id, 'at' => now()->timestamp]);
        $otp->send($user->phone, 'login');

        return redirect()->route('login.code');
    }

    public function code(Request $request)
    {
        $user = $this->pendingUser($request);

        return $user
            ? view('auth.code', ['message' => OtpService::sentTo($user->phone), 'action' => route('login.verify'), 'back' => route('login')])
            : redirect()->route('login');
    }

    public function verify(Request $request, OtpService $otp)
    {
        if (! $user = $this->pendingUser($request)) {
            return redirect()->route('login');
        }

        $request->validate(['code' => ['required', 'digits:6']]);
        if (! $otp->verify($user->phone, 'login', $request->string('code'))) {
            return back()->withErrors(['code' => 'That code is wrong or has expired.']);
        }

        return $this->complete($request, $user);
    }

    public function destroy(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    private function complete(Request $request, User $user)
    {
        $request->session()->forget('pending_login');
        Auth::login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        AuditLog::record('login.succeeded', $user);

        return redirect()->intended(route($user->role->homeRoute()));
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get('pending_login');

        return $pending && $pending['at'] > now()->subMinutes(15)->timestamp
            ? User::where('is_active', true)->find($pending['id'])
            : null;
    }

    private static function dummyHash(): string
    {
        return cache()->rememberForever('login.dummy_hash', fn () => Hash::make(bin2hex(random_bytes(16))));
    }
}
