<?php

namespace App\Pilot\Leads;

use App\Models\Contact;
use App\Models\Prospect;
use App\Models\ProspectList;
use App\Pilot\Actions\Actions;
use App\Pilot\Ai\LlmClient;
use App\Pilot\Settings;
use App\Pilot\WhatsApp\Inbound;

/**
 * Finding leads: from a sheet (columns detected for you) or from Google (the AI searches the web).
 * Every lead gets a clean phone number, duplicates are dropped, and people already in Pilot are marked.
 */
class Finder
{
    public const FIELDS = ['name' => 'Name', 'company' => 'Business / shop', 'phone' => 'Phone', 'city' => 'City / area', 'address' => 'Address',
        'email' => 'Email', 'website' => 'Website', 'category' => 'Type / category', 'notes' => 'Notes'];

    private const GUESS = [
        'phone' => '/phone|mobile|mob\b|contact\s*no|whats\s*app|wa\s*no|number|cell|फोन|मोबाइल|નંબર/iu',
        'name' => '/^(name|full\s*name|contact\s*(person|name)|owner|person|customer|farmer|नाम|નામ)/iu',
        'company' => '/company|firm|shop|store|business|dealer|agency|organi[sz]ation|traders?|दुकान|फर्म/iu',
        'city' => '/city|town|village|district|area|location|taluka|tehsil|place|गांव|शहर|જિલ્લો|ગામ/iu',
        'address' => '/address|addr|पता|સરનામું/iu',
        'email' => '/e-?mail/i',
        'website' => '/website|web\s*site|url|link/i',
        'category' => '/category|type|segment|industry|crop/i',
        'notes' => '/note|remark|comment|detail|description/i',
    ];

    /** Which column holds what, guessed from the header (and from the values when the header says little). */
    public static function guessMapping(array $header, array $sample): array
    {
        $map = [];
        foreach ($header as $i => $h) {
            foreach (self::GUESS as $field => $re) {
                if (! isset($map[$field]) && trim((string) $h) !== '' && preg_match($re, (string) $h)) {
                    $map[$field] = $i;
                    break;
                }
            }
        }
        if (! isset($map['phone'])) {   // a column whose values look like phone numbers
            foreach (array_keys($header) as $i) {
                $vals = array_filter(array_map(fn ($r) => (string) ($r[$i] ?? ''), $sample));
                if ($vals && count(array_filter($vals, fn ($v) => strlen(preg_replace('/\D/', '', $v)) >= 10)) >= max(1, count($vals) * 0.6)) {
                    $map['phone'] = $i;
                    break;
                }
            }
        }

        return $map;
    }

    /** True when the first row looks like a header rather than data. */
    public static function hasHeader(array $first): bool
    {
        $digits = count(array_filter($first, fn ($v) => strlen(preg_replace('/\D/', '', (string) $v)) >= 10));
        $words = count(array_filter($first, fn ($v) => preg_match('/[a-z\x{0900}-\x{0AFF}]{3,}/iu', (string) $v)));

        return $digits === 0 && $words > 0;
    }

    public static function phone(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        // A cell can hold two numbers ("98250 11111 / 98250 22222"): take the first mobile-looking one.
        foreach (preg_split('#[/,;|]|\s{2,}#', $raw) as $part) {
            $d = Actions::normalisePhone($part);
            if (strlen($d) >= 11 && strlen($d) <= 15) {
                return $d;
            }
        }

        return null;
    }

    /** Adds leads to a list: cleans numbers, drops duplicates (in the list and the sheet), marks people already in Pilot. */
    public static function add(ProspectList $list, array $items, array $opt = []): array
    {
        $seen = Prospect::where('prospect_list_id', $list->id)->whereNotNull('phone_key')->pluck('phone_key')->flip()->all();
        // "Skip ones already in the Lead Bank": a number saved in any other list is not added again.
        $bank = ! empty($opt['bank_dupes']) ? Prospect::where('prospect_list_id', '!=', $list->id)->whereNotNull('phone_key')->pluck('phone_key')->flip()->all() : [];
        $added = $dupes = $noPhone = $inBank = 0;
        $made = [];
        foreach ($items as $it) {
            $phone = self::phone($it['phone'] ?? null);
            if (! $phone) {
                $noPhone++;
                if (empty($it['keep_without_phone'])) {
                    continue;
                }
            }
            $key = $phone ? Inbound::phoneKey($phone) : null;
            if ($key && isset($seen[$key])) {
                $dupes++;

                continue;
            }
            if ($key && isset($bank[$key])) {
                $inBank++;

                continue;
            }
            $contact = $key ? Contact::where('phone_key', $key)->first() : null;
            $made[] = Prospect::create([
                'prospect_list_id' => $list->id,
                'name' => self::cut($it['name'] ?? null, 150), 'company' => self::cut($it['company'] ?? null, 150), 'phone' => $phone, 'phone_key' => $key,
                'email' => self::cut($it['email'] ?? null, 150), 'city' => self::cut($it['city'] ?? null, 120), 'address' => self::cut($it['address'] ?? null, 300),
                'website' => self::cut($it['website'] ?? null, 300), 'category' => self::cut($it['category'] ?? null, 150), 'notes' => self::cut($it['notes'] ?? null, 2000),
                'source_url' => self::cut($it['source_url'] ?? null, 500), 'fit' => isset($it['fit']) ? max(0, min(100, (int) $it['fit'])) : null,
                'fit_reason' => self::cut($it['fit_reason'] ?? null, 300), 'extra' => $it['extra'] ?? null,
                'status' => $contact ? 'existing' : 'new', 'contact_id' => $contact?->id,
            ]);
            if ($key) {
                $seen[$key] = true;
            }
            $added++;
        }

        return ['added' => $added, 'duplicates' => $dupes, 'no_phone' => $noPhone, 'in_bank' => $inBank, 'ids' => array_map(fn ($p) => $p->id, $made)];
    }

