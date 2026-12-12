<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    protected $guarded = [];
    protected $casts = ['sent_at' => 'datetime', 'send_after' => 'datetime', 'meta' => 'array', 'quote' => 'array', 'reactions' => 'array', 'revoked_at' => 'datetime', 'starred' => 'boolean'];

    public function hasFile(): bool
    {
        return $this->media_path !== null && $this->media_path !== '';
    }

    /** Short label for a message without text, e.g. "📷 Photo". */
    public function label(): string
    {
        return match ($this->type) {
            'image' => '📷 Photo', 'video' => '🎥 Video', 'audio' => ($this->meta['ptt'] ?? false) ? '🎤 Voice message' : '🎵 Audio',
            'document' => '📄 '.($this->media_name ?: 'Document'), 'sticker' => 'Sticker', 'location' => '📍 Location', 'contact' => '👤 Contact',
            default => '['.$this->type.']',
        };
    }

    /** What the AI reads for this message. */
    public function forAi(): string
    {
        $body = trim((string) $this->body);
        if ($this->type === 'text' || $this->type === null) {
            return $body;
        }
        $what = match ($this->type) {
            'image' => 'a photo', 'video' => 'a video', 'audio' => ($this->meta['ptt'] ?? false) ? 'a voice message (you cannot listen to it; ask them to type it)' : 'an audio file',
            'document' => 'a document'.($this->media_name ? " ({$this->media_name})" : ''), 'sticker' => 'a sticker', 'location' => 'a location', 'contact' => 'a contact card', default => 'a '.$this->type,
        };
        $who = $this->direction === 'in' ? 'The customer sent' : 'We sent';
        // What the AI already understood from the file (MediaReader): what a photo shows, a document's text, a voice message's words.
        if (! empty($this->meta['ai_text'])) {
            if ($this->type === 'audio') {
                $what = 'a voice message';
            }

            return "[{$who} {$what}. ".$this->meta['ai_text'].']'.($body !== '' && ! str_starts_with($body, '[') ? "\nWith it they wrote: ".$body : '');
        }

        return "[{$who} {$what}]".($body !== '' && ! str_starts_with($body, '[') ? ' '.$body : '');
    }

    public function filePath(): ?string
    {
        return $this->hasFile() ? \App\Support\Tenant::files($this->media_path) : null;
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }
}
