<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\Device;
use App\Models\Payment;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TokenService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use RuntimeException;

/** Fills the practice shop with a month of invented sales, so the dashboards can be judged. Local only. */
class PracticeHistorySeeder extends Seeder
{
    public int $days = 60;

    public function run(OrderService $orders, TokenService $tokens): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Practice sales must never be created on a live site.');
        }
        $shop = Agent::where('shop_name', 'Amani Airtime')->firstOrFail();
        if (Payment::where('agent_id', $shop->id)->where('receipt', 'like', 'DEMO%')->exists()) {
            return;
        }

        mt_srand(7);
        $wasOn = $shop->selling_on;
        $shop->forceFill(['selling_on' => true])->save();
        $device = Device::firstOrNew(['agent_id' => $shop->id, 'name' => 'Practice phone']);
        $device->forceFill(['agent_id' => $shop->id, 'name' => 'Practice phone', 'token_hash' => $device->token_hash ?? hash('sha256', random_bytes(32))])->save();
        $names = ['JANE WANJIKU', 'PETER OTIENO', 'MARY AKINYI', 'JOHN KAMAU', 'GRACE MUTHONI', 'ALI HASSAN', 'FAITH CHEBET', 'SAMUEL KIPROTICH', 'LUCY NJERI', 'DAVID MWANGI', 'AMINA YUSUF', 'BRIAN ODHIAMBO'];
        $real = Carbon::now();
        $n = 0;

        try {
            Carbon::setTestNow($real->copy()->subDays($this->days));
            $tokens->adjust($shop, 1500, 'Practice history', User::where('role', 'admin')->firstOrFail());
            for ($day = $this->days - 1; $day >= 0; $day--) {
                $date = $real->copy()->timezone('Africa/Nairobi')->subDays($day)->startOfDay();
                $count = 8 + intdiv($this->days - 1 - $day, 6) + mt_rand(0, 6) + ($date->isWeekend() ? 5 : 0);
                $times = array_map(fn () => $date->copy()->addMinutes(mt_rand(390, 1320)), range(1, $count));
                sort($times);
                foreach ($times as $time) {
                    if ($time->gte($real)) {
                        continue;
                    }
                    Carbon::setTestNow($time->copy()->utc());
                    $who = min(mt_rand(0, 11), mt_rand(0, 11));
                    $phone = '07005551'.str_pad((string) ($who + 20), 2, '0', STR_PAD_LEFT);
                    $price = [20, 20, 20, 25, 25, 50, 55, 55][mt_rand(0, 7)];
                    $code = 'DEMO'.str_pad((string) ++$n, 6, '0', STR_PAD_LEFT);
                    $orders->receive($shop, 'MPESA', "$code Confirmed. on {$time->format('j/n/y \a\t g:i A')} Ksh$price.00 received from {$names[$who]} $phone. Account Number $phone New Utility balance is Ksh1.00.", $device);
                    if ($order = $orders->claim($device)) {
                        $fails = mt_rand(1, 100) <= 4;
                        $orders->report($device, $order->id, $order->attempt, $fails ? 'failed' : 'delivered', $fails ? 'Safaricom said: customer already bought this offer today' : null);
                        if ($fails && $day > 0) {
                            $orders->settle($shop, $order->id, 'refunded');
                        }
                    }
                }
            }
        } finally {
            Carbon::setTestNow();
            $shop->refresh()->forceFill(['selling_on' => $wasOn])->save();
        }
    }
}
