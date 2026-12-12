<?php

namespace App\Pilot\Ai;

use App\Models\KbArticle;
use App\Models\Product;
use App\Pilot\Settings;

/**
 * Offline brain: rules, the knowledge base and a guided order flow. No internet or API key needed.
 * It is deliberately simple; connect an AI service in Settings for natural, multilingual conversations.
 */
class LocalBrain
{
    private string $lang = 'en';

    public static function blank(array $ctx): array
    {
        return [
            'replies' => [],
            'intent' => 'other',
            'language' => $ctx['language'] ?? 'English',
            'temperature' => $ctx['lead']['temperature'] ?? 'warm',
            'score' => (int) ($ctx['lead']['score'] ?? 30),
            'stage' => null,
            'summary' => $ctx['lead']['summary'] ?? null,
            'interest' => $ctx['lead']['interest'] ?? null,
            'handoff' => false,
            'handoff_reason' => null,
            'discount_percent' => null,
            'opt_out' => false,
            'order' => null,
            'ticket' => null,
            'payment_claim' => false,
            'memory' => $ctx['memory'] ?? [],
            'attachments' => [],
            'profile' => null,
            'ask_owner' => null,
        ];
    }

    private function t(string $en, string $hi): string
    {
        return $this->lang === 'en' ? $en : $hi;
    }

    private function has(string $text, string $pattern): bool
    {
        return (bool) preg_match('/(?<![a-z])('.$pattern.')(?![a-z])/iu', $text);
    }

