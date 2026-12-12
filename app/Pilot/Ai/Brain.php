<?php

namespace App\Pilot\Ai;

use App\Models\KbArticle;
use App\Models\Product;
use App\Pilot\Settings;

/**
 * The thinking part shared by every AI employee.
 * With an API key it uses the chosen AI service; without one (or when the service fails)
 * it falls back to the built-in offline brain so the business never goes silent.
 */
class Brain
{
    public function __construct(private LlmClient $llm, private LocalBrain $local)
    {
    }

    public function mode(): string
    {
        return LlmClient::provider();
    }

    /** Decide how to answer a customer. Returns the normalised decision array (see LocalBrain::blank()). */
    /** The offline (no-AI) reply, used as a last resort when the AI service cannot be reached. */
    public function offlineConverse(array $ctx): array
    {
        return $this->local->converse($ctx);
    }

    public function converse(array $ctx): array
    {
        if ($this->mode() !== 'local') {
            try {
                try {
                    $ctx['web'] = $this->webAnswer($ctx);
                } catch (\Throwable $e) {
                    $ctx['web'] = null;   // a failed web lookup must not stop the reply
                }
                $raw = $this->llm->complete($this->salesPrompt($ctx), $ctx['history'], 1200);
                $data = LlmClient::json($raw);
                if ($data && ! empty($data['replies'] ?? $data['reply'] ?? null)) {
                    return $this->normalise($data, $ctx);
                }
                if (trim($raw) !== '' && ! str_contains($raw, '{')) {
                    return $this->normalise(['replies' => [trim($raw)]], $ctx);
                }
                // The service answered, but with nothing usable: treat as a transient hiccup and retry shortly.
                throw new AiBusy('The AI service gave an empty answer.');
            } catch (AiBusy $e) {
                throw $e;
            } catch (\Throwable $e) {
                // A key is set up but the service could not be reached. Do NOT answer the customer with the weak
                // offline brain in the owner's name — signal "busy" so the autopilot waits and tries again.
                \Illuminate\Support\Facades\Log::warning('[Pilot] AI reply could not be made (will retry): '.$e->getMessage());
                throw new AiBusy($e->getMessage(), 0, $e);
            }
        }

        return $this->local->converse($ctx);
    }

    /** Looks like a question that needs a fact (not "ok", "hi" or an order detail). */
    public static function isQuestion(string $t): bool
    {
        $t = mb_strtolower(trim($t));
        if (mb_strlen($t) < 10) {
            return false;
        }

        return str_contains($t, '?') || (bool) preg_match('/\b(what|how|why|which|when|where|who|can|does|do|is|are|should|kya|kaise|kyu|kyon|kitna|kitni|kab|kaun|kahan|konsa|su|shu|kevi|ketlu|kem|information|info|details|detail|jankari|jaankari|batao|bataiye|explain|use|uses|benefit|benefits|kaam|fayda|safe|dose|works)\b/u', $t);
    }

