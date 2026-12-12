<?php

namespace App\Pilot\Agents;

use App\Models\Activity;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Product;
use App\Pilot\Accounts\Books;
use App\Pilot\Ai\Brain;
use App\Pilot\Ai\Style;
use App\Pilot\Log;
use App\Pilot\Settings;
use App\Pilot\Team;
use App\Pilot\WhatsApp\Inbound;
use App\Pilot\WhatsApp\Outbox;
use Illuminate\Support\Facades\DB;

/**
 * After the sale: polite payment reminders from Accounts (unpaid bills), reorder reminders after a product's
 * usual reorder time, and a reminder to past buyers at the start of a product's season (Kharif, Rabi…).
 * Each kind has its own switch in Follow-ups; all of them stop when AI replies are off, outside work hours,
 * for people who opted out, and at the daily follow-up limit.
 */
class AfterSale
{
    private int $left = 0;

    public function __construct(private Brain $brain)
    {
    }

    public function run(): int
    {
        if (Settings::get('ai_replies', '1') !== '1' || ! Settings::withinWorkHours()) {
            return 0;
        }
        // At most one pass a minute; this reads the whole set of books.
        if (cache()->get('pilot-aftersale-at', 0) > time() - 60) {
            return 0;
        }
        cache()->put('pilot-aftersale-at', time(), 300);
        $this->left = Settings::int('daily_followup_cap') - Activity::where('type', 'followup')->where('created_at', '>=', today())->count();
        $n = 0;
        if (Settings::get('pay_remind_on', '0') === '1') {
            $n += $this->payments();
        }
        if (Settings::get('reorder_remind_on', '0') === '1') {
            $n += $this->reorders();
        }
        if (Settings::get('season_remind_on', '0') === '1') {
            $n += $this->seasons();
        }

        return $n;
    }

