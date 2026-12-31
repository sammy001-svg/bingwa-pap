<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class Setting extends Model
{
    public const DEFAULTS = ['welcome_tokens' => '20', 'company_pay_type' => 'paybill', 'company_pay_number' => null, 'sms_agent_notices' => '1', 'receipts_by' => 'platform', 'sms_daily_limit' => null,
        'tokens_per_order' => '1', 'token_price_cents' => null, 'token_target' => '0', 'token_auto' => '0', 'support_whatsapp' => null, 'support_phone' => null,
        'seo_title' => null, 'seo_about' => null, 'google_code' => null, 'bing_code' => null];

    protected $primaryKey = 'name';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    public static function read(string $name): ?string
    {
        // One question for all of them. A page needs about ten.
        $all = app()->bound(self::class.'.all') ? app(self::class.'.all') : tap(self::pluck('value', 'name')->all(), fn ($all) => app()->instance(self::class.'.all', $all));

        return $all[$name] ?? self::DEFAULTS[$name];
    }

    protected static function booted(): void
    {
        $forget = fn () => app()->forgetInstance(self::class.'.all');
        static::saved($forget);
        static::deleted($forget);
    }
}
