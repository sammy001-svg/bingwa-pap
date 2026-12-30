<?php

namespace App\Services;

use App\Enums\AgentStatus;
use App\Models\Agent;

/** Notices when a shop is open but none of its phones can sell, and tells the agent once. */
class PhoneWatch
{
    /** Long enough for a restart or a short network problem. */
    public const QUIET_MINUTES = 15;

    public function __construct(private Notices $notices) {}

    public function run(): int
    {
        // One that was stopped by hand is silent on purpose.
        $phones = fn ($q) => $q->paired()->whereNull('stopped_at');

        return Agent::with('user')->where(['status' => AgentStatus::Approved, 'selling_on' => true])->whereHas('user', fn ($q) => $q->where('is_active', true))
            // A phone that has been gone for a day is not coming back by itself, and its agent was already told.
            ->whereHas('devices', fn ($q) => $phones($q)->where('ready_at', '>', now()->subDay()))
            ->whereDoesntHave('devices', fn ($q) => $phones($q)->where('ready_at', '>', now()->subMinutes(self::QUIET_MINUTES)))
            ->withMax(['devices as was_ready_at' => $phones], 'ready_at')->get()
            ->filter(fn (Agent $agent) => Agent::whereKey($agent->id)->where(fn ($q) => $q->whereNull('quiet_told_at')->orWhere('quiet_told_at', '<', $agent->was_ready_at))->update(['quiet_told_at' => now()]))
            ->each(fn (Agent $agent) => $this->notices->phoneQuiet($agent, $phones($agent->devices())->latest('ready_at')->value('trouble')))->count();
    }
}
