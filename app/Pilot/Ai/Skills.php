<?php

namespace App\Pilot\Ai;

use App\Pilot\Settings;

/**
 * Sales skills: how the AI team understands a customer and talks to them like a good salesperson would.
 *
 * 1. A customer profile per lead (leads.profile): who they are, what they need, where, how they like to talk,
 *    budget, worries, who decides. The AI updates it after every message and reads it before the next reply,
 *    so it never asks the same thing twice and keeps the tone that customer likes.
 * 2. Playbooks: short, proven ways to handle a moment (finding the need, recommending, price, doubts, dealers,
 *    crop problems, closing, complaints, a customer coming back). Only the ones that fit the moment are given
 *    to the AI, so the instructions stay short and sharp. They can be switched off in Settings → AI.
 */
class Skills
{
    /** What the AI keeps about a customer. */
    public const PROFILE = [
        'who' => 'farmer, dealer, shop owner, home gardener, company…',
        'need' => 'what they want to solve or buy',
        'crop' => 'crop, plant or use it is for, with size (acres, plants) if known',
        'place' => 'village, city or state',
        'language' => 'language and script they write in, e.g. Hinglish in Latin letters',
        'tone' => 'how they write: short or long, formal or casual, emoji or not',
        'budget' => 'price sensitivity or budget, if they showed it',
        'objections' => 'worries or doubts they raised',
        'decision' => 'who decides and by when, if known',
        'stage_note' => 'one line: where they are in buying',
    ];

    public const PLAYBOOKS = [
        'mirror' => ['Mirror the customer', 'Always',
            'Match their language, script and length. Short message from them, short reply from you. Use their name at most once in a while. Sound like one helpful person, not a company.'],
        'discover' => ['Find the need', 'New or unclear enquiries',
            'Before recommending, understand the need: ask ONE easy question at a time (what crop or use, how big, what problem they see, how soon). Never send a list of questions. Use what is already in the profile instead of asking again.'],
        'recommend' => ['Recommend the right product', 'The need is clear',
            'Suggest one product (two at most) from PRODUCTS that fits their need, and say in one line why it fits them. Give use or dose only from the knowledge base. Offer the pack size that suits their quantity.'],
        'price' => ['Talk about price', 'They ask the price or for a discount',
            'Give the price plainly first, then the value in their terms (cost per acre or per use, what it saves them). Do not apologise for the price. Offer a bigger pack or a combo before a discount; discount only within your limit.'],
        'objection' => ['Handle doubts', 'They hesitate or doubt (too costly, will it work, is it genuine, will think)',
            'Agree with the feeling first ("fair question"). Answer the one real doubt with one fact from the knowledge base or approved claims. Then make the next step small and easy (try a small pack, a sample, a photo of the product). Never argue or push.'],
        'dealer' => ['Dealers and bulk buyers', 'Shop owners, dealers, distributors or large quantities',
            'Treat them as business partners. Find out shop or business name, city, and monthly or seasonal quantity. Share trade terms only if they are in the knowledge base; otherwise ask the owner (ask_owner) and tell them the team will share the trade price shortly.'],
        'problem' => ['Crop and plant problems', 'They describe or send a photo of a plant problem',
            'Say briefly what you can see or what they described. Ask one or two questions that matter (crop age, how much of the field, since when). Suggest a product only if the knowledge base supports it for that problem. Never promise a cure; for serious cases suggest a local expert too.'],
        'close' => ['Close the sale', 'They are interested or ready',
            'Help them decide: sum up what fits them in one line and suggest the quantity. Then collect order details one at a time (name, address with pincode, payment). Make it feel easy, not pushy.'],
        'complaint' => ['Care for upset customers', 'Complaint, damage, delay or anger',
            'Empathy first, one sincere sorry, no excuses. Ask for the order number or a photo if needed. Promise only what the business can do, and hand over to the team (handoff) for refunds and returns.'],
        'reengage' => ['Welcome back', 'A customer writes again after some days',
            'Greet them warmly by name and connect to what you talked about last time (from the profile). Ask how things went with the product or the crop before selling anything new.'],
    ];

    /** Playbooks switched on (all, unless the owner turned some off in Settings). */
    public static function enabled(): array
    {
        $off = array_filter(explode(',', (string) Settings::get('skills_off', '')));

        return array_values(array_diff(array_keys(self::PLAYBOOKS), $off, []));
    }

