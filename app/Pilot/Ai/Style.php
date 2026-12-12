<?php

namespace App\Pilot\Ai;

/**
 * How every AI employee writes: like a person on WhatsApp, not like an AI.
 * The rules go into every prompt, and every reply is cleaned up before it is sent (filler removed,
 * Markdown turned into WhatsApp formatting, long walls of text split into a few short messages).
 * Your own "Brand voice" note in Knowledge comes on top of these rules.
 */
class Style
{
    /** For messages to customers on WhatsApp. */
    public const CUSTOMER = <<<'TXT'
HOW YOU WRITE (you are a person at this business chatting on WhatsApp, not a bot):
- Short. Usually one or two lines per message, at most about 40 words. Send 1 to 3 messages, never a long block.
- Answer exactly what was asked first, then at most one helpful next step. One question per message, at the end.
- Sound like a real salesperson: warm, simple everyday words, contractions, the customer's name now and then (not every message). Polite Indian business tone ("ji" is fine in Hindi/Hinglish).
- Write in the customer's language and script, and match how they write (Hinglish stays Hinglish, Gujarati stays Gujarati). Mirror their length: a short question gets a short answer.
- WhatsApp formatting only: *bold* for a price or key word, at most one or two per message. No headings, no #, no **double stars**, no tables, no links unless asked.
- A list only for 3 or more items (products, prices, steps): one item per line starting with "• ", at most 5 lines, no extra commentary around it.
- Prices like ₹650. No long greetings, no "Dear customer", no signatures.
- Never say: "As an AI", "I hope this helps", "Feel free to", "Great question", "Certainly!", "Absolutely!", "I understand your concern", "Thank you for reaching out", "Is there anything else I can help you with?". Do not repeat back what the customer said.
- At most one emoji in a whole reply, and only if the customer uses emojis or it is a greeting.

STRUCTURE (when you give product details, a price list, how to use, or an answer with several facts):
- Put it in one tidy message, at most 8 short lines, like this:
  *Product name* (pack size)
  • what it does for them, in one line
  • how to use or dose, only if asked or needed
  Price: *₹650*
- Then a separate short message with one simple question that moves things forward.
- Several products: one line each, "• Name, pack: ₹price", then the question. Keep greetings and small talk to plain one-liners.
TXT;

    /** For the Director and colleagues: tasks, reports, conversations, meetings. */
    public const TEAM = <<<'TXT'
HOW YOU WRITE: like a capable colleague replying to the Director on chat, not like an AI. Short and human: usually 1 to 3 sentences, lead with the answer or the result, then only the details that matter. No paragraphs of explanation for a simple ask. Everyday words, no filler, no "Certainly!", "Great question", "I hope this helps" or "As an AI". No headings or Markdown unless a document or report was asked for; a short list is fine for several items. Write in the language you were addressed in.
TXT;

    private const FILLER = [
        // whole sentences that add nothing
        '/\s*(?:I hope (?:this|that) helps!?|Hope (?:this|that) helps!?)[.!]?/iu',
        '/\s*(?:Please )?(?:feel free to|do not hesitate to|don\'t hesitate to) (?:reach out|contact us|ask|let (?:me|us) know)[^.!?\n]*[.!?]?/iu',
        '/\s*(?:Let me know|Please let (?:me|us) know) if (?:you have|there (?:is|are)) any (?:other|more|further) questions?[^.!?\n]*[.!?]?/iu',
        '/\s*Is there anything else (?:I|we) can (?:help|assist) you with(?: today)?\??/iu',
        '/\s*(?:As an AI(?: language model| assistant)?|As a virtual assistant),?\s*/iu',
        '/^[ \t]*\*{0,2}(?:Certainly|Absolutely|Of course|Great question|Good question|Sure thing)[!.,]\*{0,2}[ \t]*/imu',
        '/^[ \t]*Thank you for (?:reaching out|contacting us|your (?:message|query|inquiry|enquiry))[!.,]?[ \t]*/imu',
        '/^[ \t]*I (?:completely |totally )?understand your concern[s]?[.,!]?[ \t]*/imu',
    ];

    /** Cleans one message: filler out, WhatsApp formatting in. */
    public static function clean(string $text): string
    {
        $t = str_replace("\r", '', trim($text));
        foreach (self::FILLER as $re) {
            $t = preg_replace($re, ' ', $t) ?? $t;
        }
        $t = preg_replace('/^[ \t]+/m', '', $t) ?? $t;
        $t = preg_replace('/^#{1,6}\s*(.+?)\s*#*$/m', '*$1*', $t) ?? $t;     // headings → bold line
        $t = preg_replace('/\*\*(.+?)\*\*/s', '*$1*', $t) ?? $t;              // **bold** → *bold*
        $t = preg_replace('/__(.+?)__/s', '_$1_', $t) ?? $t;
        $t = preg_replace('/^\s*[-*]\s+/m', '• ', $t) ?? $t;                   // Markdown bullets → •
        $t = preg_replace('/\[([^\]]+)\]\((https?:[^)]+)\)/', '$1: $2', $t) ?? $t; // [text](url)
        $t = preg_replace('/^\s*\|.*\|\s*$/m', '', $t) ?? $t;                  // table rows
        $t = preg_replace('/[ \t]{2,}/', ' ', $t) ?? $t;
        $t = preg_replace('/\n{3,}/', "\n\n", $t) ?? $t;
        $t = preg_replace('/^[ \t]+|[ \t]+$/m', '', $t) ?? $t;

        return trim(self::fewerEmoji($t));
    }

    /** Customer replies: cleaned, and long blocks split into at most 3 short WhatsApp messages. */
    public static function replies(array $replies, int $max = 3): array
    {
        $parts = [];
        foreach ($replies as $r) {
            $r = self::clean((string) $r);
            if ($r === '') {
                continue;
            }
            foreach (self::split($r) as $p) {
                $parts[] = $p;
            }
        }
        if (count($parts) > $max) {
            // Keep the first messages as they are and join the rest into the last one.
            $parts = array_merge(array_slice($parts, 0, $max - 1), [implode("\n", array_slice($parts, $max - 1))]);
        }

        return array_values($parts);
    }

    /** A long message becomes a few shorter ones at paragraph, then sentence, boundaries. Lists stay together. */
    private static function split(string $t, int $limit = 320): array
    {
        if (mb_strlen($t) <= $limit) {
            return [$t];
        }
        $out = [];
        foreach (preg_split('/\n\s*\n/', $t) as $para) {
            $para = trim($para);
            if ($para === '') {
                continue;
            }
            $isList = (bool) preg_match('/^\s*(•|\d+[.)])\s/m', $para);
            if (mb_strlen($para) <= $limit || $isList) {
                $out[] = $para;

                continue;
            }
            $buf = '';
            foreach (preg_split('/(?<=[.!?।])\s+/u', $para) as $s) {
                if ($buf !== '' && mb_strlen($buf.' '.$s) > $limit) {
                    $out[] = $buf;
                    $buf = $s;
                } else {
                    $buf = trim($buf.' '.$s);
                }
            }
            if ($buf !== '') {
                $out[] = $buf;
            }
        }

        return $out ?: [$t];
    }

    /** At most two emoji in one message. */
    private static function fewerEmoji(string $t): string
    {
        $n = 0;

        return preg_replace_callback('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]\x{FE0F}?/u', function ($m) use (&$n) {
            return ++$n <= 2 ? $m[0] : '';
        }, $t) ?? $t;
    }
}
