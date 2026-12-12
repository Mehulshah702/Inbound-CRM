<?php

namespace App\Pilot\Ai;

use App\Models\Message;
use App\Pilot\Knowledge\Extractor;
use Illuminate\Support\Facades\Log;

/**
 * Lets the AI team understand what customers send besides text:
 * - photos: the AI looks at them (a crop with spots, a product label, a payment screenshot) and notes what it sees;
 * - documents: the text of PDFs, Word, Excel, PowerPoint and text files is read;
 * - voice messages: written down (needs an OpenAI or Gemini key).
 * Each file is read once; the result is kept on the message (meta.ai_text), so later replies and other employees
 * reuse it. Message::forAi() puts it into the conversation the AI reads.
 */
class MediaReader
{
    private const MAX_PER_ROUND = 4;

    public function __construct(private LlmClient $llm)
    {
    }

    /** Read the files in these messages that have not been read yet. */
    public function prepare(iterable $messages): void
    {
        $done = 0;
        foreach ($messages as $m) {
            if ($done >= self::MAX_PER_ROUND) {
                break;
            }
            if (! $m instanceof Message || $m->direction !== 'in' || isset($m->meta['ai_text']) || isset($m->meta['ai_skip'])) {
                continue;
            }
            if (! in_array($m->type, ['image', 'sticker', 'document', 'audio'], true) || ! $m->filePath() || ! is_file($m->filePath())) {
                continue;
            }
            $done++;
            $this->read($m);
        }
    }

    public function read(Message $m): ?string
    {
        $path = $m->filePath();
        $mime = (string) ($m->media_mime ?: \App\Support\Mime::of($path, (string) $m->media_name));
        $text = null;
        $skip = null;
        try {
            if ($m->type === 'document') {
                $text = $this->document($path, (string) ($m->media_name ?: basename($path)));
            } elseif ($m->type === 'audio') {
                if (LlmClient::canHear()) {
                    $heard = $this->llm->hear($path, $mime);
                    $text = $heard !== '' ? 'They said: "'.mb_substr($heard, 0, 1500).'"' : null;
                } else {
                    $skip = 'no-voice-ai';
                }
            } elseif (str_starts_with($mime, 'image/') && LlmClient::provider() !== 'local') {
                $seen = $this->llm->see(self::PHOTO_PROMPT.($m->body ? "\nThe customer wrote with it: ".mb_substr((string) $m->body, 0, 300) : ''), $path, $mime === 'image/jpg' ? 'image/jpeg' : $mime, 400);
                $text = $seen !== '' ? 'What it shows: '.mb_substr($seen, 0, 900) : null;
            } else {
                $skip = 'no-ai';
            }
        } catch (\Throwable $e) {
            Log::info('[Pilot] could not read a file the customer sent: '.$e->getMessage());
            $skip = 'failed';
        }
        $meta = $m->meta ?? [];
        if ($text !== null && trim($text) !== '') {
            $meta['ai_text'] = $text;
        } elseif ($skip) {
            $meta['ai_skip'] = $skip;   // not retried every round; a new AI key does not re-read old files
        }
        $m->update(['meta' => $meta]);

        return $text;
    }

    public const PHOTO_PROMPT = 'A customer sent this picture to a business on WhatsApp. Describe it for the salesperson in at most 70 words: '
        .'what is in it; any product, brand, label or packet; any text you can read (prices, names, numbers); for plants, crops or animals any visible problem '
        .'(spots, pests, yellowing, wilting) and how bad it looks; for screenshots (payment, order, chat) the key details like amount, date and status. '
        .'Plain sentences. Say if the picture is unclear. Do not guess beyond what is visible.';

    private function document(string $path, string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && LlmClient::provider() !== 'local') {
            $seen = $this->llm->see(self::PHOTO_PROMPT, $path, 'image/'.($ext === 'jpg' ? 'jpeg' : $ext), 400);

            return $seen !== '' ? 'What it shows: '.mb_substr($seen, 0, 900) : null;
        }
        $r = Extractor::file($path, $name);
        $text = trim(preg_replace('/\s+/u', ' ', (string) ($r['text'] ?? '')));
        if ($text === '') {
            return 'It has no readable text (it may be scanned pictures).';
        }

        return 'Its text'.(mb_strlen($text) > 3500 ? ' (beginning)' : '').': '.mb_substr($text, 0, 3500);
    }
}