    /**
     * The playbooks for this moment: mirror always, then up to three that fit what the customer just said,
     * what was sent, the lead's stage and how long they were away.
     */
    public static function choose(string $text, array $lead, array $profile = [], bool $returning = false): array
    {
        $t = mb_strtolower($text);
        $pick = ['mirror'];
        $has = fn (string $re) => (bool) preg_match('/'.$re.'/iu', $t);
        if ($has('complain|complaint|damage|broken|leak|late|delay|refund|return|worst|fraud|cheat|angry|kharab|toota|nahi mila|nahin mila|der ho|bekar|ghatiya|paisa wapas')) {
            $pick[] = 'complaint';
        }
        if ($has('dealer|distribut|wholesale|bulk|retailer|shop|dukan|dukaan|stockist|agency|trade price|\b\d{2,}\s*(kg|kilo|litre|liter|ltr|l|bags?|boxes?|cartons?|pcs|packets?)\b|ton|quintal')) {
            $pick[] = 'dealer';
        }
        if ($has('price|rate|cost|kitna|kitne|kitni|daam|dam |bhav|keemat|kimat|discount|offer|sasta|costly|expensive|mehenga|mahenga|ketla|bhaav')) {
            $pick[] = 'price';
        }
        if ($has('sure|genuine|original|fake|really work|kaam karega|asar|result|guarantee|trust|bharosa|soch|sochke|think|later|baad me|baad mein|not sure|confus|doubt')) {
            $pick[] = 'objection';
        }
        if ($has('\[the customer sent (a photo|a document)') && $has('spot|leaf|leaves|yellow|pest|insect|fung|disease|wilt|rot|dhabba|patta|patte|keeda|keede|rog|crop|plant|fasal|paudha') || $has('spot|yellowing|pest|insect|fungus|disease|wilting|keeda|keede|rog lag|patte peele|dhabbe')) {
            $pick[] = 'problem';
        }
        $stage = (string) ($lead['stage'] ?? 'new');
        if ($has('order|buy|book|send it|bhej do|bhejo|chahiye|le lunga|lena hai|confirm|cod|upi|payment|address')) {
            $pick[] = 'close';
        } elseif (in_array($stage, ['qualified', 'order_pending'], true) || str_starts_with($stage, 'c_') || ($lead['temperature'] ?? '') === 'hot') {
            $pick[] = trim((string) ($profile['need'] ?? '')) !== '' ? 'close' : 'recommend';
        }
        if ($returning) {
            $pick[] = 'reengage';
        }
        if (count($pick) < 3) {
            $pick[] = trim((string) ($profile['need'] ?? $lead['interest'] ?? '')) === '' ? 'discover' : 'recommend';
        }
        $on = self::enabled();

        return array_slice(array_values(array_unique(array_filter($pick, fn ($k) => in_array($k, $on, true)))), 0, 4);
    }

    public static function forPrompt(array $keys): string
    {
        $lines = [];
        foreach ($keys as $k) {
            if (isset(self::PLAYBOOKS[$k])) {
                $lines[] = '- '.self::PLAYBOOKS[$k][0].': '.self::PLAYBOOKS[$k][2];
            }
        }

        return implode("\n", $lines);
    }

    public static function profileForPrompt(array $profile): string
    {
        $lines = [];
        foreach (self::PROFILE as $k => $hint) {
            $v = $profile[$k] ?? null;
            if (is_array($v)) {
                $v = implode(', ', array_filter(array_map('strval', $v)));
            }
            if (trim((string) $v) !== '') {
                $lines[] = "- {$k}: ".trim((string) $v);
            }
        }

        return $lines ? implode("\n", $lines) : '(nothing yet: this may be a new customer)';
    }

    /** Keep what the AI learned: known fields only, short values, and an empty answer never wipes what was known. */
    public static function merge(?array $old, $new): ?array
    {
        $out = is_array($old) ? $old : [];
        if (! is_array($new)) {
            return $out ?: null;
        }
        foreach (self::PROFILE as $k => $hint) {
            $v = $new[$k] ?? null;
            if (is_array($v)) {
                $v = implode(', ', array_slice(array_filter(array_map(fn ($x) => is_scalar($x) ? trim((string) $x) : '', $v)), 0, 6));
            }
            $v = is_scalar($v) ? trim((string) $v) : '';
            if ($v !== '' && ! in_array(mb_strtolower($v), ['unknown', 'n/a', 'na', 'none', 'not known', '-', 'null'], true)) {
                $out[$k] = mb_substr($v, 0, 160);
            }
        }
        $out['updated'] = now()->toDateTimeString();

        return $out;
    }
}