    public function converse(array $ctx): array
    {
        $text = trim((string) $ctx['text']);
        $low = mb_strtolower($text);
        $d = self::blank($ctx);
        $hinglish = $this->has($low, 'kya|hai|kitna|kitne|chahiye|bhai|nahi|kaise|karo|kab|hoga|mujhe|haan|bhej|daam|lena|kar diya|batao');
        $this->lang = (preg_match('/\p{Devanagari}/u', $text) || $hinglish) ? 'hi' : (($ctx['language'] ?? '') === 'Hinglish' && str_word_count($low) < 7 ? 'hi' : 'en');
        $d['language'] = $this->lang === 'en' ? 'English' : 'Hinglish';

        $products = Product::where('is_active', true)->get();
        $name = $ctx['contact_name'] ? ' '.explode(' ', $ctx['contact_name'])[0] : '';
        $order = $d['memory']['order'] ?? null;
        $business = Settings::get('business_name');

        if ($this->has($low, 'stop|unsubscribe|band karo|mat bhejo')) {
            $d['intent'] = 'not_interested';
            $d['opt_out'] = true;
            $d['stage'] = 'lost';
            $d['replies'][] = $this->t('Understood, we will not message you again. Thank you!', 'Theek hai, hum aapko dobara message nahi karenge. Dhanyavaad!');

            return $d;
        }

        if ($this->has($low, 'human|agent|real person|call me|talk to (someone|owner|manager|a person)|customer care|insaan|baat karni|phone karo|call karo')) {
            return $this->handoff($d, 'human', 'Customer asked to talk to a person', $this->t("Sure{$name}, I am connecting you with our team. Someone will reply here shortly.", "Zaroor{$name}, main aapko hamari team se connect kar raha hoon. Thodi der mein reply aayega."));
        }

        if ($this->has($low, 'complaint|damaged|broken|defective|defect|refund|return|wrong (item|product)|not working|fake|cheat|fraud|kharab|toota|tuta|wapas|replace')) {
            $d['ticket'] = ['category' => $this->has($low, 'refund|return|wapas|replace') ? 'return' : 'complaint', 'subject' => mb_substr(trim((string) strrchr("\n".$text, "\n")), 0, 120)];
            $d['temperature'] = 'hot';

            return $this->handoff($d, 'complaint', 'Complaint or return request', $this->t("I am sorry about this{$name}. I have raised it with our support team and they will sort it out with you here.", "Iske liye maafi chahte hain{$name}. Maine support team ko bata diya hai, woh yahin aapki madad karenge."));
        }

        if ($this->has($low, 'dealer|dealership|wholesale|bulk|distributor|reseller|franchise')) {
            $d['score'] = max($d['score'], 80);
            $d['temperature'] = 'hot';

            return $this->handoff($d, 'question', 'Bulk / dealer enquiry', $this->t("Great{$name}! For bulk and dealer pricing our team will share the details with you here shortly.", "Bahut badhiya{$name}! Bulk aur dealer rate ke liye hamari team thodi der mein yahin details bhejegi."));
        }

        if ($ctx['orders'] && $this->has($low, 'track|tracking|where is my order|order status|kab aayega|kab milega|kab tak|dispatch|shipped')) {
            $o = $ctx['orders'][0];
            $d['intent'] = 'tracking';
            $d['replies'][] = $o['tracking_no']
                ? $this->t("Your order {$o['number']} is {$o['status']}. Courier: {$o['courier']}, tracking no: {$o['tracking_no']}.", "Aapka order {$o['number']} {$o['status']} hai. Courier: {$o['courier']}, tracking no: {$o['tracking_no']}.")
                : $this->t("Your order {$o['number']} is {$o['status']}. I will share the tracking number as soon as it ships.", "Aapka order {$o['number']} abhi {$o['status']} hai. Dispatch hote hi tracking number bhej dunga.");

            return $d;
        }

        if ($this->has($low, 'paid|payment done|payment kar diya|pay kar diya|bhej diya|transferred|screenshot|done payment') && collect($ctx['orders'])->contains('payment_status', 'pending')) {
            $d['intent'] = 'payment';
            $d['payment_claim'] = true;
            $d['replies'][] = $this->t('Thank you! Our team is verifying the payment and I will confirm your order right after.', 'Dhanyavaad! Hamari team payment verify kar rahi hai, uske turant baad order confirm kar dunga.');

            return $d;
        }

        // Mid-order questions about discounts are answered below; the order in progress is kept.
        if ($order && ! empty($order['ask']) && ! $this->has($low, 'discount|offer|coupon|kam karo|kuch kam|best price|last price')) {
            $before = $order;
            $out = $this->orderFlow($d, $order, $text, $low, $products);
            $after = $out['memory']['order'] ?? null;
            // Same question asked again with nothing new learned: after two tries, bring in a person.
            if (is_array($after) && ($after['ask'] ?? null) === ($before['ask'] ?? null) && empty($out['order'])
                && array_diff_key($after, ['stuck' => 1]) == array_diff_key($before, ['stuck' => 1])) {
                $stuck = (int) ($before['stuck'] ?? 0) + 1;
                $out['memory']['order']['stuck'] = $stuck;
                if ($stuck >= 2) {
                    $out['replies'] = [];

                    return $this->handoff($out, 'order', 'Order chat got stuck at "'.$after['ask'].'": "'.mb_substr($text, 0, 60).'"', $this->t('Let me get our team to help you complete this order. They will reply here shortly.', 'Order poora karne ke liye main team ko bula raha hoon. Woh thodi der mein yahin reply karenge.'));
                }
            } elseif (is_array($after)) {
                $out['memory']['order']['stuck'] = 0;
            }

            return $out;
        }

        if (! $ctx['orders'] && $this->has($low, 'track|tracking|where is my order|order status|my order|mera order')) {
            $d['intent'] = 'tracking';
            $d['replies'][] = $this->t('I could not find an order on this number yet. Would you like to place one?', 'Is number par abhi koi order nahi mila. Kya aap order karna chahenge?');

            return $d;
        }

        if ($this->has($low, 'order|buy|book|purchase|chahiye|lena hai|le lunga|kharid|mangwa|send me|bhej do|bhejo')) {
            $d['score'] = max($d['score'], 75);
            $d['temperature'] = 'hot';
            $d['stage'] = 'qualified';

            return $this->orderFlow($d, ['items' => [], 'ask' => 'product'], $text, $low, $products, true);
        }

        if ($this->has($low, 'not interested|no thanks|nahi chahiye|nhi chahiye|interested nahi')) {
            $d['intent'] = 'not_interested';
            $d['stage'] = 'lost';
            $d['score'] = 5;
            $d['temperature'] = 'cold';
            $d['replies'][] = $this->t("No problem{$name}. If you need anything later, just message here. Have a good day!", "Koi baat nahi{$name}. Kabhi bhi zaroorat ho toh yahin message kar dena. Dhanyavaad!");

            return $d;
        }

        if ($this->has($low, 'discount|offer|less|kam karo|kuch kam|coupon|deal|best price|last price')) {
            $max = Settings::int('max_discount_percent');
            $asked = preg_match('/(\d{1,2})\s*%/', $low, $m) ? (int) $m[1] : null;
            $d['intent'] = 'discount';
            $d['score'] = max($d['score'], 60);
            if ($asked && $asked > $max) {
                $d['discount_percent'] = $asked;
                $d['replies'][] = $this->t("Let me check with my manager if {$asked}% is possible. I will get back to you here shortly.", "Main apne manager se {$asked}% ke liye pooch kar aapko yahin batata hoon.");
            } elseif ($max > 0) {
                $d['memory']['discount'] = $max;
                $d['replies'][] = $this->t("I can give you {$max}% off if you order today. Shall I book it for you?", "Aaj order karne par main aapko {$max}% discount de sakta hoon. Book kar doon?");
            } else {
                $d['replies'][] = $this->t('This is already our best price, and it includes genuine product with support. Shall I book it for you?', 'Yeh already hamara best price hai, genuine product aur support ke saath. Book kar doon?');
            }

            return $d;
        }

        if ($this->has($low, 'price|cost|rate|kitna|kitne|how much|daam|mrp|charges') && ! $this->has($low, 'din|days|deliver|delivery|kab')) {
            $d['intent'] = 'price';
            $d['score'] = max($d['score'], 55);
            $d['stage'] = 'qualified';
            $line = fn ($p) => "• {$p->name}: ₹".$this->money($p->price).($p->mrp > $p->price ? ' (MRP ₹'.$this->money($p->mrp).')' : '');
            if ($hit = $this->matchProduct($low, $products)) {
                $d['memory']['product'] = $hit->id;
                $d['replies'][] = $this->t("Here is the price{$name}:\n", "Yeh raha rate{$name}:\n").$line($hit);
                $d['replies'][] = $this->t('How many would you like?', 'Aapko kitne chahiye?');

                return $d;
            }
            $lines = $products->map($line)->implode("\n");
            if ($ask = $this->unknownProduct($low, $products)) {
                // The customer named something we do not list: say so instead of quoting other products as if they answered.
                $d['intent'] = 'product_not_listed';
                $d['memory']['not_listed'] = $ask;
                $d['replies'][] = $this->t("We do not have \"{$ask}\" in our list right now{$name}. This is what we have:\n", "\"{$ask}\" abhi hamari list mein nahi hai{$name}. Hamare paas yeh hai:\n").$lines;
                $d['replies'][] = $this->t('I have also told our team, in case they can arrange it.', 'Maine team ko bhi bata diya hai, agar woh arrange kar sakein.');
                $d['flag'] = 'Asked for a product we do not list: '.$ask;

                return $d;
            }
            $d['replies'][] = $this->t("Here are our prices{$name}:\n", "Yeh rahe hamare rate{$name}:\n").$lines;
            $d['replies'][] = $this->t('Which one would you like to order?', 'Aap kaunsa order karna chahenge?');

            return $d;
        }

        if ($kb = $this->kb($low)) {
            $d['intent'] = 'question';
            $d['score'] = max($d['score'], 45);
            $d['replies'][] = $kb->answer;
            $d['replies'][] = $this->t('Would you like me to book an order for you?', 'Kya main aapke liye order book kar doon?');
            $d['memory']['unknown'] = 0;

            return $d;
        }

        if ($this->has($low, 'cod|cash on delivery|delivery|deliver|shipping|courier|kitne din')) {
            $d['intent'] = 'question';
            $cod = Settings::get('cod_enabled') === '1';
            $d['replies'][] = $this->t('We deliver all over India by courier'.($cod ? ', and Cash on Delivery is available.' : ' on prepaid orders.'), 'Hum poore India mein courier se delivery karte hain'.($cod ? ', aur Cash on Delivery bhi available hai.' : ' (prepaid orders).'));
            $d['replies'][] = $this->t('Shall I book your order?', 'Order book kar doon?');

            return $d;
        }

        if ($this->has($low, 'hi+|hello|hey|namaste|hlo|helo|good (morning|evening|afternoon)|interested|details|info|information|jankari|more') || count($ctx['history']) <= 1) {
            $d['intent'] = 'greeting';
            $d['score'] = max($d['score'], 40);
            $p = $products->first();
            $d['interest'] = $d['interest'] ?: $p?->name;
            $d['replies'][] = $this->t("Hello{$name}! 👋 Welcome to {$business}. I am the store's AI assistant.", "Namaste{$name}! 👋 {$business} mein aapka swagat hai. Main store ka AI assistant hoon.");
            if ($p) {
                $d['replies'][] = trim($p->name.' – ₹'.$this->money($p->price).'. '.$p->benefits);
            }
            $d['replies'][] = $this->t('Would you like the price details, or shall I help you place an order?', 'Aapko price details chahiye ya main order place karne mein madad karoon?');

            return $d;
        }

        $unknown = (int) ($d['memory']['unknown'] ?? 0) + 1;
        $d['memory']['unknown'] = $unknown;
        if ($unknown >= 2) {
            return $this->handoff($d, 'question', 'AI could not answer: "'.mb_substr($text, 0, 80).'"', $this->t('Let me get our team to answer this properly. They will reply here shortly.', 'Iska sahi jawab dene ke liye main team ko bula raha hoon. Woh thodi der mein yahin reply karenge.'));
        }
        $d['intent'] = 'question';
        $d['replies'][] = $this->t('Let me check that for you. Meanwhile, would you like to know the price or place an order?', 'Main yeh check karke batata hoon. Tab tak kya aap price janna chahenge ya order karna chahenge?');

        return $d;
    }

