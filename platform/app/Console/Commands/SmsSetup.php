<?php

namespace App\Console\Commands;

use App\Services\SmsSender;
use Illuminate\Console\Command;

class SmsSetup extends Command
{
    protected $signature = 'bingwa:sms-setup';

    protected $description = 'Connect Shanfix SMS: asks for the key, checks it, then saves it in .env';

    public function handle(SmsSender $sms): int
    {
        $this->line('Find these on the API page of your Shanfix SMS account.');
        $url = $this->choice('Which platform holds the account?', SmsSender::PLATFORMS, 0);
        $problem = $sms->connect([
            'url' => $url,
            'client_id' => trim((string) $this->ask('Client ID')),
            'key' => trim((string) $this->secret('API key (nothing shows while you type or paste)')),
            'sender' => trim((string) $this->ask('Sender ID, exactly as approved')),
        ]);
        if ($problem) {
            $this->error("$problem Nothing was saved.");

            return self::FAILURE;
        }

        $this->info('Connected. The account has '.number_format(cache('sms.balance')['units'] ?? 0).' units.');
        $this->line('Next: sign in as admin, open SMS, and send yourself a test message.');

        return self::SUCCESS;
    }
}
