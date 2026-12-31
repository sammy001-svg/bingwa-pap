<?php

namespace App\Services;

use App\Models\OtpCode;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class OtpService
{
    public const MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private SmsSender $sms) {}

    /** Counts against the number whether or not a code goes out, so limits reveal nothing. */
    public function throttle(string $phone, string $purpose): void
    {
        $key = "otp:$purpose:$phone";

        if (RateLimiter::tooManyAttempts($key, 4)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages([
                'phone' => "Too many codes requested for this number. Try again in $minutes min.",
            ]);
        }

        // One connection asking for codes for many numbers is spending our SMS money. Generous, because a mobile network
        // puts thousands of phones behind one address. Whoever signs in has already given the right password.
        if ($purpose !== 'login') {
            $from = 'otp-from:'.request()->ip();
            if (RateLimiter::tooManyAttempts($from, 200)) {
                throw ValidationException::withMessages(['phone' => 'Too many codes requested from this connection. Try again in an hour.']);
            }
            RateLimiter::hit($from, 3600);
        }
        RateLimiter::hit($key, 900);
    }

    /** Takes back one count, for a code that never left. Only for the installer: anywhere else it would show who has an account. */
    public function uncount(string $phone, string $purpose): void
    {
        RateLimiter::decrement("otp:$purpose:$phone", 900);
        RateLimiter::decrement('otp-from:'.request()->ip(), 3600);
    }

    /** Quiet sends after the page has loaded and hides failures, so neither time nor errors reveal who has an account. */
    public function send(string $phone, string $purpose, bool $quiet = false): void
    {
        [$code, $text] = $this->issue($phone, $purpose);

        if ($quiet) {
            defer(fn () => rescue(fn () => $this->sms->send($phone, $text)));
        } else {
            try {
                $this->sms->send($phone, $text);
            } catch (NumberRefused) {
                throw ValidationException::withMessages(['phone' => 'We cannot send a code to '.Phone::display($phone).'. Check every digit of the number and try again.']);
            } catch (SmsFailed $e) {
                report($e);
                if ($e instanceof SmsDelayed && $e->slow) {
                    session()->flash('status', 'The SMS service is slow just now. Your code can take a few minutes. If nothing comes, start again.');

                    return;
                }
                throw ValidationException::withMessages(['phone' => 'We could not send your code just now. Please try again in a few minutes.']);
            }
        }

        if (app()->environment('local')) {
            session()->flash('dev_code', $code);
        }
    }

    /** Makes a new code and the words to send with it. Older codes stop working. @return array{0: string, 1: string} */
    public function issue(string $phone, string $purpose): array
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($phone, $purpose, $code) {
            OtpCode::where(compact('phone', 'purpose'))->delete();
            OtpCode::create([
                'phone' => $phone,
                'purpose' => $purpose,
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes(self::MINUTES),
            ]);
        });

        $text = "Your Bingwa Pap code is $code. It expires in ".self::MINUTES.' minutes. Never share it with anyone.';

        return [$code, $text];
    }

    /** The row lock makes a code single-use and the attempt limit exact. */
    public function verify(string $phone, string $purpose, string $code): bool
    {
        return DB::transaction(function () use ($phone, $purpose, $code) {
            $otp = OtpCode::where(compact('phone', 'purpose'))->whereNull('used_at')->lockForUpdate()->latest('id')->first();

            if (! $otp || $otp->expires_at->isPast() || $otp->attempts >= self::MAX_ATTEMPTS) {
                return false;
            }

            $otp->increment('attempts');

            if (! Hash::check($code, $otp->code_hash)) {
                return false;
            }

            return $otp->forceFill(['used_at' => now()])->save();
        });
    }

    public static function sentTo(string $phone): string
    {
        return 'Enter the 6-digit code for '.Phone::masked($phone).'.';
    }
}
