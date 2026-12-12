<?php

namespace App\Pilot\WhatsApp;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Message;
use App\Pilot\Settings;

/** Every outgoing message goes through here so sending is paced and logged. */
class Outbox
{
    public static function queue(Conversation $conversation, string $text, string $sender = 'ai', ?Agent $agent = null, int $delaySeconds = 0): Message
    {
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'direction' => 'out',
            'sender' => $sender,
            'agent_id' => $agent?->id,
            'type' => 'text',
            'body' => trim($text),
            'status' => 'pending',
            'send_after' => now()->addSeconds($delaySeconds),
        ]);

        return $message;
    }

    /** Queues a file to send (path inside storage/app), with an optional caption. */
    public static function queueMedia(Conversation $conversation, string $path, string $name, string $mime, string $caption = '', string $sender = 'ai', ?Agent $agent = null, int $delaySeconds = 0): Message
    {
        $type = str_starts_with($mime, 'image/') && $mime !== 'image/gif' ? 'image' : (str_starts_with($mime, 'video/') ? 'video' : (str_starts_with($mime, 'audio/') ? 'audio' : 'document'));

        return Message::create([
            'conversation_id' => $conversation->id, 'direction' => 'out', 'sender' => $sender, 'agent_id' => $agent?->id,
            'type' => $type, 'body' => trim($caption), 'media_path' => $path, 'media_name' => $name, 'media_mime' => $mime,
            'media_size' => @filesize(\App\Support\Tenant::files($path)) ?: null, 'status' => 'pending', 'send_after' => now()->addSeconds($delaySeconds),
        ]);
    }

    /** Queues a Knowledge file (brochure, price list, photo) to send, with an optional caption. */
    public static function queueFile(Conversation $conversation, \App\Models\KbSource $file, string $caption = '', string $sender = 'ai', ?Agent $agent = null, int $delaySeconds = 0): Message
    {
        $file->increment('used_count', 1, ['last_used_at' => now()]);

        return self::queueMedia($conversation, (string) $file->path, (string) $file->file_name, $file->mime ?: 'application/octet-stream', $caption, $sender, $agent, $delaySeconds);
    }

    /** Blue ticks: marks the customer's unread messages in a chat as read on WhatsApp. */
    public static function markRead(Conversation $conversation): int
    {
        $channel = $conversation->channel;
        if (! $channel || $channel->driver !== 'walite' || $channel->status !== 'connected' || Settings::get('wa_read_receipts') === '0') {
            return 0;
        }
        $unread = $conversation->messages()->where('direction', 'in')->whereNull('status')->whereNotNull('wa_message_id')->orderByDesc('id')->limit(50)->get();
        if ($unread->isEmpty()) {
            return 0;
        }
        try {
            app(GatewayClient::class)->markRead($channel->session_key, (string) $conversation->jid, $unread->pluck('wa_message_id')->all());
            Message::whereIn('id', $unread->pluck('id'))->update(['status' => 'read']);

            return $unread->count();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::info('[Pilot] read receipts not sent: '.$e->getMessage());

            return 0;
        }
    }

    /** Queue several bubbles with a human-like typing gap between them. */
    public static function queueMany(Conversation $conversation, array $texts, ?Agent $agent = null): void
    {
        $delay = 0;
        $base = Settings::int('typing_seconds');
        foreach (array_values(array_filter(array_map('trim', $texts))) as $text) {
            $delay += $base <= 0 ? 0 : min(12, $base + intdiv(mb_strlen($text), 80));
            self::queue($conversation, $text, 'ai', $agent, $delay);
        }
    }

    public static function flush(int $limit = 20): int
    {
        $sent = 0;
        $readDone = [];
        // A run that died after claiming a message (killed request, locked database, restart) leaves it in
        // "sending" for ever and it never reaches WhatsApp. Nothing was handed to the gateway when there is no
        // WhatsApp id yet, so after 10 minutes put recent ones back in the queue; older ones are marked failed.
        try {
            $stuck = Message::where('status', 'sending')->where('direction', 'out')->whereNull('wa_message_id')
                ->where('updated_at', '<', now()->subMinutes(10));
            (clone $stuck)->where('created_at', '>=', now()->subHour())
                ->update(['status' => 'pending', 'send_after' => now(), 'error' => null]);
            $stuck->update(['status' => 'failed', 'error' => 'Not sent: sending was interrupted. Send it again.']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Pilot] could not release stuck messages: '.$e->getMessage());
        }
        $due = Message::where('status', 'pending')->where('direction', 'out')
            ->where('send_after', '<=', now())->orderBy('send_after')->orderBy('id')->limit($limit)->with('conversation.channel', 'conversation.contact', 'conversation.lead')->get();

        foreach ($due as $message) {
            // Claim the message atomically before doing anything with it. flush() runs from the engine AND from
            // many open screens at once, and a gateway send can take seconds; without a claim two overlapping
            // runs both pick the same still-"pending" row and send it to WhatsApp twice. Only the run that flips
            // pending -> sending proceeds; any other run sees 0 rows changed and skips it. This is the one place
            // that guards against double-sends, so every send below goes through it.
            if (! Message::where('id', $message->id)->where('status', 'pending')->update(['status' => 'sending'])) {
                continue; // another flush already took this one
            }
            $message->status = 'sending';

            $conversation = $message->conversation;
            $channel = $conversation?->channel;
            if (! $conversation || ! $channel) {
                $message->update(['status' => 'failed', 'error' => 'Chat or number missing']);

                continue;
            }
            if ($conversation->contact?->opted_out && $message->sender === 'ai') {
                $message->update(['status' => 'failed', 'error' => 'Customer opted out']);

                continue;
            }
            if ($conversation->contact?->blocked_at) {
                $message->update(['status' => 'failed', 'error' => 'This contact is blocked']);

                continue;
            }

            try {
                if ($channel->driver === 'simulator') {
                    $message->wa_message_id = 'sim-'.$message->id;
                } else {
                    if ($channel->status !== 'connected') {
                        throw new \RuntimeException('WhatsApp number is not connected');
                    }
                    if (! isset($readDone[$conversation->id])) {   // replying: the customer sees blue ticks first
                        $readDone[$conversation->id] = true;
                        self::markRead($conversation);
                    }
                    if ($message->media_path) {
                        $file = \App\Support\Tenant::files($message->media_path);
                        if (! is_file($file)) {
                            throw new \RuntimeException('The file to send is missing');
                        }
                        $res = app(GatewayClient::class)->sendMedia($channel->session_key, $conversation->contact->phone, $file,
                            $message->media_name ?: basename($file), $message->media_mime ?: (\App\Support\Mime::of($file) ?: 'application/octet-stream'), (string) $message->body);
                    } else {
                        $typing = $message->sender === 'ai' && Settings::get('wa_typing') !== '0';
                        $quoted = null;
                        if ($message->reply_to_id && ($q = Message::find($message->reply_to_id)) && $q->wa_message_id) {
                            $quoted = ['id' => $q->wa_message_id, 'from_me' => $q->direction === 'out', 'text' => mb_substr((string) $q->body, 0, 300)];
                        }
                        $res = app(GatewayClient::class)->sendText($channel->session_key, $conversation->contact->phone, $message->body, $typing, $quoted);
                    }
                    $message->wa_message_id = $res['id'] ?? $res['message_id'] ?? $res['key']['id'] ?? null;
                }
                $message->status = 'sent';
                $message->sent_at = now();
                $message->save();
                $sent++;

                $conversation->update(['last_message_at' => now(), 'last_preview' => mb_substr($message->media_path ? $message->label().($message->body !== '' && $message->body !== null ? ' · '.$message->body : '') : (string) $message->body, 0, 250)]);
                $conversation->lead?->update(['last_outbound_at' => now()]);
            } catch (\Throwable $e) {
                // The number is offline or reconnecting (phone without internet, WhatsApp restarting): nothing was sent,
                // so keep the message and try again in a few minutes instead of losing it. Gives up after a day.
                $offline = (bool) preg_match('/not connected|reconnecting|status code 409/i', $e->getMessage());
                if ($offline && $message->created_at && $message->created_at->gt(now()->subDay())) {
                    $message->update(['status' => 'pending', 'send_after' => now()->addMinutes(3), 'error' => 'Waiting for WhatsApp to reconnect']);
                    if ($channel->status === 'connected' && preg_match('/status: (\w+)/', $e->getMessage(), $m)) {
                        $channel->update(['status' => $m[1]]);   // keep the screen and the outreach in step with the gateway
                    }
                    \Illuminate\Support\Facades\Log::info('[Pilot] send waiting for WhatsApp to reconnect: message '.$message->id);

                    continue;
                }
                $message->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 250)]);
                \Illuminate\Support\Facades\Log::warning('[Pilot] send failed: '.$e->getMessage());
            }
        }

        return $sent;
    }
}
