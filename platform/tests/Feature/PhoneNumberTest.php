<?php

namespace Tests\Feature;

use App\Models\OtpCode;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\SmsDelayed;
use App\Services\SmsFailed;
use App\Services\SmsSender;
use App\Support\Phone;
use Database\Seeders\DatabaseSeeder;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request as Psr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FakesOnfon;
use Tests\TestCase;

class PhoneNumberTest extends TestCase
{
    use FakesOnfon, RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function spellings(): array
    {
        $ways = ['+254712345678', '254712345678', '0712345678', '712345678', '+254 712 345 678', '+254 0712 345 678', '2540712345678', '00254712345678', '+254-(0)712-345-678',
            '(+254) 712 345678', '0712.345.678', '0712/345/678', 'tel:+254712345678', " 0712\u{00A0}345\u{00A0}678 ", "\u{202A}+254712345678\u{202C}", "0712\u{2011}345\u{2011}678"];

        return array_combine(array_map(fn ($way) => json_encode($way), $ways), array_map(fn ($way) => [$way], $ways));
    }

    #[DataProvider('spellings')]
    public function test_a_code_reaches_the_number_however_it_is_typed(string $typed): void
    {
        $this->connected();
        $this->onfon();
        $this->post('/register', ['name' => 'Asha', 'shop_name' => 'Duka', 'town' => 'Thika', 'phone' => $typed, 'password' => 'safe-pass-1', 'password_confirmation' => 'safe-pass-1'])->assertSessionHasNoErrors()->assertRedirect('/register/code');
        $this->assertSame(['254712345678'], array_column($this->sentTexts(), 'to'));
        $this->assertSame('sent', SmsLog::sole()->status);
    }

    public function test_numbers_that_start_with_01_and_1_work_too(): void
    {
        foreach (['0112345678', '112345678', '+254112345678', '+254 0112 345 678'] as $typed) {
            $this->assertSame('254112345678', Phone::normalize($typed));
        }
    }

    public function test_a_wrong_number_stays_in_the_form_with_words_that_help(): void
    {
        foreach ([
            '071234567' => 'That number has 1 digit too few. Type it like 0712 345 678 or +254 712 345 678.',
            '+254 712 345 67 89' => 'That number has 1 digit too many. Type it like 0712 345 678 or +254 712 345 678.',
            '0712 345' => 'That number has 3 digits too few. Type it like 0712 345 678 or +254 712 345 678.',
            '+255 712 345 678' => 'Only Kenyan mobile numbers work here, such as 0712 345 678 or +254 712 345 678.',
            '0612345678' => 'Enter a Kenyan mobile number, such as 0712 345 678 or +254 712 345 678.',
            'my number' => 'Enter a Kenyan mobile number, such as 0712 345 678 or +254 712 345 678.',
            '0712345678 / 0722345678' => 'Enter a Kenyan mobile number, such as 0712 345 678 or +254 712 345 678.',
        ] as $typed => $why) {
            $this->assertNull(Phone::normalize((string) $typed));
            foreach (['/register' => ['name' => 'Asha', 'shop_name' => 'Duka', 'town' => 'Thika', 'password' => 'safe-pass-1', 'password_confirmation' => 'safe-pass-1'], '/forgot-password' => [], '/login' => ['password' => 'x']] as $page => $rest) {
                $this->post($page, ['phone' => $typed] + $rest)->assertSessionHasErrors(['phone' => $why])->assertSessionHasInput('phone', (string) $typed);
            }
        }
        $this->post('/register', ['phone' => ['x']])->assertSessionHasErrors('phone');
        $this->post('/forgot-password')->assertSessionHasErrors('phone');
        $this->assertSame(0, SmsLog::count());
    }

    /** The line breaks before our text has left, or after it. */
    private static function cut(bool $left): \Closure
    {
        $ask = new Psr('POST', 'https://x.test');

        return fn () => throw new ConnectionException('cut', 0, $left ? new NetworkTimeoutException('cut', $ask) : new ConnectException('cut', $ask));
    }

    /** @return array{string, int} how it ended, and how often it was tried */
    private function tries(string $kind, \Closure ...$answers): array
    {
        $n = 0;
        Http::swap(new Factory);
        $this->onfon(function () use (&$n, $answers) {
            return ($answers[$n++] ?? end($answers))();
        });
        try {
            app(SmsSender::class)->send('0712345678', 'x', $kind);
        } catch (SmsFailed $e) {
            return [$e instanceof SmsDelayed ? 'delayed' : 'failed', $n];
        }

        return ['sent', $n];
    }

    public function test_a_short_break_of_the_service_does_not_lose_the_text(): void
    {
        $this->connected();
        $ok = fn () => self::accepted();
        $busy = fn () => Http::response('', 503);
        $broken = fn () => Http::response('', 500);
        $this->assertSame(['sent', 3], $this->tries('receipt', self::cut(false), $busy, $ok));
        $this->assertSame(['delayed', 3], $this->tries('receipt', $busy));
        // It may have left, so only a code goes out again. A receipt or notice never arrives twice.
        $this->assertSame(['sent', 3], $this->tries('code', self::cut(true), $broken, $ok));
        $this->assertSame(['delayed', 1], $this->tries('receipt', self::cut(true), $ok));
        $this->assertSame(['delayed', 1], $this->tries('notice', $broken, $ok));
        // Trying again cannot help here.
        $this->assertSame(['failed', 1], $this->tries('code', fn () => self::refused('021', 'Insufficient credits'), $ok));
        $this->assertSame(['failed', 1], $this->tries('code', fn () => self::stranger(), $ok));
        Sleep::assertSleptTimes(0);
        $this->assertSame(7, SmsLog::count(), 'One line in the log for each text, not for each try.');
    }

    public function test_a_refused_number_is_tried_once_more_in_its_local_form(): void
    {
        $this->connected();
        $no = fn () => self::refused('013', 'Invalid mobile numbers');
        $this->assertSame(['sent', 2], $this->tries('code', $no, fn () => self::accepted()));
        $this->assertSame(['254712345678', '0712345678'], array_column($this->sentTexts(), 'to'));
        $this->assertSame(['254712345678', 'sent'], [SmsLog::sole()->phone, SmsLog::sole()->status]);
        $this->assertSame(['failed', 2], $this->tries('code', $no));
    }

    public function test_when_the_answer_is_slow_the_person_can_still_type_the_code(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->connected();
        $this->onfon(self::cut(true));
        $agent = User::where('phone', '254700555107')->firstOrFail();
        $this->followingRedirects()->post('/login', ['phone' => '+254 0700 555 107', 'password' => 'demo-pass-2026'])->assertOk()->assertSee('Enter the 6-digit code')->assertSee('can take a few minutes');
        $this->assertGuest();
        $this->assertSame(1, OtpCode::where('phone', $agent->phone)->count());
    }
}
