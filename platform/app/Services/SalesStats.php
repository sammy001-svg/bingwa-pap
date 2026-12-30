<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Figures for one shop, or for every shop when no agent is given. Days are Nairobi days. */
class SalesStats
{
    public const RANGES = ['today' => 'Today', '7' => '7 days', '30' => '30 days'];

    // Kenya has no daylight saving, so a fixed shift is exact and needs no database time zone tables.
    private const LOCAL = 'date_add(orders.delivered_at, interval 3 hour)';

    public readonly string $range;

    private int $days;

    private Carbon $start;

    public function __construct(private ?int $agentId = null, ?string $range = null)
    {
        $this->range = array_key_exists((string) $range, self::RANGES) ? (string) $range : '7';
        $this->days = $this->range === 'today' ? 1 : (int) $this->range;
        $this->start = Carbon::now('Africa/Nairobi')->startOfDay()->subDays($this->days - 1)->utc();
    }

    private function delivered(Carbon $from, Carbon $to): Builder
    {
        return Order::query()->join('payments', 'payments.id', '=', 'orders.payment_id')
            ->when($this->agentId, fn ($q) => $q->where('orders.agent_id', $this->agentId))
            ->where('orders.status', OrderStatus::Delivered)
            ->whereBetween('orders.delivered_at', [$from, $to]);
    }

    private function totals(Carbon $from, Carbon $to): array
    {
        $row = $this->delivered($from, $to)->toBase()
            ->selectRaw('count(*) orders, coalesce(sum(payments.amount_cents), 0) cents, count(distinct coalesce(payments.payer_phone, orders.recipient)) customers, count(distinct orders.agent_id) shops')->first();
        $lost = Order::when($this->agentId, fn ($q) => $q->where('agent_id', $this->agentId))
            ->whereIn('status', [OrderStatus::Failed, OrderStatus::Refunded])->whereBetween('created_at', [$from, $to])->count();
        $closed = $row->orders + $lost;

        return ['orders' => (int) $row->orders, 'cents' => (int) $row->cents, 'customers' => (int) $row->customers, 'shops' => (int) $row->shops, 'success' => $closed ? round(100 * $row->orders / $closed, 1) : null];
    }

    /** This period, with the change from the same length of time just before it. */
    public function summary(): array
    {
        $now = Carbon::now();
        $current = $this->totals($this->start, $now);
        $before = $this->totals($this->start->copy()->subDays($this->days), $now->copy()->subDays($this->days));
        $change = [];
        foreach (['orders', 'cents', 'customers', 'shops'] as $key) {
            $change[$key] = $before[$key] > 0 ? (int) round(100 * ($current[$key] - $before[$key]) / $before[$key]) : null;
        }

        return $current + ['change' => $change, 'versus' => $this->range === 'today' ? 'vs this time yesterday' : "vs previous $this->days days"];
    }

    /** One entry per day, or per hour for today, with empty ones filled in. @return list<array{label: string, cents: ?int, orders: ?int, money: string}> */
    public function series(): array
    {
        $hourly = $this->range === 'today';
        $bucket = $hourly ? 'hour('.self::LOCAL.')' : 'date('.self::LOCAL.')';
        $rows = $this->delivered($this->start, Carbon::now())->toBase()
            ->selectRaw("$bucket bucket, count(*) orders, sum(payments.amount_cents) cents")->groupByRaw($bucket)->get()->keyBy('bucket');
        $first = $this->start->copy()->timezone('Africa/Nairobi');

        return collect(range(0, $hourly ? 23 : $this->days - 1))->map(function (int $i) use ($hourly, $first, $rows) {
            $day = $first->copy()->addDays($hourly ? 0 : $i);
            $row = $rows->get($hourly ? $i : $day->toDateString());
            $cents = (int) ($row->cents ?? 0);
            if ($hourly && $i > Carbon::now('Africa/Nairobi')->hour) {
                return ['label' => sprintf('%02d:00', $i), 'cents' => null, 'orders' => null, 'money' => '']; // not reached yet
            }

            return ['label' => $hourly ? sprintf('%02d:00', $i) : $day->format('j M'), 'cents' => $cents, 'orders' => (int) ($row->orders ?? 0), 'money' => Money::kes($cents)];
        })->all();
    }

    public function bestSellers(int $limit = 5): Collection
    {
        return $this->delivered($this->start, Carbon::now())->join('bundles', 'bundles.id', '=', 'orders.bundle_id')->toBase()
            ->selectRaw('bundles.kind, bundles.name, bundles.validity, count(*) orders, sum(payments.amount_cents) cents')
            ->groupBy('bundles.id', 'bundles.kind', 'bundles.name', 'bundles.validity')->orderByDesc('orders')->limit($limit)->get();
    }

    public function topShops(int $limit = 5): Collection
    {
        return $this->delivered($this->start, Carbon::now())->join('agents', 'agents.id', '=', 'orders.agent_id')->toBase()
            ->selectRaw('agents.id, agents.shop_name, count(*) orders, sum(payments.amount_cents) cents')
            ->groupBy('agents.id', 'agents.shop_name')->orderByDesc('orders')->limit($limit)->get();
    }
}