    private static function cut($v, int $n): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, $n);
    }

    // ---------------------------------------------------------------- Google

    /**
     * Finds businesses on the web with the AI's web search. Returns items for add() plus the sources.
     * The AI is told to list only businesses it found on the pages, with the page link, and never to invent numbers.
     */
    public static function google(string $what, string $where, int $count, string $hints = ''): array
    {
        $count = max(5, min(40, $count));
        $llm = app(LlmClient::class);
        if (LlmClient::provider() === 'local') {
            throw new \RuntimeException('Searching Google needs an AI key (Claude, OpenAI or Gemini). Add one in Settings → AI.');
        }
        if (! LlmClient::canSearch()) {
            throw new \RuntimeException('The chosen AI model cannot search the web. In Settings → AI pick Claude, OpenAI or Gemini with web search.');
        }
        $biz = trim(Settings::get('business_name').'. '.Settings::get('business_about'));
        $system = 'You are a careful lead researcher for an Indian business. Search the web (Google Maps listings, IndiaMART, JustDial, TradeIndia, company websites, directories) '
            .'and list real businesses that match the request. Rules: list only businesses you actually found on a page in your search results; copy phone numbers exactly as published; '
            .'never invent, guess or complete a phone number; prefer mobile numbers; include the page URL where you found each one. '
            .'Reply with JSON only: {"leads":[{"company":"","name":"contact person or empty","phone":"","city":"","address":"","website":"","category":"","source_url":"","fit":0-100,"fit_reason":"one short line"}]}';
        $prompt = "Our business: {$biz}\n\nFind about {$count} {$what}".($where !== '' ? " in {$where}" : '').'.'
            .($hints !== '' ? "\nAlso: {$hints}" : '')
            ."\n\nfit = how likely they are to buy from us (100 = perfect match), with a short reason.";
        $r = $llm->research($system, $prompt, 6000);
        $json = self::json((string) ($r['text'] ?? ''));
        $items = [];
        foreach ((array) ($json['leads'] ?? []) as $l) {
            if (! is_array($l) || empty($l['phone']) && empty($l['company'])) {
                continue;
            }
            $l['keep_without_phone'] = false;
            $items[] = $l;
        }

        return ['items' => $items, 'sources' => $r['sources'] ?? [], 'web' => (bool) ($r['web'] ?? false)];
    }

    public static function json(string $text): array
    {
        $text = trim(preg_replace('/^```(?:json)?|```$/m', '', $text));
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false) {
            return [];
        }
        $d = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($d) ? $d : [];
    }

    // ---------------------------------------------------------------- AI fit score

    /** Rates how well each lead fits the business (0-100) with a one-line reason. Up to 40 leads per call. */
    public static function score(iterable $prospects): int
    {
        if (LlmClient::provider() === 'local') {
            throw new \RuntimeException('Scoring needs an AI key. Add one in Settings → AI.');
        }
        $rows = [];
        $byId = [];
        foreach ($prospects as $p) {
            $byId[$p->id] = $p;
            $rows[] = ['id' => $p->id, 'name' => $p->name, 'company' => $p->company, 'city' => $p->city, 'category' => $p->category, 'notes' => mb_substr((string) $p->notes, 0, 200), 'website' => $p->website];
        }
        if (! $rows) {
            return 0;
        }
        $biz = trim(Settings::get('business_name').'. '.Settings::get('business_about'));
        $text = app(LlmClient::class)->complete(
            'You judge sales leads for this business: '.$biz.'. For each lead give fit 0-100 (how likely they buy from us) and a short reason (max 12 words). '
            .'Use only what is given; unknown means a middle score. Reply JSON only: {"scores":[{"id":1,"fit":70,"reason":"..."}]}',
            [['role' => 'user', 'content' => json_encode($rows, JSON_UNESCAPED_UNICODE)]],
            3000
        );
        $n = 0;
        foreach ((array) (self::json($text)['scores'] ?? []) as $s) {
            if (isset($s['id'], $byId[$s['id']])) {
                $byId[$s['id']]->update(['fit' => max(0, min(100, (int) ($s['fit'] ?? 50))), 'fit_reason' => mb_substr((string) ($s['reason'] ?? ''), 0, 300)]);
                $n++;
            }
        }

        return $n;
    }

    // ---------------------------------------------------------------- WhatsApp check

    /** Asks WhatsApp which numbers exist (needs a connected number). */
    public static function checkWhatsApp(iterable $prospects, \App\Models\Channel $channel): array
    {
        $gw = app(\App\Pilot\WhatsApp\GatewayClient::class);
        $yes = $no = $err = 0;
        foreach ($prospects as $p) {
            if (! $p->phone) {
                continue;
            }
            $r = $gw->hasWhatsApp($channel->session_key, $p->phone);
            if ($r === null) {
                $err++;
                if ($err >= 3 && $yes + $no === 0) {
                    throw new \RuntimeException('Could not check numbers. Is the WhatsApp number connected?');
                }

                continue;
            }
            $p->update(['wa' => $r ? 'yes' : 'no']);
            $r ? $yes++ : $no++;
        }

        return ['yes' => $yes, 'no' => $no, 'errors' => $err];
    }
}
