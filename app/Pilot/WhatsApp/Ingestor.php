<?php

namespace App\Pilot\WhatsApp;

use App\Models\Channel;
use App\Models\Message;
use Carbon\Carbon;

/**
 * Turns gateway webhook events into Pilot records.
 *
 * The WhatsApp Lite gateway posts {"event","session","sent_at","data"}. Field names inside "data"
 * are read tolerantly (snake_case and Baileys-style camelCase) so this works with the gateway's
 * message, status and connection events. Group chats are ignored: Pilot sells one-to-one.
 */
class Ingestor
{
    /** A short explanation of a connection problem, from the gateway's hint or WhatsApp's disconnect code. */
    public static function note(array $data): ?string
    {
        if (! empty($data['hint'])) {
            return mb_substr((string) $data['hint'], 0, 300);
        }
        $code = (int) ($data['code'] ?? 0);
        $why = [
            405 => 'WhatsApp refused the connection (405). Update the WhatsApp gateway (Pilot 11.10.2 or later), then press Show QR.',
            408 => 'No connection to WhatsApp (408). Check the internet on this computer; Pilot keeps trying.',
            428 => 'WhatsApp closed the connection (428). Pilot is reconnecting.',
            440 => 'Another program is using this WhatsApp login (440). Close any other WhatsApp connector on this computer.',
            500 => 'The saved login was damaged (500). Pilot is reconnecting; if it keeps failing, Log out and scan the QR again.',
            503 => 'WhatsApp is unavailable right now (503). Pilot keeps trying.',
        ][$code] ?? null;

        return $why ?? ($code ? 'Connection closed by WhatsApp (code '.$code.'). Pilot keeps trying.' : null);
    }

    public function handle(Channel $channel, string $event, array $data): void
    {
        // Connection / QR status of the linked number.
        $status = $data['status'] ?? null;
        if (is_string($status) && ! isset($data['messages']) && ! isset($data['statuses']) && in_array($status, ['idle', 'connecting', 'qr', 'qr_timeout', 'connected', 'reconnecting', 'stopped', 'logged_out', 'replaced', 'banned'])) {
            $channel->status = $status;
            // The gateway's explanation (why the number dropped, what to do). Cleared once it is connected again.
            $channel->status_note = $status === 'connected' ? null : (self::note($data) ?? ($status === $channel->getOriginal('status') ? $channel->status_note : null));
            $channel->phone = $data['phone'] ?? $channel->phone;
            $channel->wa_name = $data['name'] ?? $channel->wa_name;
            if ($status === 'connected' && ! $channel->connected_at) {
                $channel->connected_at = now();
            }
            $channel->save();
        }

        // Names from the phone's contacts (and people's own WhatsApp names).
        if ($event === 'contacts' && is_array($data['contacts'] ?? null)) {
            Names::apply($data['contacts']);

            return;
        }

        $messages = $data['messages'] ?? (str_contains($event, 'message') && isset($data[0]) ? $data : []);
        foreach ((array) $messages as $m) {
            if (is_array($m)) {
                $this->message($channel, $m, (bool) ($data['history'] ?? $data['is_history'] ?? false), ! empty($data['sync_type']));
            }
        }

        // The customer reacted to a message, or deleted one for everyone.
        foreach ((array) ($data['reactions'] ?? []) as $r) {
            if (! empty($r['id']) && ($m = Message::where('wa_message_id', $r['id'])->whereHas('conversation', fn ($q) => $q->where('channel_id', $channel->id))->first())) {
                $re = $m->reactions ?? [];
                $who = ! empty($r['from_me']) ? 'team' : 'customer';
                if (($r['emoji'] ?? '') === '') {
                    unset($re[$who]);
                } else {
                    $re[$who] = mb_substr((string) $r['emoji'], 0, 8);
                }
                $m->update(['reactions' => $re ?: null]);
            }
        }
        foreach ((array) ($data['revoked'] ?? []) as $r) {
            if (! empty($r['id']) && ($m = Message::where('wa_message_id', $r['id'])->whereHas('conversation', fn ($q) => $q->where('channel_id', $channel->id))->first())) {
                Inbound::revoke($m);
            }
        }

        foreach ((array) ($data['statuses'] ?? $data['updates'] ?? []) as $s) {
            $id = $s['id'] ?? $s['wa_message_id'] ?? $s['key']['id'] ?? null;
            $st = $s['status'] ?? null;
            if ($id && is_string($st) && in_array($st, ['sent', 'delivered', 'read', 'played', 'failed'])) {
                Message::where('wa_message_id', $id)->whereHas('conversation', fn ($q) => $q->where('channel_id', $channel->id))->update(['status' => $st]);
            }
        }
    }

