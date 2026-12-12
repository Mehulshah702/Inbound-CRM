<?php

namespace App\Pilot\WhatsApp;

use App\Models\Agent;
use App\Models\Campaign;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Pilot\Log;
use App\Pilot\Settings;
use Carbon\Carbon;

/** Stores a WhatsApp message and links it to a contact, a lead and the ad it came from. */
class Inbound
{
    public static function phoneKey(string $phone): string
    {
        return substr(preg_replace('/\D+/', '', $phone), -10);
    }

    public static function receive(Channel $channel, string $phone, ?string $name, string $text, array $opt = []): ?Message
    {
        $phone = preg_replace('/\D+/', '', $phone);
        if ($phone === '') {
            return null;
        }
        $fromMe = (bool) ($opt['from_me'] ?? false);
        $history = (bool) ($opt['history'] ?? false);
        $waId = $opt['wa_id'] ?? null;
        $at = $opt['at'] ?? now();
        $jid = $opt['jid'] ?? ($phone.'@s.whatsapp.net');

        $key = self::phoneKey($phone);
        // A chat removed from Pilot stays removed: older history from the phone does not bring it back.
        if ($history && ($removed = \Illuminate\Support\Facades\DB::table('removed_chats')->where('phone_key', $key)->where(fn ($q) => $q->whereNull('channel_id')->orWhere('channel_id', $channel->id))->max('removed_at'))
            && $at <= \Carbon\Carbon::parse($removed)) {
            return null;
        }
        $contact = Contact::where('phone_key', $key)->first();
        if (! $contact) {
            // Start with the name saved on the phone (like WhatsApp Web), else the person's WhatsApp name.
            $known = Names::known($key);
            $saved = $known->saved_name ?? null;
            $wa = ($fromMe ? null : $name) ?: ($known->wa_name ?? null);
            $contact = Contact::create(['phone_key' => $key, 'phone' => $phone, 'name' => $saved ?: $wa, 'saved_name' => $saved, 'wa_name' => $wa,
                'name_source' => $saved ? 'phone' : ($wa ? 'wa' : null)]);
        } elseif ($name && ! $fromMe) {
            Names::update($contact, null, $name);
        }

        // One chat per person per number, even when WhatsApp switches between a phone id and a private "@lid" id,
        // and when the first message was one we started (Pilot opens those as <phone>@s.whatsapp.net).
        $conversation = Conversation::where('channel_id', $channel->id)->where('jid', $jid)->first()
            ?? Conversation::where('channel_id', $channel->id)->where('contact_id', $contact->id)->orderByDesc('last_message_at')->first()
            ?? Conversation::create(['channel_id' => $channel->id, 'jid' => $jid, 'contact_id' => $contact->id]);

        // Echo of a message we sent ourselves: match it instead of storing it twice.
        if ($fromMe) {
            $own = $conversation->messages()->where('direction', 'out')
                ->where(fn ($q) => $q->where('wa_message_id', $waId ?: '-none-')->orWhere(fn ($q2) => $q2->whereNull('wa_message_id')->where('body', $text)->where('created_at', '>=', now()->subMinutes(10))))
                ->latest('id')->first();
            if ($own) {
                $own->update(['wa_message_id' => $own->wa_message_id ?: $waId, 'status' => $own->status === 'pending' ? 'sent' : $own->status]);

                return $own;
            }
        } elseif ($waId && $conversation->messages()->where('wa_message_id', $waId)->exists()) {
            return null;
        }

        $owner = ! $fromMe && \App\Pilot\Presence::isOwnerPhone($phone);
        $staff = ! $owner && (bool) $contact->staff_agent_id;     // office staff: never a lead, no AI sales replies
        $lead = ($owner || $staff) ? null : self::leadFor($conversation, $contact, $text, $history || $fromMe);

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'wa_message_id' => $waId,
            'direction' => $fromMe ? 'out' : 'in',
            'sender' => $fromMe ? 'phone' : 'customer',
            'type' => $opt['type'] ?? 'text',
            'body' => $text,
            'media_path' => null,
            'media_mime' => $opt['media_info']['mimetype'] ?? null,
            'media_name' => $opt['media_info']['fileName'] ?? null,
            'media_size' => $opt['media_info']['size'] ?? null,
            'meta' => ($opt['meta'] ?? []) + array_filter(['seconds' => $opt['media_info']['seconds'] ?? null, 'ptt' => ($opt['media_info']['ptt'] ?? false) ?: null,
                'too_big' => ($opt['media_info']['too_big'] ?? false) ?: null, 'download_failed' => ($opt['media_info']['failed'] ?? false) ?: null]) ?: null,
            'status' => $fromMe ? 'sent' : null,
            'sent_at' => $at,
        ]);
        if (! empty($opt['reply_to']['id'])) {
            $target = $conversation->messages()->where('wa_message_id', $opt['reply_to']['id'])->first();
            $message->update(['reply_to_id' => $target?->id, 'quote' => ['id' => $opt['reply_to']['id'], 'text' => $target ? mb_substr((string) ($target->body ?: $target->label()), 0, 300) : (string) ($opt['reply_to']['text'] ?? '')]]);
        }
        if (! empty($opt['media_info']['file']) && ! empty($opt['session'])) {
            self::fetchMedia($message, $opt['session'], $opt['media_info']['file']);
        }

        if (! $conversation->last_message_at || $at >= $conversation->last_message_at) {
            $conversation->last_message_at = $at;
            $conversation->last_preview = mb_substr($text !== '' ? ($message->type !== 'text' && ! str_starts_with($text, '📍') && ! str_starts_with($text, '👤') ? $message->label().' · '.$text : $text) : $message->label(), 0, 250);
        }

        if ($history) {
            $conversation->save();

            return $message;
        }

        if ($fromMe) {
            // The owner answered from the phone. By default the AI steps back on this chat; but with Autopilot set to
            // "keep handling with me", the AI stays on — it reads what the owner just said and carries on when the
            // customer writes next (it never answers the owner's own message, only a new customer message).
            if ($lead && $lead->mode === 'ai' && Settings::get('autopilot_keep_after_owner', '0') !== '1') {
                $lead->update(['mode' => 'human', 'handoff_reason' => 'You replied from the phone', 'next_followup_at' => null]);
                Log::add(null, 'handoff', 'AI paused: you replied to '.($contact->name ?: $contact->phone).' from the phone.', $lead->id);
            }
            $conversation->reply_due_at = null;
            $conversation->save();

            return $message;
        }

        if ($owner) {
            // The Director writing from their own phone: "I'm leaving", "I'm back", "status", or a task for the team.
            $conversation->save();
            \App\Pilot\Agents\OwnerDesk::handle($conversation, $text);

            return $message;
        }

        $conversation->unread_count++;

        if ($staff) {
            $conversation->save();
            \App\Pilot\Staff\StaffDesk::inbound($conversation, $contact, $text);

            return $message;
        }

        if (preg_match('/^\s*(stop|unsubscribe|band karo|mat bhejo)\s*[.!]*\s*$/iu', $text)) {
            $contact->update(['opted_out' => true]);
            Log::add(null, 'opt_out', ($contact->name ?: $contact->phone).' asked to stop messages.', $lead?->id);
        }

        if ($lead) {
            $lead->last_inbound_at = $at;
            $lead->followup_step = 0;
            $lead->next_followup_at = null;
            if ($lead->stage === 'new') {
                $lead->stage = 'engaged';
            }
            $lead->save();

            $sales = Agent::where('key', 'sales')->first();
            if ($lead->mode === 'ai' && $channel->ai_enabled && $sales?->enabled) {
                $conversation->reply_due_at = now()->addSeconds(max(0, Settings::int('reply_delay_seconds')));
            }
        }
        $conversation->save();

        return $message;
    }

    /** A message deleted for everyone: its text and file are removed, as on the phone. */
    public static function revoke(Message $m): void
    {
        if ($m->media_path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($m->media_path);
        }
        $m->update(['revoked_at' => now(), 'body' => '', 'media_path' => null, 'meta' => null, 'reactions' => null]);
    }

    /**
     * Copies a file received on WhatsApp from the gateway into Pilot (storage/app/whatsapp/<chat>/).
     * If the gateway cannot be reached now, the file is fetched later, when someone opens it.
     */
    public static function fetchMedia(Message $message, string $session, string $file): bool
    {
        try {
            $bytes = app(GatewayClient::class)->fetchMedia($session, $file);
            $rel = 'whatsapp/'.$message->conversation_id.'/'.$file;
            \Illuminate\Support\Facades\Storage::disk('local')->put($rel, $bytes);
            $meta = $message->meta ?? [];
            unset($meta['gateway_file'], $meta['gateway_session']);
            $message->update(['media_path' => $rel, 'media_size' => strlen($bytes), 'meta' => $meta ?: null]);

            return true;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Pilot] could not fetch WhatsApp file: '.$e->getMessage());
            $message->update(['meta' => array_merge($message->meta ?? [], ['gateway_file' => $file, 'gateway_session' => $session])]);

            return false;
        }
    }

    private static function leadFor(Conversation $conversation, Contact $contact, string $text, bool $quiet): ?Lead
    {
        $lead = $conversation->lead_id ? Lead::find($conversation->lead_id) : null;

        // A closed lead that writes again after a while becomes a fresh opportunity.
        if ($lead && in_array($lead->stage, ['won', 'lost']) && ! $quiet && $lead->updated_at < now()->subDays(2)) {
            $lead = null;
        }

        if (! $lead) {
            if ($quiet) {
                return null;
            }
            $campaign = self::matchCampaign($text);
            $lead = Lead::create([
                'contact_id' => $contact->id,
                'campaign_id' => $campaign?->id,
                'source' => $campaign ? 'ad' : 'whatsapp',
                'stage' => 'new',
                'mode' => 'ai',
                'temperature' => 'warm',
                'score' => 30,
                'followup_step' => 0,
                'memory' => [],
            ]);
            $conversation->lead_id = $lead->id;
            $conversation->save();
            $desk = \App\Pilot\Team::get('reception');
            Log::add($desk?->enabled ? $desk : null, 'lead', ($desk?->enabled ? 'Welcomed new lead ' : 'New lead ').($contact->name ?: $contact->phone).($campaign ? ' from ad "'.$campaign->name.'"' : ' (no ad matched)'), $lead->id);
        } elseif (! $lead->campaign_id && ! $quiet && ($campaign = self::matchCampaign($text))) {
            $lead->update(['campaign_id' => $campaign->id]);
        }

        return $lead;
    }

    /** Ads open WhatsApp with a pre-filled text that carries a reference code, e.g. "Hi! I want Hydrogel (Ref: IG01)". */
    public static function matchCampaign(string $text): ?Campaign
    {
        $lower = mb_strtolower($text);
        foreach (Campaign::all() as $c) {
            if (preg_match('/\b'.preg_quote(mb_strtolower($c->ref_code), '/').'\b/u', $lower)) {
                return $c;
            }
        }
        foreach (Campaign::whereNotNull('keyword')->where('keyword', '!=', '')->get() as $c) {
            if (str_contains($lower, mb_strtolower($c->keyword))) {
                return $c;
            }
        }

        return null;
    }
}