    private function handoff(array $d, string $intent, string $reason, string $reply): array
    {
        $d['intent'] = $intent;
        $d['handoff'] = true;
        $d['handoff_reason'] = $reason;
        $d['replies'][] = $reply;

        return $d;
    }

    /** Guided order: product, quantity, name, address + pincode, payment, confirm. */
    private function orderFlow(array $d, array $order, string $text, string $low, $products, bool $fresh = false): array
    {
        $d['intent'] = 'order';
        $ask = $order['ask'];

        if (! $fresh && $this->has($low, 'cancel|rehne do|mat karo|nahi chahiye|leave it')) {
            unset($d['memory']['order']);
            $d['replies'][] = $this->t('No problem, I have cancelled that. Tell me if you want to order later.', 'Koi baat nahi, maine cancel kar diya. Baad mein order karna ho toh bata dena.');

            return $d;
        }

        $qty = $this->qty($low);
        $product = $this->matchProduct($low, $products) ?? ($products->count() === 1 ? $products->first() : null);
        // "1" or "2" as an answer to the numbered product list picks that product, not a quantity.
        if (! $product && ! $fresh && $ask === 'product' && preg_match('/^\D{0,12}(\d)\D{0,12}$/u', $low, $pick) && (int) $pick[1] >= 1 && (int) $pick[1] <= $products->count()) {
            $product = $products->values()[(int) $pick[1] - 1];
            $qty = null;
        }

        if (empty($order['items']) && $product) {
            $order['items'] = [['sku' => $product->sku, 'qty' => $qty ?: 0]];
        } elseif (! empty($order['items']) && $ask === 'qty' && $qty) {
            $order['items'][0]['qty'] = $qty;
        }
        if (preg_match('/\b[1-9]\d{5}\b/', $text, $m) && in_array($ask, ['address', 'pincode'])) {
            $order['pincode'] = $m[0];
        }
        if ($ask === 'name' && ! $fresh && mb_strlen($text) <= 50 && ! preg_match('/\d/', $text)) {
            $order['name'] = mb_convert_case($text, MB_CASE_TITLE);
        }
        if ($ask === 'address' && ! $fresh && mb_strlen($text) >= 10) {
            $order['address'] = $text;
        }
        if ($ask === 'payment' || $fresh) {
            if ($this->has($low, 'cod|cash')) {
                $order['payment_method'] = 'cod';
            } elseif ($this->has($low, 'upi|gpay|google pay|phonepe|paytm|online|prepaid|qr')) {
                $order['payment_method'] = 'upi';
            }
        }

        $cod = Settings::get('cod_enabled') === '1';
        $upi = (string) Settings::get('upi_id', '') !== '';
        if (empty($order['payment_method']) && ! ($cod && $upi)) {
            $order['payment_method'] = $cod && ! $upi ? 'cod' : 'upi';
        }

        if ($ask === 'confirm' && ! $fresh) {
            if ($this->has($low, 'yes|yess|ya|yep|haan|han|ha|ok|okay|confirm|confirmed|done|sahi|theek|thik|kar do|book')) {
                $order['confirmed'] = true;
                unset($order['ask']);
                $d['order'] = $order;
                $d['memory']['order'] = null;
                $d['score'] = 95;
                $d['temperature'] = 'hot';
                $d['stage'] = 'order_pending';
                $d['replies'][] = $this->t('Perfect, your order is booked! ✅', 'Bahut badhiya, aapka order book ho gaya! ✅');

                return $d;
            }
            if ($this->has($low, 'no|nahi|nhi|wrong|galat|change')) {
                $order = ['items' => [], 'ask' => 'product'];
                $d['memory']['order'] = $order;
                $d['replies'][] = $this->t('No problem, let us start again. Which product and how many?', 'Koi baat nahi, dobara shuru karte hain. Kaunsa product aur kitni quantity?');

                return $d;
            }
        }

        // Ask for the next missing piece.
        if (empty($order['items'])) {
            $order['ask'] = 'product';
            $list = $products->map(fn ($p, $i) => ($i + 1).". {$p->name} – ₹".$this->money($p->price))->implode("\n");
            $d['replies'][] = $this->t("Sure! Which product would you like?\n", "Zaroor! Aapko kaunsa product chahiye?\n").$list;
        } elseif (empty($order['items'][0]['qty'])) {
            $order['ask'] = 'qty';
            $d['replies'][] = $this->t('How many pieces would you like?', 'Kitni quantity chahiye?');
        } elseif (empty($order['name'])) {
            $order['ask'] = 'name';
            $d['replies'][] = $this->t('Great! Please share your full name for the delivery.', 'Badhiya! Delivery ke liye apna poora naam bata dijiye.');
        } elseif (empty($order['address'])) {
            $order['ask'] = 'address';
            $d['replies'][] = $this->t('Please send your full delivery address with pincode.', 'Apna poora delivery address pincode ke saath bhej dijiye.');
        } elseif (empty($order['pincode'])) {
            $order['ask'] = 'pincode';
            $d['replies'][] = $this->t('And your 6-digit pincode please?', 'Aur aapka 6-digit pincode?');
        } elseif (empty($order['payment_method'])) {
            $order['ask'] = 'payment';
            $d['replies'][] = $this->t('How would you like to pay: UPI (online) or Cash on Delivery?', 'Payment kaise karenge: UPI (online) ya Cash on Delivery?');
        } else {
            $order['ask'] = 'confirm';
            $p = $products->firstWhere('sku', $order['items'][0]['sku']);
            $q = (int) $order['items'][0]['qty'];
            $discount = (int) ($d['memory']['discount'] ?? 0);
            $quote = \App\Pilot\Orders::quote([['price' => $p?->price ?? 0, 'qty' => $q]], $discount);
            $d['replies'][] = $this->t('Please confirm your order:', 'Apna order confirm kijiye:')
                ."\n📦 {$p?->name} × {$q}\n💰 ₹".$this->money($quote['total']).($quote['discount'] > 0 ? ' (after '.$discount.'% off)' : '').($quote['shipping'] > 0 ? ' incl. shipping' : '')
                ."\n👤 {$order['name']}\n📍 {$order['address']}".(str_contains($order['address'], $order['pincode']) ? '' : ' – '.$order['pincode'])."\n💳 ".strtoupper($order['payment_method'])
                ."\n\n".$this->t('Reply YES to confirm.', 'Confirm karne ke liye YES likhiye.');
            $d['stage'] = 'order_pending';
            $d['score'] = max($d['score'], 85);
        }
        $d['interest'] = $products->firstWhere('sku', $order['items'][0]['sku'] ?? '')?->name ?? $d['interest'];
        $d['memory']['order'] = $order;

        return $d;
    }

