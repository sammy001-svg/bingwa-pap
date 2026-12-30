<?php

namespace App\Services;

use App\Models\TokenBatch;
use App\Models\TokenEntry;
use App\Models\TokenPurchase;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Our own token business for one day, week or month. Weeks start on Monday, and days are Nairobi days. */
class FinanceStats
{
    public const PERIODS = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    public readonly string $period;

    public readonly Carbon $start;

    public readonly Carbon $end;

    public function __construct(?string $period = null, ?string $date = null)
    {
        $this->period = array_key_exists((string) $period, self::PERIODS) ? (string) $period : 'day';
        $now = Carbon::now('Africa/Nairobi');
        $day = preg_match('/^20\d\d-\d\d-\d\d$/D', (string) $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            ? Carbon::parse($date, 'Africa/Nairobi')->min($now) : $now;
        $this->start = $day->copy()->startOf($this->period);
        $this->end = $this->start->copy()->add($this->period, 1);
    }

    public function title(): string
    {
        return match ($this->period) {
            'day' => $this->start->isToday() ? 'Today, '.$this->start->format('j F') : $this->start->format('l j F Y'),
            'week' => $this->start->format('j M').' to '.$this->end->copy()->subDay()->format('j M Y'),
            'month' => $this->start->format('F Y'),
        };
    }

    public function before(): string
    {
        return $this->start->copy()->sub($this->period, 1)->toDateString();
    }

    /** Null when the next period has not begun. */
    public function after(): ?string
    {
        return $this->end->isFuture() ? null : $this->end->toDateString();
    }

    public function sales(?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return TokenPurchase::where('status', 'approved')->where('reviewed_at', '>=', ($from ?? $this->start)->copy()->utc())->where('reviewed_at', '<', ($to ?? $this->end)->copy()->utc());
    }

    public function totals(): array
    {
        $sum = fn (Builder $q) => $q->toBase()->selectRaw('count(*) receipts, coalesce(sum(tokens), 0) sold, coalesce(sum(price_cents), 0) cents, count(days) plans, coalesce(sum(if(days is null, 0, price_cents)), 0) plan_cents')->first();
        $now = $sum($this->sales());
        // Half a week is compared with the first half of the week before.
        $from = $this->start->copy()->sub($this->period, 1);
        $until = $this->end->isFuture() ? $from->copy()->addSeconds((int) $this->start->diffInSeconds(Carbon::now()))->min($this->start) : $this->start;
        $old = (int) $sum($this->sales($from, $until))->cents;
        $entries = $this->within(TokenEntry::query())->toBase()->selectRaw('kind, sum(`change`) total')->groupBy('kind')->pluck('total', 'kind');

        return [
            'receipts' => (int) $now->receipts, 'sold' => (int) $now->sold, 'cents' => (int) $now->cents,
            'plans' => (int) $now->plans, 'plan_cents' => (int) $now->plan_cents, 'token_cents' => (int) $now->cents - (int) $now->plan_cents,
            'change' => $old ? (int) round(100 * ($now->cents - $old) / $old) : null,
            'generated' => (int) $this->within(TokenBatch::query())->sum('tokens'),
            'free' => (int) (($entries['welcome'] ?? 0) + ($entries['adjust'] ?? 0)),
            'used' => -(int) ($entries['order'] ?? 0),
            'methods' => $this->sales()->toBase()->selectRaw('method, count(*) receipts, sum(price_cents) cents')->groupBy('method')->get()->keyBy('method'),
        ];
    }

    /** One row per hour of a day, or per day of a longer period, up to now. */
    public function rows(): array
    {
        $hourly = $this->period === 'day';
        $group = function (Builder $q, string $column, string $what) use ($hourly) {
            $local = "date_add($column, interval 3 hour)";
            $bucket = $hourly ? "hour($local)" : "date($local)";

            return $q->toBase()->selectRaw("$bucket bucket, $what")->groupByRaw($bucket)->get()->keyBy('bucket');
        };
        $sales = $group($this->sales(), 'reviewed_at', 'count(*) receipts, sum(tokens) sold, sum(price_cents) cents');
        $made = $group($this->within(TokenBatch::query()), 'created_at', 'sum(tokens) total');
        $used = $group($this->within(TokenEntry::where('kind', 'order')), 'created_at', '-sum(`change`) total');

        $rows = [];
        for ($at = $this->start->copy(); $at->lt($this->end); $hourly ? $at->addHour() : $at->addDay()) {
            $key = $hourly ? $at->hour : $at->toDateString();
            $rows[] = [
                'label' => $hourly ? $at->format('H:00') : $at->format('j M'), 'date' => $at->toDateString(), 'reached' => ! $at->isFuture(),
                'cents' => (int) ($sales[$key]->cents ?? 0), 'sold' => (int) ($sales[$key]->sold ?? 0), 'receipts' => (int) ($sales[$key]->receipts ?? 0),
                'generated' => (int) ($made[$key]->total ?? 0), 'used' => (int) ($used[$key]->total ?? 0),
            ];
        }

        return $rows;
    }

    /** The same rows in the shape the line chart reads. */
    public static function series(array $rows): array
    {
        return array_map(fn ($r) => $r['reached']
            ? ['label' => $r['label'], 'cents' => $r['cents'], 'orders' => $r['sold'], 'money' => Money::kes($r['cents'])]
            : ['label' => $r['label'], 'cents' => null, 'orders' => null, 'money' => ''], $rows);
    }

    private function within(Builder $query): Builder
    {
        return $query->where('created_at', '>=', $this->start->copy()->utc())->where('created_at', '<', $this->end->copy()->utc());
    }
}