    /**
     * When Knowledge has nothing solid about the customer's question, the AI looks it up on the internet.
     * The answer is used for general facts only, and saved as a suggestion in Knowledge for the owner to check.
     */
    public function webAnswer(array $ctx): ?array
    {
        if (Settings::get('ai_web_fallback') === '0' || ! LlmClient::canSearch()) {
            return null;
        }
        $question = trim((string) collect($ctx['history'] ?? [])->where('role', 'user')->last()['content'] ?? '');
        $question = preg_replace('/^\[The customer sent [^\]]*\]\s*/', '', $question);
        if (! self::isQuestion($question)) {
            return null;
        }
        $hits = \App\Pilot\Knowledge\Knowledge::search($question, 3);
        if (($hits[0]['score'] ?? 0) >= 3.0) {
            return null;   // Knowledge already answers it
        }
        $key = 'pilot-web-'.md5(mb_strtolower($question));

        return \Illuminate\Support\Facades\Cache::remember($key, now()->addDays(7), function () use ($question) {
            $s = Settings::all();
            try {
                $r = $this->llm->research(
                    "You help the WhatsApp assistant of {$s['business_name']}".(trim((string) $s['business_about']) !== '' ? " ({$s['business_about']})" : '').'. '
                    .'A customer asked the question below. Search the web and give the factual answer in at most 90 words, from reliable sources (manufacturer, government, university, well-known references). '
                    .'Do not give prices, stock, offers or delivery times: those come only from the business. If you cannot find a reliable answer, reply with exactly NOT_FOUND.',
                    'Customer question: '.$question, 700);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::info('[Pilot] web answer failed: '.$e->getMessage());

                return null;
            }
            $text = trim((string) ($r['text'] ?? ''));
            if ($text === '' || str_contains($text, 'NOT_FOUND') || empty($r['web'])) {
                return null;
            }
            $source = $r['sources'][0]['url'] ?? null;
            // Save as a suggestion (switched off) so the owner can check it once and keep it.
            if (! \App\Models\KbArticle::where('question', mb_substr($question, 0, 500))->exists()) {
                $a = \App\Models\KbArticle::create(['category' => 'faq', 'question' => mb_substr($question, 0, 500), 'answer' => mb_substr($text, 0, 20000),
                    'origin' => 'web', 'source_url' => $source ? mb_substr($source, 0, 1000) : null, 'is_active' => false, 'always_use' => false]);
                \App\Pilot\Knowledge\Knowledge::indexArticle($a);
            }

            return ['answer' => $text, 'sources' => array_slice(array_column($r['sources'] ?? [], 'url'), 0, 3)];
        });
    }

    /** Free-form writing: follow-ups, ad copy, reports, task answers. */
    public function write(string $kind, array $data): string
    {
        if ($this->mode() !== 'local') {
            try {
                $system = "You work for the business below as its {$data['role']}. Write only the requested text, ready to use, no preamble.\n\n".self::businessBrief(implode(' ', array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $data))));
                $text = trim($this->llm->complete($system, [['role' => 'user', 'content' => $this->writePrompt($kind, $data)]], 1100));
                if ($text !== '') {
                    // Messages to customers read like a person wrote them.
                    return in_array($kind, ['followup', 'broadcast'], true) ? Style::clean($text) : $text;
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[Pilot] AI service failed, using offline brain: '.$e->getMessage());
            }
        }