    private function qty(string $low): ?int
    {
        $words = ['one' => 1, 'ek' => 1, 'two' => 2, 'do' => 2, 'three' => 3, 'teen' => 3, 'four' => 4, 'char' => 4, 'five' => 5, 'paanch' => 5, 'panch' => 5];
        if (preg_match('/(?<!\d)(\d{1,3})(?!\d)/', preg_replace('/\b[1-9]\d{5}\b/', '', $low), $m) && (int) $m[1] > 0) {
            return (int) $m[1];
        }
        foreach ($words as $w => $n) {
            if (preg_match('/\b'.$w.'\b/u', $low)) {
                return $n;
            }
        }

        return null;
    }

    private function matchProduct(string $low, $products): ?Product
    {
        $best = null;
        $bestScore = 0;
        foreach ($products as $p) {
            if (str_contains($low, mb_strtolower($p->sku))) {
                return $p;
            }
            $score = 0;
            foreach (preg_split('/\W+/u', mb_strtolower($p->name)) as $w) {
                if (mb_strlen($w) >= 3 && str_contains($low, $w)) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $best = $p;
                $bestScore = $score;
            }
        }
        // A word shared by every product (e.g. "hydrogel") does not identify one.
        if ($best && $products->count() > 1) {
            $ties = $products->filter(function ($p) use ($low, $bestScore) {
                $s = 0;
                foreach (preg_split('/\W+/u', mb_strtolower($p->name)) as $w) {
                    $s += (mb_strlen($w) >= 3 && str_contains($low, $w)) ? 1 : 0;
                }

                return $s === $bestScore;
            })->count();
            if ($ties > 1) {
                return null;
            }
        }

        return $best;
    }

