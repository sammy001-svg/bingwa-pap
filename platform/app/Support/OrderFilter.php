<?php

namespace App\Support;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** The search box, status tabs and dates above every order list. */
final class OrderFilter
{
    public readonly string $status;

    public readonly string $search;

    public readonly ?string $from;

    public readonly ?string $to;

    public function __construct(Request $request)
    {
        $status = self::text($request, 'status');
        $this->status = $status === 'attention' || OrderStatus::tryFrom($status) ? $status : '';
        $this->search = self::text($request, 'q');
        $this->from = self::date(self::text($request, 'from'));
        $this->to = self::date(self::text($request, 'to'));
    }

    /** One short piece of text from the address bar. Lists such as ?q[]=x count as empty. */
    public static function text(Request $request, string $name): string
    {
        $value = $request->query($name);

        return is_string($value) ? mb_substr(trim($value), 0, 60) : '';
    }

    private static function date(string $value): ?string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }

    public function apply(Builder $query, bool $withStatus = true): Builder
    {
        if ($withStatus && $this->status) {
            $query->whereIn('orders.status', $this->status === 'attention' ? OrderStatus::attention() : [$this->status]);
        }
        if ($this->from) {
            $query->where('orders.created_at', '>=', Carbon::parse($this->from, 'Africa/Nairobi')->utc());
        }
        if ($this->to) {
            $query->where('orders.created_at', '<', Carbon::parse($this->to, 'Africa/Nairobi')->addDay()->utc());
        }
        if ($this->search !== '') {
            $like = '%'.addcslashes($this->search, '%_\\').'%';
            $digits = ltrim(preg_replace('/\D/', '', $this->search), '0');
            $query->where(function ($q) use ($like, $digits) {
                $q->whereHas('payment', fn ($p) => $p->where('receipt', 'like', $like)->orWhere('payer_name', 'like', $like)
                    ->when(strlen($digits) >= 3, fn ($p) => $p->orWhere('payer_phone', 'like', "%$digits%")));
                if (strlen($digits) >= 3) {
                    $q->orWhere('recipient', 'like', "%$digits%");
                }
            });
        }

        return $query;
    }

    /** @return array<string, string> */
    public function query(array $change = []): array
    {
        return array_filter($change + ['status' => $this->status, 'q' => $this->search, 'from' => $this->from, 'to' => $this->to], fn ($v) => $v !== null && $v !== '');
    }
}