        return $this->local->write($kind, $data);
    }

    /** The business, its products and the knowledge that matters for $about (a customer message, a task…). */
    public static function businessBrief(string $about = ''): string
    {
        $s = Settings::all();
        $lines = [
            'BUSINESS: '.$s['business_name'],
            'ABOUT: '.$s['business_about'],
            'CONTACT: '.trim(($s['business_phone'] ?? '').' '.($s['business_website'] ?? '')),
            'PRODUCTS:',
        ];
        foreach (Product::where('is_active', true)->get() as $p) {
            $tiers = collect((array) ($p->prices ?? []))->filter()->map(fn ($v, $k) => (Product::TYPES[$k] ?? $k).' Rs '.$v)->implode(', ');
            $lines[] = "- [{$p->sku}] {$p->name}: Rs {$p->price}".($tiers ? " ({$tiers})" : '').($p->mrp > $p->price ? " (MRP Rs {$p->mrp})" : '').', stock '.$p->stock.'. '.trim($p->description.' '.$p->benefits);
        }
        $lines[] = 'PAYMENT: '.($s['upi_id'] ? 'UPI (prepaid)' : 'prepaid on request').($s['cod_enabled'] === '1' ? ', Cash on Delivery' : '');
        $lines[] = 'SHIPPING: Rs '.$s['shipping_fee'].((float) $s['free_shipping_above'] > 0 ? ', free above Rs '.$s['free_shipping_above'] : '');
        if (trim((string) $s['approved_claims']) !== '') {
            $lines[] = 'APPROVED CLAIMS (say only these about results): '.$s['approved_claims'];
        }
        $lines[] = 'NEVER: '.$s['banned_claims'];
        $lines[] = 'KNOWLEDGE BASE (from the owner: answers, policies, files and the company website):';
        $lines[] = \App\Pilot\Knowledge\Knowledge::forPrompt($about);

        return implode("\n", $lines);
    }

    /** Which pipeline the lead in this conversation sits in (null = main). */
    private static function pipeOf(array $ctx): ?string
    {
        $l = $ctx['lead'] ?? null;

        return is_object($l) ? ($l->pipeline ?? null) : (is_array($l) ? ($l['pipeline'] ?? null) : null);
    }

    private function salesPrompt(array $ctx): string
    {
        $s = Settings::all();
        $lead = $ctx['lead'];
        $max = (int) $s['max_discount_percent'];
        // What the customer is talking about now: their last few messages pick the knowledge to use.
        $about = collect($ctx['history'] ?? [])->where('role', 'user')->take(-3)->pluck('content')->implode(' ');
        $files = \App\Pilot\Knowledge\Knowledge::sendableList();

        return "You are {$s['assistant_name']}, the WhatsApp sales and support assistant of {$s['business_name']}. "
            ."You chat with customers who came from social media ads. Your goal is to help them and close the order.\n\n"
            .self::businessBrief($about)."\n\n"
            .(! empty($ctx['away']) ? $ctx['away']."\n\n" : '')
            .(! empty($ctx['handover']) ? $ctx['handover']."\n\n" : '')
            .(! empty($ctx['web']['answer']) ? "FROM THE INTERNET (looked up just now because the knowledge base had nothing on this; use it for general facts about the question, in your own words; never for our prices, stock, offers or delivery promises):\n".$ctx['web']['answer']."\n\n" : '')
            .($files !== '' ? "FILES YOU CAN SEND (brochures, price lists, photos). Put a file's number in \"attachments\" when the customer asks for it or it clearly helps, e.g. they ask for the price list or a photo:\n{$files}\n\n" : '')
            .Style::CUSTOMER."\n\n"
            .(($ctype = \App\Models\Contact::find($lead['contact_id'] ?? 0)?->customer_type) ? 'CUSTOMER TYPE: '.(Product::TYPES[$ctype] ?? $ctype).'. Quote this type\'s price where PRODUCTS lists one; otherwise the normal price. Never tell a customer another type\'s price.'."\n\n" : 'CUSTOMER TYPE: not known. Quote the normal price; never share retailer, dealer or distributor prices.'."\n\n")
            ."WHAT WE KNOW ABOUT THIS CUSTOMER (from earlier messages; use it, do not ask again what is known):\n".Skills::profileForPrompt((array) ($ctx['profile'] ?? []))."\n\n"
            ."SALES SKILLS FOR THIS MOMENT:\n".Skills::forPrompt($ctx['skills'] ?? Skills::choose((string) ($ctx['text'] ?? ''), (array) $lead, (array) ($ctx['profile'] ?? [])))."\n\n"
            .(trim((string) ($s['sales_rules'] ?? '')) !== '' ? "THE OWNER'S OWN SALES RULES (follow these):\n".trim((string) $s['sales_rules'])."\n\n" : '')
            ."STAGES (the sales pipeline; set \"stage\" when the customer clearly moves to another one):\n".\App\Pilot\Pipeline::forPrompt(self::pipeOf($ctx))."\n\n"
            ."RULES:\n"
            ."- You are running this WhatsApp chat ON THE OWNER'S BEHALF, like a trusted salesperson who can close deals. Handle the whole conversation yourself and only involve the owner when you truly must (see the escalation rule). Dealer, wholesale and bulk-quantity enquiries are normal, everyday business here — answer them yourself from the price list, products and knowledge base; they are NOT a reason to call a person.\n"
            ."- This is an ongoing chat: read the whole history and continue from the last message. Greet or introduce yourself only on the very first message of a chat, never again later.\n"
            ."- Reply in the customer's own language and script".(trim((string) $s['languages']) !== '' ? " ({$s['languages']})" : '').".\n"
            ."- Use only facts from PRODUCTS, KNOWLEDGE BASE and (for general facts) FROM THE INTERNET. If you still do not know something only the business can tell (a trade or bulk price, stock or delivery of something not listed, a special request), tell the customer you are checking with the team and will reply shortly, and put the exact question for the owner in \"ask_owner\". Keep chatting normally; the owner's answer will be sent to them. Follow the brand voice and the 'when to call a person' rules in the knowledge base.\n"
            ."- Photos, documents and voice messages the customer sent appear in square brackets with what they show or say. Talk about them naturally, as if you saw or heard them yourself.\n"
            ."- If asked whether you are a bot, say honestly that you are the AI assistant of the store.\n"
            ."- You may offer at most {$max}% discount yourself. If the customer wants more, put the percent in discount_percent and say you are checking with the team.\n"
            ."- To place an order you need: product(s) and quantity, full name, full address with 6-digit pincode, payment method (upi or cod). Ask for the missing pieces one at a time. "
            ."When you have everything, repeat the order summary and ask the customer to confirm. Set order.confirmed=true only after the customer clearly confirms. Do not write payment details yourself; the system sends them.\n"
            ."- WHEN TO CALL THE OWNER (keep this rare — the owner trusts you to handle the rest):\n"
            ."    • The customer clearly insists on talking to a person/owner after you offered to help: set handoff=true (reason: wants a person).\n"
            ."    • A complaint, refund or return you cannot resolve from the knowledge base, or an angry customer: set handoff=true and add a ticket.\n"
            ."    • A decision only the owner can make — credit/udhaar terms, a special rate or deal beyond your limits, a legal or payment-terms question: set handoff=true with the reason, OR if it is just one missing fact, use ask_owner instead and keep chatting.\n"
            ."    • A specific price, stock or delivery you cannot find in the price list or knowledge base: DO NOT hand the chat over. Put the exact question in ask_owner, tell the customer you are confirming with the team and will reply shortly, and carry on with everything else.\n"
            ."- Negotiate and quote bulk/dealer prices yourself within your rules and discount limit, take the order, and confirm it. Only use discount_percent (to ask the owner) when the customer needs more than your {$max}% limit.\n"
            ."- TELL THE OWNER (set \"flag\" to a short line) only for things worth their attention: a confirmed order, a serious complaint, a big or hot dealer ready to buy, or a deal lost. Do not flag routine chat — handle it quietly.\n"
            ."- If the customer says stop / not interested, be polite, set opt_out=true for stop, stage=lost for not interested.\n\n"
            .'LEAD SO FAR: '.json_encode(['name' => $ctx['contact_name'], 'stage' => $lead['stage'], 'score' => $lead['score'], 'summary' => $lead['summary'], 'order_draft' => $ctx['memory']['order'] ?? null, 'open_orders' => $ctx['orders']], JSON_UNESCAPED_UNICODE)."\n\n"
            ."Answer with ONE JSON object only, no other text:\n"
            .'{"replies":["..."],"intent":"greeting|question|price|discount|order|payment|tracking|complaint|human|not_interested|other",'
            .'"language":"...","temperature":"hot|warm|cold","score":0-100,"stage":"one stage key from STAGES","summary":"one line about this lead",'
            .'"interest":"product they want","handoff":false,"handoff_reason":"","discount_percent":null,"opt_out":false,'
            .'"order":null or {"items":[{"sku":"...","qty":1}],"name":"","address":"","pincode":"","payment_method":"upi|cod","confirmed":false},'
            .'"profile":{"who":"","need":"","crop":"","place":"","language":"","tone":"","budget":"","objections":"","decision":"","stage_note":""} (only what you learned or what changed; leave the rest empty),'
            .'"ask_owner":"" or "the exact question for the owner",'
            .'"ticket":null or {"category":"complaint|return|question","subject":"..."},"attachments":[]}';
    }

    private function writePrompt(string $kind, array $d): string
    {
        return match ($kind) {
            'followup' => "Write one short WhatsApp follow-up message (max 300 characters) to {$d['name']}, in {$d['language']}. Goal: {$d['hint']}. "
                ."Context about the lead: {$d['summary']}. Be warm, not pushy, no false urgency. End with a simple question.\n\n".Style::CUSTOMER,
            'ad_copy' => "Write 3 ad copy variants for Instagram/Facebook click-to-WhatsApp ads. Brief: {$d['brief']}. For each: a hook line, primary text (max 60 words), headline, and call to action. Use only approved claims.",
            'broadcast' => "Write 2 WhatsApp broadcast message variants (max 400 characters each) for existing customers. Brief: {$d['brief']}. Include a one-word reply call to action. Sound like the owner writing to a customer they know, not like an advert.",
            'reel_script' => "Write a 30-second Reel script (hook, 3 scenes, voice-over, on-screen text, call to action to WhatsApp). Brief: {$d['brief']}.",
            'creative_brief' => "Write a creative brief for a designer: concept, visual, text on image, format sizes, do's and don'ts. Brief: {$d['brief']}.",
            'report_note' => "Here are today's numbers as JSON: {$d['numbers']}. Write a 4-line plain-language note for the owner: what went well, what needs attention, and one recommendation.",
            default => "Task from the owner: {$d['title']}\nDetails: {$d['details']}\nRelevant data: {$d['data']}\nDo the task and give the result clearly. If it needs an action you cannot take, say exactly what the owner should do.",
        };
    }

    private function normalise(array $d, array $ctx): array
    {
        $out = LocalBrain::blank($ctx);
        $replies = $d['replies'] ?? $d['reply'] ?? [];
        // Human, WhatsApp-sized replies: filler removed, Markdown turned into WhatsApp formatting, long blocks split.
        $out['replies'] = Style::replies(array_filter(array_map(fn ($r) => trim((string) $r), is_array($replies) ? $replies : [$replies])));
        foreach (['intent', 'language', 'summary', 'interest', 'handoff_reason'] as $k) {
            if (! empty($d[$k]) && is_string($d[$k])) {
                $out[$k] = mb_substr($d[$k], 0, 250);
            }
        }
        if (in_array($d['temperature'] ?? '', ['hot', 'warm', 'cold'])) {
            $out['temperature'] = $d['temperature'];
        }
        if (in_array($d['stage'] ?? '', \App\Pilot\Pipeline::aiKeys(self::pipeOf($ctx)), true)) {
            $out['stage'] = $d['stage'];
        }
        if (isset($d['score']) && is_numeric($d['score'])) {
            $out['score'] = max(0, min(100, (int) $d['score']));
        }
        $out['handoff'] = (bool) ($d['handoff'] ?? false);
        $out['opt_out'] = (bool) ($d['opt_out'] ?? false);
        $out['discount_percent'] = is_numeric($d['discount_percent'] ?? null) ? (int) $d['discount_percent'] : null;
        if (is_array($d['order'] ?? null) && ! empty($d['order']['items'])) {
            $out['order'] = $d['order'];
            $out['memory']['order'] = $d['order'];
        }
        if (is_array($d['ticket'] ?? null) && ! empty($d['ticket']['subject'])) {
            $out['ticket'] = $d['ticket'];
        }
        if (is_array($d['profile'] ?? null)) {
            $out['profile'] = $d['profile'];
        }
        if (is_string($d['ask_owner'] ?? null) && mb_strlen(trim($d['ask_owner'])) >= 8) {
            $out['ask_owner'] = mb_substr(trim($d['ask_owner']), 0, 600);
        }
        // Files to send: only ones the owner marked as sendable, at most three per reply.
        $ids = array_map('intval', array_filter((array) ($d['attachments'] ?? []), 'is_numeric'));
        $out['attachments'] = $ids ? \App\Models\KbSource::whereIn('id', $ids)->where('type', 'file')->where('shareable', true)->where('is_active', true)->limit(3)->pluck('id')->all() : [];

        return $out;
    }
}
