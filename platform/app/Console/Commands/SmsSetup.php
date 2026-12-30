<?php

namespace App\Console\Commands;

use App\Services\SmsSender;
use App\Support\Phone;
use Illuminate\Console\Command;

class SmsSetup extends Command
{
    protected $signature = 'bingwa:sms-setup';

    protected $description = 'Connect Onfon Media SMS: asks for the keys, sends a test message, then saves them in .env';

    public function handle(SmsSender $sms): int
    {
        $this->line('Onfon Media gives you all of these for your SMS account.');
        $account = [
            'client_id' => trim((string) $this->ask('Client ID')),
            'key' => trim((string) $this->secret('API key (nothing shows while you type or paste)')),
            'access_key' => trim((string) $this->secret('Access key (leave empty if Onfon gave you none)')),
            'sender' => trim((string) $this->ask('Sender ID, exactly as approved')),
        ];
        $phone = Phone::normalize($this->ask('Your phone number, for a test message'));
        $problem = $phone ? $sms->connect($account, $phone) : 'That is not a Kenyan mobile number.';
        if ($problem) {
            $this->error("$problem Nothing was saved.");

            return self::FAILURE;
        }

        $this->info('Connected and saved. Check that the test message arrives on '.Phone::display($phone).'.');

        return self::SUCCESS;
    }
}
