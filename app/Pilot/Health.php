<?php

namespace App\Pilot;

use App\Models\Channel;
use App\Pilot\Ai\LlmClient;
use Illuminate\Support\Facades\Cache;

/**
 * A quick, cheap snapshot of whether the office is actually working — WhatsApp connected, the AI answering, and the
 * background engine running. The top-bar health strip shows this so the owner never has to wonder if Pilot is live,
 * and the owner's alerts can use the same read. Each part is one of: ok, warn, down, off.
 */
class Health
{
    public static function snapshot(): array
    {
        // Engine: each background round stamps a heartbeat. Stale = the engine has stopped (needs a restart).
        $beat = (int) Cache::get('pilot-engine-beat', 0);
        $engineOk = $beat >= time() - 90;
        $engine = ['state' => $engineOk ? 'ok' : 'down', 'label' => $engineOk ? 'Office engine running' : 'Office engine stopped — restart Pilot'];

        // WhatsApp: the active number(s). connected = good; mixed = reconnecting; none connected = down.
        $channels = Channel::where('driver', 'walite')->where('is_active', true)->get(['name', 'status']);
        if ($channels->isEmpty()) {
            $wa = ['state' => 'off', 'label' => 'No WhatsApp number connected'];
        } elseif ($channels->every(fn ($c) => $c->status === 'connected')) {
            $wa = ['state' => 'ok', 'label' => $channels->count() > 1 ? 'All WhatsApp numbers connected' : 'WhatsApp connected'];
        } elseif ($channels->contains(fn ($c) => $c->status === 'connected')) {
            $wa = ['state' => 'warn', 'label' => 'A WhatsApp number is reconnecting'];
        } else {
            $wa = ['state' => 'down', 'label' => 'WhatsApp disconnected — open WhatsApp to reconnect'];
        }

        // AI: the auto-reply switch plus whether the brain is reachable right now.
        $aiOn = Settings::get('ai_replies', '1') === '1';
        $provider = LlmClient::provider();
        $down = Cache::get('pilot-ai-down');
        if (! $aiOn) {
            $ai = ['state' => 'off', 'label' => 'AI replies paused — chats wait for you'];
        } elseif ($provider === 'local') {
            $ai = ['state' => 'warn', 'label' => 'AI in rule-based mode (add an AI key for smarter replies)'];
        } elseif ($down) {
            $ai = ['state' => 'warn', 'label' => 'AI service slow — using the backup brain'];
        } else {
            $ai = ['state' => 'ok', 'label' => 'AI answering on your behalf'];
        }

        // Overall = the most serious of the three.
        $rank = ['down' => 3, 'warn' => 2, 'off' => 1, 'ok' => 0];
        $overall = collect([$wa, $ai, $engine])->max(fn ($x) => $rank[$x['state']] ?? 0);
        $overall = array_search($overall, $rank, true) ?: 'ok';

        return [
            'overall' => $overall,
            'whatsapp' => $wa,
            'ai' => $ai,
            'engine' => $engine,
        ];
    }
}
