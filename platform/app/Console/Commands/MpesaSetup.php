<?php

namespace App\Console\Commands;

use App\Services\MpesaPush;
use Illuminate\Console\Command;

class MpesaSetup extends Command
{
    protected $signature = 'bingwa:mpesa-setup';

    protected $description = 'Connect M-Pesa prompts for token sales: asks for the Daraja keys, checks them, then saves them in .env';

    public function handle(MpesaPush $mpesa): int
    {
        $this->line('Find these at developer.safaricom.co.ke, in your live app. Safaricom sends the passkey when the app goes live.');
        $live = $this->choice('Which keys are these?', ['live', 'sandbox'], 0) === 'live';
        $type = $this->choice('Agents pay for tokens to a', ['paybill', 'till'], 0);
        $problem = $mpesa->connect([
            'live' => $live,
            'type' => $type,
            'shortcode' => trim((string) $this->ask($type === 'till' ? 'Store or head office number (from the Daraja email, not the Till number)' : 'Paybill number')),
            'till' => $type === 'till' ? trim((string) $this->ask('Till number that customers see')) : null,
            'key' => trim((string) $this->secret('Consumer key (nothing shows while you type or paste)')),
            'secret' => trim((string) $this->secret('Consumer secret')),
            'passkey' => trim((string) $this->secret('Passkey')),
        ]);
        if ($problem) {
            $this->error("$problem Nothing was saved.");

            return self::FAILURE;
        }

        $this->info('M-Pesa accepted the key and secret, and they are saved.');
        $this->line('The passkey is only proved by a real payment. Next: sign in as an agent and buy the smallest token package.');
        if (! MpesaPush::reachable()) {
            $this->warn('Prompts will be refused on this computer, because M-Pesa needs a site with an https address. Do this on the live site.');
        }

        return self::SUCCESS;
    }
}