    private function message(Channel $channel, array $m, bool $batchHistory, bool $fullSync = false): void
    {
        $jid = (string) ($m['jid'] ?? $m['chat'] ?? $m['remote_jid'] ?? $m['remoteJid'] ?? $m['key']['remoteJid'] ?? '');
        if ($jid === '' || str_contains($jid, '@g.us') || str_contains($jid, 'broadcast') || str_contains($jid, '@newsletter')) {
            return;
        }
        $phone = (string) ($m['phone'] ?? preg_replace('/[@:].*$/', '', $jid));
        if (str_contains($jid, '@lid') && empty($m['phone'])) {
            return; // hidden-number chats cannot be matched to a phone
        }

        $fromMe = (bool) ($m['from_me'] ?? $m['fromMe'] ?? $m['key']['fromMe'] ?? false);
        $type = (string) ($m['type'] ?? 'text');
        $text = (string) ($m['body'] ?? $m['text'] ?? $m['caption'] ?? $m['message']['conversation'] ?? $m['message']['extendedTextMessage']['text'] ?? '');
        if ($text === '' && $type === 'text') {
            return;
        }
        if ($text === '' && ! in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
            $text = '['.$type.']';
        }

        $ts = $m['sent_at'] ?? $m['timestamp'] ?? $m['messageTimestamp'] ?? null;
        $at = is_numeric($ts) ? Carbon::createFromTimestamp((int) ($ts > 20000000000 ? $ts / 1000 : $ts)) : ($ts ? Carbon::parse($ts) : now());
        $history = $batchHistory || (bool) ($m['is_history'] ?? $m['history'] ?? false) || $at->lt(now()->subMinutes(15));
        // A customer message that arrives late because WhatsApp was reconnecting (it comes as an "append" or with an old
        // time stamp) is not old history: if it is from the last 6 hours and nobody has answered since, treat it as new,
        // so the AI still replies. Real history (the sync after linking a phone) stays history.
        if ($history && ! $fromMe && ! $fullSync && $at->gt(now()->subHours(6)) && $this->unanswered($channel, $jid, $phone, $at)) {
            $history = false;
            \Illuminate\Support\Facades\Log::info('[Pilot] late WhatsApp message treated as new (sent '.$at->diffForHumans().') from '.$phone);
        }

        Inbound::receive($channel, $phone, $m['name'] ?? $m['push_name'] ?? $m['pushName'] ?? null, $text, [
            'from_me' => $fromMe,
            'history' => $history,
            'wa_id' => $m['id'] ?? $m['wa_message_id'] ?? $m['key']['id'] ?? null,
            'at' => $at,
            'jid' => $jid,
            'type' => $type,
            'media_info' => is_array($m['media'] ?? null) ? $m['media'] : null,
            'meta' => array_filter(['location' => $m['location'] ?? null, 'contacts' => $m['contacts'] ?? null]),
            'session' => $channel->session_key,
            'reply_to' => is_array($m['reply_to'] ?? null) ? $m['reply_to'] : null,
        ]);
    }

    /** True when nothing was sent in this chat at or after $at (so the customer is still waiting for an answer). */
    private function unanswered(Channel $channel, string $jid, string $phone, Carbon $at): bool
    {
        $key = substr(preg_replace('/\D+/', '', $phone), -10);
        $conv = \App\Models\Conversation::where('channel_id', $channel->id)->where('jid', $jid)->first()
            ?? \App\Models\Conversation::where('channel_id', $channel->id)->whereHas('contact', fn ($q) => $q->where('phone_key', $key))->orderByDesc('last_message_at')->first();
        if (! $conv) {
            return true;
        }

        return ! $conv->messages()->where('direction', 'out')->where(fn ($q) => $q->where('sent_at', '>=', $at)->orWhere(fn ($q2) => $q2->whereNull('sent_at')->where('created_at', '>=', $at)))->exists();
    }
}
