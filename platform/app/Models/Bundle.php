<?php

namespace App\Models;

use App\Enums\BundleKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

#[Fillable(['kind', 'name', 'validity', 'once_daily', 'ussd_code', 'menu_steps', 'is_active'])]
class Bundle extends Model
{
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
