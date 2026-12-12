<?php

namespace App\Pilot\WhatsApp;

use App\Pilot\Settings;
use Illuminate\Support\Facades\Http;

/**
 * Talks to the SetuCRM "WhatsApp Lite" Node gateway (wa-gateway).
 * Same protocol as the connector: X-API-Key on every call, session id per number.
 */
class GatewayClient
{
    private function http()
    {
        return Http::baseUrl(rtrim((string) Settings::get('gateway_url'), '/'))
            ->withHeaders(['X-API-Key' => (string) Settings::get('gateway_key')])
            ->acceptJson()->timeout(30);
    }

    public function configured(): bool
    {
        return Settings::get('gateway_key') !== null && Settings::get('gateway_url') !== null;
    }

    public function health(): bool
    {
        try {
            return (bool) Http::timeout(4)->get(rtrim((string) Settings::get('gateway_url'), '/').'/health')->json('ok');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function start(string $session): array
    {
        return $this->http()->timeout(25)->post("/sessions/{$session}/start")->throw()->json() ?? [];
    }

    public function status(string $session): array
    {
        return $this->http()->timeout(8)->get("/sessions/{$session}")->throw()->json() ?? [];
    }

    public function logout(string $session): array
    {
        return $this->http()->post("/sessions/{$session}/logout")->throw()->json() ?? [];
    }

    /** Pin, archive, delete, mark unread, mute or block a chat on the phone. $last = newest message {id, from_me, timestamp}. */
    public function chatAction(string $session, string $jid, string $action, ?array $last = null): array
    {
        return $this->http()->timeout(20)->post("/sessions/{$session}/chat", ['jid' => $jid, 'action' => $action, 'last' => $last])->throw()->json() ?? [];
    }

    /** Asks the phone for older messages of a chat; they arrive by webhook a few seconds later. $oldest = {id, from_me, timestamp}. */
    public function history(string $session, string $jid, array $oldest, int $count = 50): array
    {
        return $this->http()->timeout(25)->post("/sessions/{$session}/history", ['jid' => $jid, 'oldest' => $oldest, 'count' => $count])->throw()->json() ?? [];
    }

    /** Reads the names saved in the phone's contacts again; they arrive by webhook. */
    public function refreshContacts(string $session): array
    {
        return $this->http()->timeout(130)->post("/sessions/{$session}/contacts/refresh")->throw()->json() ?? [];
    }

    public function react(string $session, string $jid, string $waId, bool $fromMe, string $emoji): array
    {
        return $this->http()->timeout(15)->post("/sessions/{$session}/react", ['jid' => $jid, 'id' => $waId, 'from_me' => $fromMe, 'emoji' => $emoji])->throw()->json() ?? [];
    }

    public function revoke(string $session, string $jid, string $waId): array
    {
        return $this->http()->timeout(15)->post("/sessions/{$session}/revoke", ['jid' => $jid, 'id' => $waId])->throw()->json() ?? [];
    }

    /** Downloads a file received on WhatsApp from the gateway (and removes the gateway's copy). */
    public function fetchMedia(string $session, string $file): string
    {
        return $this->http()->timeout(120)->withHeaders(['Accept' => '*/*'])->get("/sessions/{$session}/media/{$file}", ['remove' => 1])->throw()->body();
    }

    /** Blue ticks for the customer's messages. */
    public function markRead(string $session, string $jid, array $ids): array
    {
        return $this->http()->timeout(15)->post("/sessions/{$session}/read", ['jid' => $jid, 'ids' => array_values($ids)])->throw()->json() ?? [];
    }

    /** Whether a number has WhatsApp. Returns null when it cannot be checked. */
    public function hasWhatsApp(string $session, string $phone): ?bool
    {
        try {
            return (bool) ($this->http()->timeout(15)->get("/sessions/{$session}/check/".preg_replace('/\D+/', '', $phone))->throw()->json('exists'));
        } catch (\Throwable) {
            return null;
        }
    }

    /** Sends a file (photo, video, PDF, any document) with an optional caption. */
    public function sendMedia(string $session, string $to, string $path, string $fileName, string $mime, string $caption = ''): array
    {
        $kind = str_starts_with($mime, 'image/') && ! str_ends_with($mime, 'gif') ? 'image' : (str_starts_with($mime, 'video/') ? 'video' : 'document');

        return $this->http()->timeout(90)->post("/sessions/{$session}/send", [
            'to' => $to, 'text' => $caption,
            'media' => ['data' => base64_encode((string) file_get_contents($path)), 'mimetype' => $mime, 'fileName' => $fileName, 'kind' => $kind],
        ])->throw()->json() ?? [];
    }

    public function sendText(string $session, string $to, string $text, bool $typing = false, ?array $quoted = null): array
    {
        return $this->http()->timeout(30)->post("/sessions/{$session}/send", array_filter(['to' => $to, 'text' => $text, 'typing' => $typing, 'quoted' => $quoted], fn ($v) => $v !== null))->throw()->json() ?? [];
    }
}