    /** Words in a price question that look like a product name we do not sell. */
    private function unknownProduct(string $low, $products): ?string
    {
        $stop = 'price|prices|cost|rate|rates|kitna|kitne|kitni|how|much|daam|mrp|charges|charge|what|whats|the|of|for|is|are|and|hi|hello|hey|please|plz|pls|sir|bhai|ji|kya|hai|hain|ka|ki|ke|me|my|your|you|this|that|per|kg|kgs|gm|gms|gram|grams|ltr|litre|liter|ml|pack|packet|bag|bags|tell|send|share|give|can|get|want|need|bata|batao|do|dijiye|rs|inr|one|1kg|25kg|50kg|1l|5l|today|now|best|latest|current|list|all|products|product|item|items|available|have|stock';
        $names = mb_strtolower($products->map(fn ($p) => $p->name.' '.$p->sku.' '.($p->category ?? ''))->implode(' '));
        $left = [];
        foreach (preg_split('/[^\p{L}\p{N}\-]+/u', $low) as $w) {
            if ($w === '' || preg_match('/^('.$stop.')$/', $w) || preg_match('/^\d+(kg|g|gm|l|ml)?$/', $w)) {
                continue;
            }
            if (mb_strlen($w) < 3 && ! preg_match('/\d/', $w)) {
                continue;
            }
            if (str_contains($names, $w)) {
                return null; // part of a product we sell, so it is not unknown
            }
            $left[] = $w;
        }

        return $left ? mb_strtoupper(mb_substr(implode(' ', array_slice($left, 0, 4)), 0, 40)) : null;
    }

