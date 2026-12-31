<?php

namespace Tests;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Answers in the shapes that Onfon Media really gives. */
trait FakesOnfon
{
    /** @param  array<string, mixed>  $change */
    protected function connected(array $change = []): void
    {
        config(['services.onfon' => $change + ['client_id' => 'client', 'key' => 'secret-key', 'access_key' => null, 'sender' => 'BingwaPap', 'daily_limit' => 100]]);
    }

    /** Onfon accepts everything, unless told otherwise. */
    protected function onfon(?Closure $send = null, ?Closure $balance = null): void
    {
        Sleep::fake();
        Http::fake([
            'api.onfonmedia.co.ke/v1/sms/SendBulkSMS' => $send ?? fn () => self::accepted(),
            'api.onfonmedia.co.ke/v1/sms/Balance*' => $balance ?? fn () => self::credit('KSh1,234.5600'),
        ]);
    }

    protected static function accepted(): PromiseInterface
    {
        return Http::response(['ErrorCode' => 0, 'ErrorDescription' => 'Success', 'Data' => [['MessageErrorCode' => 0, 'MessageErrorDescription' => 'Success', 'MobileNumber' => '254712345678', 'MessageId' => '4fd1-9ab', 'Custom' => '']]]);
    }

    /** The whole request can look fine while the message is refused. */
    protected static function refused(int|string $code, string $why, int $status = 200): PromiseInterface
    {
        return Http::response(['ErrorCode' => $status === 200 ? 0 : $status, 'ErrorDescription' => $status === 200 ? 'Success' : 'null', 'Data' => [['MessageErrorCode' => $code, 'MessageErrorDescription' => $why, 'MobileNumber' => '', 'MessageId' => '', 'Custom' => '']]], $status);
    }

    /** What Onfon answers to a wrong client ID or key. */
    protected static function stranger(): PromiseInterface
    {
        return self::refused('401', 'Authentication failure for username:client', 500);
    }

    protected static function credit(mixed $money): PromiseInterface
    {
        return Http::response(['ErrorCode' => 0, 'ErrorDescription' => 'Success', 'Data' => [['PluginType' => 'SMS', 'Credits' => $money]]]);
    }

    /** @return list<array{to: string, text: string, sender: string}> the texts that Onfon was asked to send, oldest first */
    protected function sentTexts(): array
    {
        return Http::recorded(fn ($r) => str_ends_with($r->url(), '/SendBulkSMS'))
            ->map(fn ($pair) => ['to' => $pair[0]['MessageParameters'][0]['Number'], 'text' => $pair[0]['MessageParameters'][0]['Text'], 'sender' => $pair[0]['SenderId']])->values()->all();
    }
}
