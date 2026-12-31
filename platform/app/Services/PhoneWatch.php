<?php

namespace App\Services;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\Device;
use Illuminate\Support\Facades\Log;

/** Notices when a shop is open but none of its phones can sell, and tells the agent once. */
class PhoneWatch
{
    /** Long enough for a restart or a short network problem. */
    public const QUIET_MINUTES = 15;

    /** When this many phones and more than half of all go silent together, the fault is ours or the network's. */
    private const MANY = 10;

    public function __construct(private Notices $notices) {}

    public function run(): int
    {
        // Tells every phone how long to wait between two questions; see bootstrap/phones.php.
        @file_put_contents(storage_path('framework/phones.txt'), (string) Device::paired()->where('last_seen_at', '>', now()->subMinutes(3))->count(), LOCK_EX);

        // One that was stopped by hand is silent on purpose.
        $phones = fn ($q) => $q->paired()->whereNull('stopped_at');

        $open = fn () => Agent::with('user')->where(['status' => AgentStatus::Approved, 'selling_on' => true])->whereHas('user', fn ($q) => $q->where('is_active', true))
            // A phone that has been gone for a day is not coming back by itself, and its agent was already told.
            ->whereHas('devices', fn ($q) => $phones($q)->where('ready_at', '>', now()->subDay()));
        $quiet = $open()->whereDoesntHave('devices', fn ($q) => $phones($q)->where('ready_at', '>', now()->subMinutes(self::QUIET_MINUTES)))
            ->withMax(['devices as was_ready_at' => $phones], 'ready_at')->get();
        $new = $quiet->filter(fn (Agent $agent) => ! $agent->quiet_told_at || $agent->quiet_told_at < $agent->was_ready_at);
        // Then nobody has to look at a phone, and hundreds of texts would only cost money. The next minutes show who is really gone.
        if ($new->count() >= self::MANY && $new->count() * 2 > $open()->count() - ($quiet->count() - $new->count())) {
            Log::warning("{$new->count()} selling phones went silent together, so no agent was told.");

            return 0;
        }

        return $new
            ->filter(fn (Agent $agent) => Agent::whereKey($agent->id)->where(fn ($q) => $q->whereNull('quiet_told_at')->orWhere('quiet_told_at', '<', $agent->was_ready_at))->update(['quiet_told_at' => now()]))
            ->each(fn (Agent $agent) => $this->notices->phoneQuiet($agent, $phones($agent->devices())->latest('ready_at')->value('trouble')))->count();
    }
}