    private function kb(string $low): ?KbArticle
    {
        return \App\Pilot\Knowledge\Knowledge::bestAnswer($low);
    }

    private function money($n): string
    {
        return rtrim(rtrim(number_format((float) $n, 2, '.', ','), '0'), '.');
    }

    public function write(string $kind, array $d): string
    {
        $business = Settings::get('business_name');
        $p = Product::where('is_active', true)->first();
        $product = $p?->name ?? 'our product';
        $price = $p ? '₹'.$this->money($p->price) : '';
        $brief = $d['brief'] ?? '';

        return match ($kind) {
            'followup' => str_replace(['{name}', '{product}', '{business}'], [$d['name'] ?: 'there', $d['product'] ?: $product, $business], $d['template']),
            'ad_copy' => "Brief: {$brief}\n\nVARIANT 1\nHook: Still struggling without {$product}?\nText: Thousands of customers already trust {$business}. {$p?->benefits} Order on WhatsApp in 2 minutes – Cash on Delivery available.\nHeadline: {$product} at {$price}\nButton: Send WhatsApp message\n\n"
                ."VARIANT 2\nHook: {$price} only. Delivered to your door.\nText: {$product} from {$business}. Genuine product, quick support on WhatsApp, easy ordering. Tap below and say Hi.\nHeadline: Order {$product} today\nButton: Send WhatsApp message\n\n"
                ."VARIANT 3\nHook: See why customers reorder {$product}.\nText: {$p?->description} Chat with us on WhatsApp for price, details and offers.\nHeadline: Chat & order on WhatsApp\nButton: Send WhatsApp message\n\n(Offline draft. Connect an AI service in Settings for sharper, brief-specific copy.)",
            'broadcast' => "Brief: {$brief}\n\nV1\nHello {name}! 👋 It has been a while since your last order from {$business}. Running low on {$product}? Reply *REORDER* and we will book it for you at {$price}.\n\nV2\nHi {name}, thank you for choosing {$business}! This week we have a special price on {$product} for existing customers. Reply *YES* to know more. Reply STOP to opt out.",
            'reel_script' => "Brief: {$brief}\n\nHOOK (0-3s): \"Nobody told me {$product} could do this…\"\nSCENE 1 (3-10s): Show the problem. On-screen text: the customer's pain.\nSCENE 2 (10-20s): Show {$product} in use, close-up. Voice-over: {$p?->benefits}\nSCENE 3 (20-27s): Happy result + price {$price}.\nCTA (27-30s): \"Tap the WhatsApp button and say Hi to order.\"",
            'creative_brief' => "Brief: {$brief}\n\nConcept: one clear benefit of {$product}, shown in real use.\nVisual: product close-up on a clean dark-green background, one hand for scale.\nText on image (max 8 words): \"{$product} – {$price}. Order on WhatsApp.\"\nFormats: 1080×1080 feed, 1080×1920 story/reel cover.\nDo: show the real pack, keep text large. Don't: make health or result claims that are not approved.",
            'report_note' => 'Offline summary: see the numbers above. Connect an AI service in Settings for a written analysis.',
            default => "Task noted: {$d['title']}.\n\nCurrent data:\n{$d['data']}\n\n(Offline brain: I can report data and run my standard duties. Connect an AI service in Settings so I can reason about open-ended tasks.)",
        };
    }
}