    /** Unpaid bills in Accounts: a reminder on each chosen day after the due date (e.g. 0, 7, 15). */
    private function payments(): int
    {
        $steps = array_values(array_filter(array_map('intval', explode(',', (string) Settings::get('pay_remind_days', '0,7,15'))), fn ($d) => $d >= 0));
        sort($steps);
        $open = Books::receivables();
        $owing = array_column($open, 'party_id');
        // Paid up: forget earlier reminders, so a new bill starts again from the first reminder.
        DB::table('ledger_reminders')->where('party_id', 'not like', '%:%')->whereNotIn('party_id', $owing ?: ['-'])->delete();
        $sent = 0;
        foreach ($open as $r) {
            if ($this->left <= 0 || ! $r['bills'] || strlen(Books::phoneKey($r['phone'])) < 10) {
                continue;
            }
            $done = (int) DB::table('ledger_reminders')->where('party_id', $r['party_id'])->max('step');
            $next = $steps[$done] ?? null;                  // steps are 1-based in the table
            if ($next === null || $r['oldest_overdue'] < $next || ($done === 0 && $r['oldest_overdue'] === 0 && $next > 0)) {
                continue;
            }
            $oldest = $r['bills'][0];
            if (\Carbon\Carbon::parse($oldest['due'])->isFuture()) {
                continue;
            }
            // Space the reminders out like the steps (at least 2 days), even when the bill is already long overdue.
            $last = DB::table('ledger_reminders')->where('party_id', $r['party_id'])->max('sent_at');
            $gap = max(2, $next - ($steps[$done - 1] ?? 0));
            if ($last && \Carbon\Carbon::parse($last)->gt(now()->subDays($gap))) {
                continue;
            }
            $text = $this->fill((string) Settings::get('pay_remind_msg'), [
                '{name}' => $this->first($r['party']), '{amount}' => Books::money($r['balance']), '{bill}' => $oldest['number'],
                '{date}' => \Carbon\Carbon::parse($oldest['date'])->format('d M Y'), '{days}' => (string) $r['oldest_overdue'],
                '{upi}' => (string) Settings::get('upi_id', ''), '{business}' => (string) Settings::get('business_name', ''),
            ]);
            if ($this->send($r['phone'], $r['party'], $text, 'Payment reminder '.($done + 1).' to '.$r['party'].' ('.Books::money($r['balance']).')')) {
                DB::table('ledger_reminders')->insert(['party_id' => $r['party_id'], 'doc_id' => $oldest['id'], 'step' => $done + 1, 'amount' => $r['balance'], 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $sent++;
            }
        }

        return $sent;
    }

    /** Past buyers of a product with "remind to reorder after N days": one reminder per purchase. */
    private function reorders(): int
    {
        $products = Product::whereNotNull('reorder_days')->where('reorder_days', '>', 0)->get()->keyBy(fn ($p) => mb_strtolower(trim($p->name)));
        if ($products->isEmpty()) {
            return 0;
        }
        $buys = Books::purchasesByCustomer();
        foreach (Order::with('items', 'contact')->whereIn('status', ['delivered', 'shipped', 'confirmed', 'packed'])->where('created_at', '>=', now()->subYear())->get() as $o) {
            foreach ($o->items as $it) {
                $buys[] = ['phone' => $o->contact?->phone, 'party' => $o->customer_name ?: $o->contact?->name, 'product' => $it->name, 'date' => ($o->delivered_at ?? $o->created_at)->toDateString()];
            }
        }
        $sent = 0;
        foreach ($buys as $b) {
            $p = $products[mb_strtolower(trim($b['product']))] ?? null;
            if (! $p || $this->left <= 0 || ! $b['phone'] || ! $b['date']) {
                continue;
            }
            $due = \Carbon\Carbon::parse($b['date'])->addDays($p->reorder_days);
            if ($due->isFuture() || $due->lt(now()->subDays(20))) {   // only around the time, never months late
                continue;
            }
            $key = 'reorder:'.Books::phoneKey($b['phone']);
            $doc = $p->id.'|'.$b['date'];
            if (DB::table('ledger_reminders')->where('party_id', $key)->where(fn ($w) => $w->where('doc_id', $doc)->orWhere('sent_at', '>=', now()->subDays(10)))->exists()) {
                continue;
            }
            $text = $this->fill((string) Settings::get('reorder_remind_msg'), ['{name}' => $this->first($b['party']), '{product}' => $p->name, '{days}' => (string) $p->reorder_days, '{business}' => (string) Settings::get('business_name', '')]);
            if ($this->send($b['phone'], $b['party'], $text, 'Reorder reminder for '.$p->name.' to '.$b['party'])) {
                DB::table('ledger_reminders')->insert(['party_id' => $key, 'doc_id' => $doc, 'step' => 1, 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $sent++;
            }
        }

        return $sent;
    }

    /** In a product's season months: past buyers (last 18 months) get one reminder per season. */
    private function seasons(): int
    {
        $month = now()->month;
        $products = Product::whereNotNull('season_months')->get()->filter(fn ($p) => in_array($month, array_map('intval', explode(',', $p->season_months)), true))->keyBy(fn ($p) => mb_strtolower(trim($p->name)));
        if ($products->isEmpty()) {
            return 0;
        }
        $buyers = [];
        foreach (Books::purchasesByCustomer() as $b) {
            if (($b['date'] ?? '') >= now()->subMonths(18)->toDateString()) {
                $buyers[] = $b;
            }
        }
        foreach (Order::with('items', 'contact')->where('created_at', '>=', now()->subMonths(18))->whereNotIn('status', ['cancelled'])->get() as $o) {
            foreach ($o->items as $it) {
                $buyers[] = ['phone' => $o->contact?->phone, 'party' => $o->customer_name ?: $o->contact?->name, 'product' => $it->name];
            }
        }
        $sent = 0;
        foreach ($buyers as $b) {
            $p = $products[mb_strtolower(trim($b['product'] ?? ''))] ?? null;
            if (! $p || $this->left <= 0 || ! $b['phone']) {
                continue;
            }
            $key = 'season:'.Books::phoneKey($b['phone']);
            $doc = $p->id.'|'.now()->format('Y').'-'.explode(',', $p->season_months)[0];
            if (DB::table('ledger_reminders')->where('party_id', $key)->where(fn ($w) => $w->where('doc_id', $doc)->orWhere('sent_at', '>=', now()->subDays(10)))->exists()) {
                continue;
            }
            $hint = $this->fill((string) Settings::get('season_remind_msg'), ['{name}' => $this->first($b['party']), '{product}' => $p->name, '{business}' => (string) Settings::get('business_name', '')]);
            $text = Settings::get('ai_provider', 'local') !== 'local' ? $this->brain->write('followup', ['role' => 'sales assistant', 'name' => $this->first($b['party']), 'language' => 'English', 'hint' => $hint, 'template' => $hint, 'summary' => 'bought '.$p->name.' last season', 'product' => $p->name]) : $hint;
            if ($this->send($b['phone'], $b['party'], $text, 'Season reminder for '.$p->name.' to '.$b['party'])) {
                DB::table('ledger_reminders')->insert(['party_id' => $key, 'doc_id' => $doc, 'step' => 1, 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $sent++;
            }
        }

        return $sent;
    }

    /** "Remind" on the dashboard: one payment reminder now, whatever the schedule. */
    public function remindNow(string $partyId): ?string
    {
        $r = collect(Books::receivables())->firstWhere('party_id', $partyId);
        if (! $r) {
            return 'This party owes nothing now.';
        }
        if (strlen(Books::phoneKey($r['phone'])) < 10) {
            return 'Add a mobile number to this party in Accounts first.';
        }
        $oldest = $r['bills'][0] ?? null;
        $this->left = 999;
        $text = $this->fill((string) Settings::get('pay_remind_msg'), [
            '{name}' => $this->first($r['party']), '{amount}' => Books::money($r['balance']), '{bill}' => $oldest['number'] ?? 'opening balance',
            '{date}' => $oldest ? \Carbon\Carbon::parse($oldest['date'])->format('d M Y') : '', '{days}' => (string) $r['oldest_overdue'],
            '{upi}' => (string) Settings::get('upi_id', ''), '{business}' => (string) Settings::get('business_name', ''),
        ]);
        if (! $this->send($r['phone'], $r['party'], $text, 'Payment reminder (by hand) to '.$r['party'].' ('.Books::money($r['balance']).')')) {
            return 'Could not send: no WhatsApp number linked, or the person opted out.';
        }
        \App\Pilot\WhatsApp\Outbox::flush();

        return null;
    }

    private function send(string $phone, ?string $name, string $text, string $log): bool
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($digits) === 10) {
            $digits = Settings::get('wa_country_code', '91').$digits;
        }
        if (strlen($digits) < 11 || trim($text) === '') {
            return false;
        }
        $contact = Contact::firstOrCreate(['phone_key' => Inbound::phoneKey($digits)], ['phone' => $digits, 'name' => $name]);
        if ($contact->opted_out || $contact->blocked_at) {
            return false;
        }
        $conv = Conversation::where('contact_id', $contact->id)->orderByDesc('last_message_at')->first();
        if (! $conv) {
            $channel = \App\Pilot\Actions\Actions::sendingChannel($contact) ?? Channel::where('is_active', true)->orderBy('id')->first();
            if (! $channel) {
                return false;
            }
            $conv = Conversation::create(['channel_id' => $channel->id, 'contact_id' => $contact->id, 'jid' => $digits.'@s.whatsapp.net']);
        }
        $agent = Team::get('followup') ?? Team::get('sales');
        Outbox::queue($conv, Style::clean($text), 'ai', $agent);
        $conv->update(['last_message_at' => now(), 'last_preview' => mb_substr($text, 0, 250)]);
        Log::add($agent, 'followup', $log);
        $this->left--;

        return true;
    }

    private function fill(string $t, array $map): string
    {
        if (($map['{business}'] ?? 'x') === '') {
            $map['{business}'] = 'us';
        }

        return trim(preg_replace('/ {2,}/', ' ', strtr($t, $map)));
    }

    private function first(?string $name): string
    {
        $n = trim((string) $name);

        return $n === '' || preg_match('/^\+?\d/', $n) ? '' : explode(' ', $n)[0];
    }
}
