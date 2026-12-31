<?php

namespace App\Console\Commands;

use App\Services\SmsFailed;
use App\Services\SmsSender;
use App\Support\Phone;
use Illuminate\Console\Command;

class SmsTest extends Command
{
    protected $signature = 'bingwa:sms-test {phone}';

    protected $description = 'Send one test message through the SMS provider in .env';

    public function handle(SmsSender $sms): int
    {
        if (! $phone = Phone::normalize($this->argument('phone'))) {
            $this->error('Use a Kenyan mobile number.');

            return self::FAILURE;
        }
        if (! config('services.sms.url')) {
            $this->error('Fill in the SMS_ lines in .env first.');

            return self::FAILURE;
        }

        try {
            $sms->send($phone, 'Bingwa Pap test message. Sign-in codes will arrive like this.');
        } catch (SmsFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('The provider accepted it. Check that it arrives on '.Phone::display($phone).'.');

        return self::SUCCESS;
    }
}
