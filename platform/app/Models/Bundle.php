<?php

namespace App\Models;

use App\Enums\BundleKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

#[Fillable(['kind', 'name', 'validity', 'once_daily', 'ussd_code', 'menu_steps', 'is_active'])]
class Bundle extends Model
{
    /** The step at which the phone types the customer's number. */
    public const PHONE = '{phone}';

    protected $attributes = ['kind' => 'data', 'ussd_code' => '*180#', 'is_active' => true];

    protected function casts(): array
    {
        return ['kind' => BundleKind::class, 'menu_steps' => 'array', 'is_active' => 'boolean', 'once_daily' => 'boolean'];
    }

    /**
     * Splits bundles, or offers that have one, into Data, Tunukiwa, Talk minutes and SMS, always in that order.
     *
     * @return Collection<string, Collection>
     */
    public static function byKind(Collection $items): Collection
    {
        return collect(BundleKind::cases())
            ->mapWithKeys(fn (BundleKind $kind) => [$kind->value => $items->filter(fn ($item) => ($item->bundle ?? $item)->kind === $kind)->values()])
            ->filter(fn (Collection $group) => $group->isNotEmpty());
    }

    /** The shop that added it, or nobody when it is one of ours. */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** What a shop can put a price on: ours, and its own even while they are not ready. Never those of another shop. */
    public function scopeForShop(Builder $query, Agent $agent): void
    {
        $query->where(fn ($q) => $q->where('agent_id', $agent->id)->orWhere(fn ($q) => $q->whereNull('agent_id')->where('is_active', true)));
    }

    /** Somebody paid for it, or started to. */
    public function sold(): bool
    {
        return Order::where('bundle_id', $this->id)->exists() || Checkout::where('bundle_id', $this->id)->exists();
    }

    /** One step per line. People copy lines as the phone shows them, such as "5:Bingwa Sokoni"; the phone looks for the words. @return list<string>|null */
    public static function readSteps(mixed $typed): ?array
    {
        $steps = array_map(function (string $line) {
            $line = preg_replace('/^\d{1,2}(?:[:)]\s*|[.\-]\s*(?!\d))(?=\S)/', '', Str::squish($line));

            return preg_match('/^\{\s*phone\s*\}$/i', $line) ? self::PHONE : $line;
        }, explode("\n", is_string($typed) ? $typed : ''));

        // The code itself is not a step; the phone has dialled it by then.
        return array_values(array_filter($steps, fn (string $step) => $step !== '' && ! preg_match('/^\*\d+#$/', $step))) ?: null;
    }

    public function title(): string
    {
        return self::describe($this->kind, $this->name, $this->validity);
    }

    /** Data and Tunukiwa share sizes, so a Tunukiwa bundle always says so. */
    public static function describe(BundleKind $kind, string $name, string $validity): string
    {
        return ($kind === BundleKind::Tunukiwa ? 'Tunukiwa ' : '')."$name, $validity";
    }
}
