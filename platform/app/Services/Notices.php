<?php

namespace App\Services;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\Device;
use App\Models\Setting;
use App\Models\SmsAccount;
use App\Models\TokenPurchase;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Texts that nobody is waiting for. They go after the work is saved and the page has loaded, and a failure never undoes anything. */
class Notices
{
    public function __construct(private SmsSender $sms) {}

    public function agentStatus(Agent $agent): void
    {
        $this->toAgent($agent, match ($agent->status) {
            AgentStatus::Approved => "Bingwa Pap: $agent->shop_name is approved. ".($agent->setupLeft() ? 'Sign in to finish setting up your shop.' : 'Sign in and switch on selling.'),
            AgentStatus::Rejected => "Bingwa Pap: we could not approve $agent->shop_name. Contact our team for help.",
            AgentStatus::Suspended => "Bingwa Pap: $agent->shop_name is suspended and cannot sell. Contact our team for help.",
            AgentStatus::Pending => null,
        });
    }

    /** After a delivery that cost $cost tokens: one text when few are left, and one when there are not enough. */
    public function tokenBalance(Agent $agent, int $cost): void
    {
        $crossed = fn (int $line) => $agent->tokens < $line && $agent->tokens + $cost >= $line;
        $this->toAgent($agent, match (true) {
            $crossed($cost) => 'Bingwa Pap: you have '.($agent->tokens > 0 ? "only $agent->tokens" : 'no').' tokens left, so new orders are waiting. Buy tokens in the portal to continue.',
            $crossed(10 * $cost) => "Bingwa Pap: only $agent->tokens tokens left. Buy more in the portal so your orders keep going.",
            default => null,
        });
    }

    /** Two hours before the end of a plan, and at the end. */
    public function planEnding(Agent $agent, bool $ended): void
    {
        $at = $agent->unlimited_until->timezone('Africa/Nairobi')->format('H:i');
        $left = $agent->tokens >= $agent->orderCost() ? number_format($agent->tokens) : null;
        $this->toAgent($agent, $ended
            ? 'Bingwa Pap: your unlimited plan has ended. '.($left ? "Orders now use your $left tokens." : 'You have no tokens, so new orders wait.').' Buy a plan or tokens in the portal.'
            : "Bingwa Pap: your unlimited plan ends at $at. ".($left ? "Orders then use your $left tokens." : 'New orders then wait.').' Buy more days in the portal to go on.');
    }

    public function lineEmpty(Agent $agent): void
    {
        $this->toAgent($agent, 'Bingwa Pap: selling is paused because your Bingwa line has no airtime. Top it up, then switch selling on. Waiting orders will continue.');
    }

    /** Why is what the phone itself last said, if it could still say it. */
    public function phoneQuiet(Agent $agent, ?string $trouble): void
    {
        [, $why, $do] = Device::TROUBLES[$trouble] ?? [null, 'it has been silent for '.PhoneWatch::QUIET_MINUTES.' minutes', 'Check its power and internet, then open Pap Seller.'];
        $this->toAgent($agent, "Bingwa Pap: your selling phone is not sending bundles because $why. $do");
    }

    /** At most one text in 15 minutes, however many payments are waiting. */
    public function orderWaiting(Agent $agent): void
    {
        if (cache()->add("notice:waiting:$agent->id", 1, 900)) {
            $this->toAgent($agent, 'Bingwa Pap: a payment needs you before the bundle can go. Open Orders in the portal.');
        }
    }

    public function tokenPayment(TokenPurchase $purchase, bool $approved): void
    {
        $agent = $purchase->agent()->firstOrFail();
        $this->toAgent($agent, $approved
            ? 'Bingwa Pap: you bought '.$purchase->words().' for '.Money::kes($purchase->price_cents).($purchase->receipt ? ", M-Pesa $purchase->receipt" : '').'. '.($purchase->days ? 'It runs until '.$agent->planEnds() : 'Your balance is '.number_format($agent->tokens).' tokens').'. Thank you.'
            : "Bingwa Pap: we could not find payment $purchase->receipt. Check the M-Pesa code and send it again.");
    }

    /** From the shop's own account, or from ours when there is none. */
    public function receipt(string $phone, string $text, ?SmsAccount $shop = null): void
    {
        $this->later($phone, $text, 'receipt', $shop);
    }

    private function toAgent(Agent $agent, ?string $text): void
    {
        if ($text && Setting::read('sms_agent_notices') === '1') {
            $this->later($agent->user->phone, $text, 'notice');
        }
    }

    private function later(string $phone, string $text, string $kind, ?SmsAccount $shop = null): void
    {
        DB::afterCommit(fn () => defer(fn () => rescue(fn () => $this->sms->send($phone, $text, $kind, shop: $shop)))->always());
    }
}
