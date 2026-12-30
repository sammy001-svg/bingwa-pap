<?php

namespace Database\Seeders;

use App\Enums\AgentStatus;
use App\Enums\Role;
use App\Models\Agent;
use App\Models\Bundle;
use App\Models\Offer;
use App\Models\Setting;
use App\Models\TokenPackage;
use App\Models\User;
use App\Services\TokenService;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Practice accounts for a developer's own computer. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Practice accounts must never be created on a live site.');
        }

        $this->user('254700555100', 'Demo Admin', Role::Admin);
        $this->user('254700555101', 'Demo Support', Role::Support);
        $this->user('254700555102', 'Demo Finance', Role::Finance);
        $this->user('254700555120', 'Demo Customer', Role::Customer);
        $amani = $this->shop($this->user('254700555107', 'Demo Agent', Role::Agent), 'Amani Airtime', 'Nakuru', AgentStatus::Approved);
        $this->shop($this->user('254700555181', 'Demo New Agent', Role::Agent), 'Pwani Top Up', 'Mombasa', AgentStatus::Pending);

        $amani->forceFill(['pay_number' => '555000'])->save();
        app(TokenService::class)->welcome($amani);
        Setting::firstOrCreate(['name' => 'company_pay_number'], ['value' => '555999']);
        foreach ([[50, 50], [200, 180], [1000, 800]] as [$tokens, $price]) {
            TokenPackage::firstOrCreate(['tokens' => $tokens], ['price_cents' => $price * 100, 'is_active' => true]);
        }
        // Samples only. The names, prices and menu steps are stand-ins, not Safaricom's real list.
        $samples = [
            ['data', '1GB', '1 hour', 20], ['data', '250MB', '24 hours', 25], ['data', '1.25GB', 'until midnight', 55], ['data', '350MB', '7 days', 50],
            ['minutes', '45 minutes', '3 hours', 22], ['minutes', '50 minutes', 'until midnight', 51],
            ['sms', '20 SMS', '24 hours', 5], ['sms', '200 SMS', '24 hours', 10], ['sms', '1000 SMS', '7 days', 30],
        ];
        foreach ($samples as [$kind, $name, $validity, $price]) {
            $bundle = Bundle::firstOrCreate(compact('name', 'validity'), ['kind' => $kind, 'menu_steps' => ['PRACTICE ONLY']]);
            if (! $amani->offers()->where('bundle_id', $bundle->id)->exists()) {
                Offer::make(['bundle_id' => $bundle->id, 'price_cents' => $price * 100])->forceFill(['agent_id' => $amani->id])->save();
            }
        }
    }

    private function user(string $phone, string $name, Role $role): User
    {
        $user = User::firstOrNew(['phone' => $phone]);
        $user->forceFill(['name' => $name, 'role' => $role, 'password' => 'demo-pass-2026', 'phone_verified_at' => now()])->save();

        return $user;
    }

    private function shop(User $user, string $name, string $town, AgentStatus $status): Agent
    {
        $agent = Agent::firstOrNew(['user_id' => $user->id]);
        $agent->forceFill(['user_id' => $user->id, 'shop_name' => $name, 'town' => $town, 'status' => $status])->save();

        return $agent;
    }
}
