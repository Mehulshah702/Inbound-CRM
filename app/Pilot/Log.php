<?php

namespace App\Pilot;

use App\Models\Activity;
use App\Models\Agent;

/** The live activity feed shown in the office. */
class Log
{
    public static function add(?Agent $agent, string $type, string $text, ?int $leadId = null): void
    {
        Activity::create([
            'agent_id' => $agent?->id,
            'lead_id' => $leadId,
            'type' => $type,
            'text' => mb_substr($text, 0, 490),
            'created_at' => now(),
        ]);
        if ($agent) {
            $agent->forceFill(['last_active_at' => now(), 'status_text' => mb_substr($text, 0, 200)])->save();
        }
    }
}
