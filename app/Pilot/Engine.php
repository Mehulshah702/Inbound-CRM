<?php

namespace App\Pilot;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Report;
use App\Pilot\Agents\Followups;
use App\Pilot\Agents\Manager;
use App\Pilot\Agents\SalesDesk;
use App\Pilot\Agents\TaskRunner;
use App\Pilot\WhatsApp\Outbox;
use Illuminate\Support\Facades\Cache;

/**
 * The heartbeat of the office. One tick lets every AI employee do their due work.
 * Runs from "php artisan pilot:run" (or the scheduler), and also while a Pilot screen is open.
 */
class Engine
{
    public function tick(): array
    {
        $lock = Cache::lock('pilot-engine', 120);
        if (! $lock->get()) {
            return ['busy' => true];
        }

        $stats = ['replies' => 0, 'sent' => 0, 'followups' => 0, 'broadcast' => 0, 'tasks' => 0];
        // The background engine runs for days: read the settings fresh every round, so a change made on a page
        // (working hours, the AI switch, ...) applies at once and never needs a restart.
        Settings::flush();
        $this->whatsappWatchdog();
        try {
            $stats['sent'] += Outbox::flush();

            foreach (Conversation::whereNotNull('reply_due_at')->where('reply_due_at', '<=', now())->with('lead', 'contact', 'channel')->limit(10)->get() as $conversation) {
                try {
                    app(SalesDesk::class)->respond($conversation);
                    $stats['replies']++;
                } catch (\Throwable $e) {
                    $conversation->update(['reply_due_at' => null]);
                    \Illuminate\Support\Facades\Log::error('[Pilot] reply failed: '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
                }
            }

            $stats['followups'] = app(Followups::class)->run();
            // Pipeline automations, after-sale reminders (payments, reorders) and the owner's evening summary.
            // Each is guarded so one failing never stops chats being answered.
            foreach (['automations' => \App\Pilot\Agents\StageRules::class, 'aftersale' => \App\Pilot\Agents\AfterSale::class, 'digest' => \App\Pilot\Agents\OwnerDigest::class, 'standup' => \App\Pilot\Agents\Standup::class] as $k => $cls) {
                try {
                    $stats[$k] = app($cls)->run();
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('[Pilot] '.$k.' failed: '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
                }
            }
            $stats['broadcast'] = $this->broadcasts();
            $stats['outreach'] = \App\Pilot\Leads\Outreach::run();
            try {
                $stats['startai'] = app(\App\Pilot\Agents\Kickoff::class)->run();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('[Pilot] start AI failed: '.$e->getMessage());
            }
            $stats['tasks'] = app(TaskRunner::class)->runDue();
            $stats['sent'] += Outbox::flush();

            // Company websites added to Knowledge are read a few pages at a time.
            try {
                $stats['knowledge'] = \App\Pilot\Knowledge\Knowledge::work(12);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[Pilot] knowledge reading failed: '.$e->getMessage());
            }

            if (now()->hour >= Settings::int('report_hour') && Team::get('manager')?->enabled && ! Report::where('date', today()->toDateString())->where('kind', 'daily')->exists()) {
                app(Manager::class)->dailyReport();
            }
        } finally {
            // Heartbeat: the health strip reads this to show the office is running, and page polls skip running
            // their own round while it is fresh — without it every open screen ran a full engine round on each poll.
            Cache::put('pilot-engine-beat', time(), now()->addMinutes(5));
            Cache::put('pilot-engine-stats', $stats, now()->addMinutes(5));
            $lock->release();
        }

        return $stats;
    }

    /** Broadcasts go out slowly on purpose: fast bulk sending gets WhatsApp numbers banned. */
    private function broadcasts(): int
    {
        if (! Settings::withinWorkHours()) {
            return 0;
        }
        $sent = 0;
        foreach (Broadcast::where('status', 'sending')->get() as $broadcast) {
            $lastMinute = BroadcastRecipient::where('status', 'sent')->where('sent_at', '>=', now()->subMinute())->count();
            $today = BroadcastRecipient::where('status', 'sent')->where('sent_at', '>=', today())->count();
            $room = min(Settings::int('broadcast_per_minute') - $lastMinute, Settings::int('broadcast_per_day') - $today);

            foreach ($broadcast->recipients()->where('status', 'pending')->with('contact')->limit(max(0, $room))->get() as $r) {
                $conversation = Conversation::where('contact_id', $r->contact_id)->latest('last_message_at')->first();
                if (! $conversation || $r->contact->opted_out) {
                    $r->update(['status' => 'skipped']);

                    continue;
                }
                $name = $r->contact->name ? explode(' ', $r->contact->name)[0] : 'there';
                Outbox::queue($conversation, str_replace('{name}', $name, $broadcast->message), 'ai', Team::get('followup'));
                $r->update(['status' => 'sent', 'sent_at' => now()]);
                $broadcast->increment('sent');
                $sent++;
            }
            if (! $broadcast->recipients()->where('status', 'pending')->exists()) {
                $broadcast->update(['status' => 'done']);
                Log::add(Team::get('followup'), 'broadcast', "Broadcast \"{$broadcast->name}\" finished: {$broadcast->sent} sent");
            }
        }

        return $sent;
    }

    public static function failedToday(): int
    {
        return Message::where('status', 'failed')->where('created_at', '>=', today())->count();
    }

    /**
     * Keeps WhatsApp connected without anyone watching. At most once every two minutes: if the owner has an active
     * WhatsApp number but the local gateway is not running, it starts it again; if a number has logged out (needs a
     * fresh QR scan), it tells the owner once. This is why the autopilot stays "always connected".
     */
    private function whatsappWatchdog(): void
    {
        if (\Illuminate\Support\Facades\Cache::get('pilot-wa-watchdog-at')) {
            return;
        }
        \Illuminate\Support\Facades\Cache::put('pilot-wa-watchdog-at', 1, now()->addSeconds(120));

        $active = \App\Models\Channel::where('is_active', true)->where('driver', 'walite')->get();
        if ($active->isEmpty()) {
            return;
        }
        try {
            $status = \App\Pilot\WhatsApp\GatewayManager::status();
            if (! ($status['running'] ?? false) && in_array($status['step'] ?? '', ['stopped', 'not_installed'], true)) {
                \Illuminate\Support\Facades\Log::info('[Pilot] WhatsApp gateway was down; restarting it.');
                \App\Pilot\WhatsApp\GatewayManager::ensure();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Pilot] WhatsApp watchdog could not check the gateway: '.$e->getMessage());
        }

        // A number that has logged out needs the owner to scan the QR again — tell them once per number.
        foreach ($active->where('status', 'logged_out') as $ch) {
            $warnKey = 'pilot-wa-loggedout-'.$ch->id;
            if (! \Illuminate\Support\Facades\Cache::get($warnKey)) {
                \Illuminate\Support\Facades\Cache::put($warnKey, 1, now()->addHours(6));
                \App\Models\DirectorReport::create([
                    'agent_id' => \App\Pilot\Team::get('sales')?->id,
                    'kind' => 'warn',
                    'title' => 'WhatsApp number needs reconnecting',
                    'summary' => 'Your WhatsApp number "'.($ch->name ?: $ch->phone).'" has signed out. Open Settings → WhatsApp and scan the QR code again so the AI can keep replying.',
                ]);
            }
        }
    }

}
