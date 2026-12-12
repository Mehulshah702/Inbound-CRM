<?php

namespace App\Pilot\Actions;

use App\Models\Agent;
use App\Models\AgentAction;
use App\Models\Approval;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Product;
use App\Models\Task;
use App\Pilot\Ai\LlmClient;
use App\Pilot\DataRoom;
use App\Pilot\Log;
use App\Pilot\Orders;
use App\Pilot\Settings;
use App\Pilot\WhatsApp\Inbound;
use App\Pilot\WhatsApp\Outbox;
use Carbon\Carbon;

/**
 * What an AI employee can actually DO, not just write about.
 * Each action has a description and an input schema (given to the AI service as a tool) and a handler.
 * Every call is recorded in agent_actions. Risky calls are turned into approvals instead of running.
 */
class Actions
{
    /** Context for one run: who is acting, for which task, on whose instruction, and counters for limits. */
    public function __construct(
        public ?Agent $agent = null,
        public ?Task $task = null,
        public string $initiator = 'owner', // owner (a task you gave) | agent (the employee's own idea or a hand-off) | approval (you approved it)
        public int $sent = 0,
        public array $sources = [],
        public bool $web = false,
    ) {
    }

    /** Tool definitions in a neutral shape: name, description, JSON schema (only type/description/properties/required/enum/items). */
    public static function definitions(): array
    {
        $s = fn (string $d) => ['type' => 'string', 'description' => $d];
        $i = fn (string $d) => ['type' => 'integer', 'description' => $d];

        return [
            ['name' => 'find_contacts', 'description' => 'Search existing contacts and leads by name, phone number or words in their notes. Use this before creating a lead, to avoid duplicates.',
                'schema' => ['type' => 'object', 'properties' => ['query' => $s('Name, phone number or word to look for. Empty for the most recent leads.'), 'stage' => ['type' => 'string', 'description' => 'Only leads at this stage', 'enum' => array_merge(['any'], \App\Pilot\Pipeline::allKeys())], 'temperature' => ['type' => 'string', 'enum' => ['any', 'hot', 'warm', 'cold']], 'limit' => $i('How many, at most 50')], 'required' => []]],
            ['name' => 'create_lead', 'description' => 'Create a new contact and lead in the CRM. If the phone number already exists, the existing lead is returned instead.',
                'schema' => ['type' => 'object', 'properties' => ['name' => $s('Person or shop name'), 'phone' => $s('Mobile number with or without country code'), 'city' => $s('City or area'), 'interest' => $s('What they are interested in'), 'notes' => $s('Anything useful to remember, e.g. where the lead came from'), 'temperature' => ['type' => 'string', 'enum' => ['hot', 'warm', 'cold']]], 'required' => ['phone']]],
            ['name' => 'update_lead', 'description' => 'Change a lead: stage, temperature, notes, interest, labels or name.',
                'schema' => ['type' => 'object', 'properties' => ['lead_id' => $i('Lead id from find_contacts or create_lead'), 'stage' => ['type' => 'string', 'enum' => \App\Pilot\Pipeline::allKeys(), 'description' => "Stages:\n".\App\Pilot\Pipeline::forPrompt()], 'temperature' => ['type' => 'string', 'enum' => ['hot', 'warm', 'cold']], 'name' => $s('Correct name'), 'interest' => $s('Product or need'), 'add_note' => $s('A note to add'), 'add_label' => $s('A short label, e.g. "dealer" or "bulk buyer"')], 'required' => ['lead_id']]],
            ['name' => 'send_whatsapp', 'description' => 'Send a WhatsApp message to one person, by lead id or phone number. Write it as a real person from the business would: short, polite, in their language, saying who you are when it is a first message. Never send the same message to many people in one go: call this once per person.',
                'schema' => ['type' => 'object', 'properties' => ['lead_id' => $i('Lead id (preferred)'), 'phone' => $s('Phone number, when there is no lead yet'), 'message' => $s('The exact message text to send')], 'required' => ['message']]],
            ['name' => 'search_knowledge', 'description' => 'Search the business knowledge base (answers, policies, uploaded files such as catalogues and price lists, and the company website) for facts. Use it before answering a customer question or writing anything that states facts about the business.',
                'schema' => ['type' => 'object', 'properties' => ['question' => $s('What to look up, in plain words')], 'required' => ['question']]],
            ['name' => 'send_file', 'description' => 'Send one of the business files marked as sendable (brochure, price list, catalogue, photo) to a person on WhatsApp. The list of files is given in the instructions.',
                'schema' => ['type' => 'object', 'properties' => ['lead_id' => $i('Lead id (preferred)'), 'phone' => $s('Phone number, when there is no lead yet'), 'file_id' => $i('File number from the list of sendable files'), 'caption' => $s('Optional short message sent with the file')], 'required' => ['file_id']]],
            ['name' => 'read_chat', 'description' => 'Read the latest WhatsApp messages with a person, to know what was said before you act or reply.',
                'schema' => ['type' => 'object', 'properties' => ['lead_id' => $i('Lead id'), 'phone' => $s('Phone number'), 'limit' => $i('How many messages, at most 40')], 'required' => []]],
            ['name' => 'list_chats', 'description' => 'List WhatsApp chats: unread ones, ones waiting for a person, hot leads, or the most recent.',
                'schema' => ['type' => 'object', 'properties' => ['filter' => ['type' => 'string', 'enum' => ['recent', 'unread', 'needs_person', 'hot', 'no_reply_24h']], 'limit' => $i('How many, at most 30')], 'required' => []]],
            ['name' => 'assign_chat', 'description' => 'Give a chat to a person in the team (the AI stops replying there) or back to the AI team.',
                'schema' => ['type' => 'object', 'properties' => ['lead_id' => $i('Lead id'), 'to' => $s('Name of the team member, or "AI" to hand it back to the AI team'), 'reason' => $s('Why, shown to the person')], 'required' => ['lead_id', 'to']]],
            ['name' => 'schedule_followup', 'description' => 'Remind the team to follow up with a lead at a given time.',
                'schema' => ['type' => 'object', 'properties' => ['lead_id' => $i('Lead id'), 'when' => $s('When, e.g. "tomorrow 11am", "in 3 days" or "2026-11-20 16:00"'), 'note' => $s('What the follow-up is about')], 'required' => ['lead_id', 'when']]],
            ['name' => 'list_products', 'description' => 'Get the product catalogue with SKU codes, prices and stock.',
                'schema' => ['type' => 'object', 'properties' => [], 'required' => []]],
            ['name' => 'create_order', 'description' => 'Create an order for a lead and send them the confirmation or payment details on WhatsApp.',
                'schema' => ['type' => 'object', 'properties' => ['lead_id' => $i('Lead id'), 'sku' => $s('Product SKU from list_products'), 'quantity' => $i('How many'), 'address' => $s('Full delivery address'), 'pincode' => $s('PIN code'), 'payment' => ['type' => 'string', 'enum' => ['upi', 'cod']]], 'required' => ['lead_id', 'sku', 'quantity']]],
            ['name' => 'web_research', 'description' => 'Search the live web for outside information: shops, suppliers, competitors, prices, contact details, news. Returns findings with sources. Only use what it finds; never invent names or numbers.',
                'schema' => ['type' => 'object', 'properties' => ['question' => $s('What to find, as precisely as possible, e.g. "agri input retail shops in Vadodara with phone numbers"'), 'how_many' => $i('How many results are wanted, if it is a list')], 'required' => ['question']]],
            ['name' => 'business_numbers', 'description' => 'Get the business numbers: leads, sales, revenue, ad spend, conversion, orders waiting.',
                'schema' => ['type' => 'object', 'properties' => ['period' => ['type' => 'string', 'enum' => ['today', 'yesterday', 'week', 'month']]], 'required' => []]],
            ['name' => 'save_to_data_room', 'description' => 'Save a document (a list, a plan, a draft, notes) to the Data room so the owner and colleagues can use it. Use Markdown; put lists in a table.',
                'schema' => ['type' => 'object', 'properties' => ['title' => $s('Short title'), 'content' => $s('The full document in Markdown')], 'required' => ['title', 'content']]],
            ['name' => 'hand_to_colleague', 'description' => 'Give a follow-on task to another AI employee, for example "Tara: write an intro message for each shop in this list".',
                'schema' => ['type' => 'object', 'properties' => ['employee' => $s('Name of the colleague'), 'instructions' => $s('Exactly what they should do'), 'include_my_result' => ['type' => 'boolean', 'description' => 'Pass along what you produced in this task']], 'required' => ['employee', 'instructions']]],
        ];
    }

    public static function names(): array
    {
        return array_column(self::definitions(), 'name');
    }

    /** Runs one action and returns a result for the AI service (and for the log). Never throws. */
    public function run(string $name, array $input): array
    {
        if (! in_array($name, self::names(), true)) {
            return ['error' => "Unknown action {$name}."];
        }
        try {
            $out = $this->{'do_'.$name}($input);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("[Pilot] action {$name} failed: ".$e->getMessage());
            $out = ['error' => mb_substr($e->getMessage(), 0, 300)];
        }
        $status = $out['_status'] ?? (isset($out['error']) ? 'failed' : 'done');
        AgentAction::create([
            'task_id' => $this->task?->id, 'agent_id' => $this->agent?->id, 'lead_id' => $out['_lead'] ?? ($input['lead_id'] ?? null),
            'action' => $name, 'input' => $input, 'status' => $status,
            'result' => mb_substr((string) ($out['_summary'] ?? $out['error'] ?? 'Done'), 0, 1000),
        ]);
        unset($out['_status'], $out['_summary'], $out['_lead']);

        return $out;
    }

    // ------------------------------------------------------------------ people and leads

    public static function normalisePhone(string $phone): string
    {
        $d = preg_replace('/\D+/', '', $phone);
        $d = ltrim($d, '0');
        $cc = preg_replace('/\D+/', '', (string) Settings::get('wa_country_code', '91'));

        return strlen($d) === 10 && $cc !== '' ? $cc.$d : $d;
    }

    private function leadOut(Lead $l): array
    {
        $c = $l->contact;

        return ['lead_id' => $l->id, 'name' => $c?->name, 'phone' => $c?->phone, 'city' => $c?->city, 'stage' => $l->stage, 'temperature' => $l->temperature,
            'interest' => $l->interest, 'handled_by' => $l->mode === 'human' ? ($l->assignee?->name ?? 'a person') : 'AI team',
            'last_message_from_them' => $l->last_inbound_at?->diffForHumans(), 'opted_out' => (bool) $c?->opted_out, 'notes' => $l->notes ? mb_substr($l->notes, 0, 300) : null];
    }

    private function findLead(array $in): ?Lead
    {
        if (! empty($in['lead_id'])) {
            return Lead::with('contact')->find((int) $in['lead_id']);
        }
        if (! empty($in['phone'])) {
            $contact = Contact::where('phone_key', Inbound::phoneKey(self::normalisePhone($in['phone'])))->first();

            return $contact ? Lead::with('contact')->where('contact_id', $contact->id)->latest('id')->first() : null;
        }

        return null;
    }

    private function do_find_contacts(array $in): array
    {
        $q = trim((string) ($in['query'] ?? ''));
        $digits = preg_replace('/\D+/', '', $q);
        $leads = Lead::with('contact', 'assignee')
            ->when($q !== '', fn ($x) => $x->where(fn ($y) => $y
                ->whereHas('contact', fn ($c) => $c->where('name', 'like', "%{$q}%")->orWhere('city', 'like', "%{$q}%")
                    ->when(strlen($digits) >= 5, fn ($cc) => $cc->orWhere('phone', 'like', '%'.substr($digits, -10).'%')))
                ->orWhere('notes', 'like', "%{$q}%")->orWhere('interest', 'like', "%{$q}%")))
            ->when(($in['stage'] ?? 'any') !== 'any' && ! empty($in['stage']), fn ($x) => $x->where('stage', $in['stage']))
            ->when(($in['temperature'] ?? 'any') !== 'any' && ! empty($in['temperature']), fn ($x) => $x->where('temperature', $in['temperature']))
            ->latest('updated_at')->limit(min(50, max(1, (int) ($in['limit'] ?? 15))))->get();

        return ['count' => $leads->count(), 'leads' => $leads->map(fn ($l) => $this->leadOut($l))->all(), '_summary' => 'Looked up contacts'.($q !== '' ? ' matching "'.$q.'"' : '').': '.$leads->count().' found'];
    }

    private function do_create_lead(array $in): array
    {
        $phone = self::normalisePhone((string) ($in['phone'] ?? ''));
        if (strlen($phone) < 10) {
            return ['error' => 'That phone number looks incomplete: "'.($in['phone'] ?? '').'". Leads need a real mobile number.'];
        }
        $contact = Contact::where('phone_key', Inbound::phoneKey($phone))->first();
        if ($contact && ($lead = Lead::where('contact_id', $contact->id)->whereNotIn('stage', ['won', 'lost'])->latest('id')->first())) {
            return ['already_existed' => true] + $this->leadOut($lead) + ['_summary' => 'Lead already existed: '.($contact->name ?: $phone), '_lead' => $lead->id];
        }
        $contact ??= Contact::create(['phone' => $phone, 'phone_key' => Inbound::phoneKey($phone), 'name' => $in['name'] ?? null, 'city' => $in['city'] ?? null]);
        $contact->update(array_filter(['name' => $contact->name ?: ($in['name'] ?? null), 'city' => $contact->city ?: ($in['city'] ?? null)]));
        $lead = Lead::create([
            'contact_id' => $contact->id, 'source' => 'ai_team', 'stage' => 'new', 'mode' => 'ai', 'temperature' => $in['temperature'] ?? 'warm', 'score' => 30, 'followup_step' => 0, 'memory' => [],
            'interest' => $in['interest'] ?? null, 'notes' => trim(($in['notes'] ?? '').($this->agent ? "\n(Added by {$this->agent->name})" : '')) ?: null,
        ]);
        Log::add($this->agent, 'lead', 'Created lead '.($contact->name ?: $phone), $lead->id);

        return ['created' => true] + $this->leadOut($lead->load('contact')) + ['_summary' => 'Created lead '.($contact->name ?: $phone).' ('.$phone.')', '_lead' => $lead->id];
    }

    private function do_update_lead(array $in): array
    {
        $lead = $this->findLead($in);
        if (! $lead) {
            return ['error' => 'No lead with id '.($in['lead_id'] ?? '?').'.'];
        }
        $changes = array_filter(['stage' => $in['stage'] ?? null, 'temperature' => $in['temperature'] ?? null, 'interest' => $in['interest'] ?? null]);
        if (isset($changes['stage']) && ! \App\Pilot\Pipeline::exists($changes['stage'], $lead->pipeline)) {
            return ['error' => 'Stage "'.$changes['stage'].'" is not in this lead\'s pipeline ('.\App\Pilot\Pipeline::name($lead->pipeline).'). Stages there: '.implode(', ', \App\Pilot\Pipeline::keys($lead->pipeline)).'.'];
        }
        if (! empty($in['add_note'])) {
            $changes['notes'] = trim(($lead->notes ? $lead->notes."\n" : '').now()->format('d M').' – '.($this->agent?->name ?? 'You').': '.$in['add_note']);
        }
        if (! empty($in['add_label'])) {
            $changes['labels'] = array_values(array_unique(array_merge($lead->labels ?? [], [mb_substr(trim($in['add_label']), 0, 30)])));
        }
        if (($in['stage'] ?? '') === 'won') {
            $changes['won_at'] = now();
        }
        $lead->update($changes);
        if (! empty($in['name'])) {
            $lead->contact->update(['name' => $in['name']]);
        }
        $who = $lead->contact->name ?: $lead->contact->phone;

        return ['updated' => true] + $this->leadOut($lead->fresh(['contact'])) + ['_summary' => 'Updated '.$who.': '.implode(', ', array_keys(array_filter($in, fn ($v, $k) => $k !== 'lead_id' && $v !== null && $v !== '', ARRAY_FILTER_USE_BOTH))), '_lead' => $lead->id];
    }

    // ------------------------------------------------------------------ WhatsApp

    /** The WhatsApp number to send from: the one this person already talks to, else a linked number, else the test phone. */
    public static function sendingChannel(?Contact $contact = null): ?Channel
    {
        if ($contact && ($conv = Conversation::with('channel')->where('contact_id', $contact->id)->orderByDesc('last_message_at')->first()) && $conv->channel?->is_active) {
            return $conv->channel;
        }

        return Channel::where('driver', 'walite')->where('is_active', true)->where('status', 'connected')->orderBy('id')->first()
            ?? Channel::where('driver', 'simulator')->where('is_active', true)->first();
    }

    public static function conversationFor(Lead $lead, Channel $channel): Conversation
    {
        $contact = $lead->contact;
        $conv = Conversation::where('channel_id', $channel->id)->where('contact_id', $contact->id)->orderByDesc('last_message_at')->first()
            ?? Conversation::create(['channel_id' => $channel->id, 'contact_id' => $contact->id, 'jid' => preg_replace('/\D+/', '', $contact->phone).'@s.whatsapp.net']);
        if ($conv->lead_id !== $lead->id) {
            $conv->update(['lead_id' => $lead->id]);
        }

        return $conv;
    }

    private function do_send_whatsapp(array $in, bool $approved = false): array
    {
        // Written by an AI employee: make it read like a person wrote it (no filler, WhatsApp formatting).
        $text = \App\Pilot\Ai\Style::clean((string) ($in['message'] ?? ''));
        if ($text === '') {
            return ['error' => 'The message is empty.'];
        }
        $lead = $this->findLead($in);
        if (! $lead && ! empty($in['phone'])) { // a number we do not know yet: make it a lead first
            $made = $this->do_create_lead(['phone' => $in['phone'], 'notes' => 'Contacted on the owner\'s instruction']);
            if (isset($made['error'])) {
                return $made;
            }
            $lead = Lead::with('contact')->find($made['lead_id']);
        }
        if (! $lead) {
            return ['error' => 'Say who to send it to: a lead_id or a phone number.'];
        }
        $contact = $lead->contact;
        $who = $contact->name ?: $contact->phone;
        if ($contact->opted_out) {
            return ['error' => "{$who} asked not to receive messages. Not sent.", '_status' => 'refused', '_lead' => $lead->id];
        }

        // Safety: messages to people who never wrote to us, and long runs of messages, need the owner's OK.
        $knownChat = Message::whereHas('conversation', fn ($q) => $q->where('contact_id', $contact->id))->where('direction', 'in')->exists();
        $cap = max(1, Settings::int('act_send_cap'));
        $why = null;
        if (! $approved) {
            if ($this->sent >= $cap) {
                $why = "this task has already sent {$cap} messages";
            } elseif (! $knownChat && (Settings::get('act_new_contacts') === 'ask' || $this->initiator !== 'owner')) {
                $why = "{$who} has never messaged us";
            }
        }
        if ($why) {
            Approval::create([
                'agent_id' => $this->agent?->id, 'type' => 'action', 'title' => 'Send a WhatsApp message to '.$who,
                'details' => "Waiting for you because {$why}.\n\nMessage:\n{$text}",
                'payload' => ['action' => 'send_whatsapp', 'input' => ['lead_id' => $lead->id, 'message' => $text], 'task_id' => $this->task?->id, 'agent_id' => $this->agent?->id],
            ]);

            return ['waiting_for_approval' => true, 'note' => "Not sent yet: the owner must approve it first ({$why}). Carry on with the rest of the task.", '_status' => 'waiting', '_summary' => "Asked the owner before messaging {$who} ({$why})", '_lead' => $lead->id];
        }

        $channel = self::sendingChannel($contact);
        if (! $channel) {
            return ['error' => 'No WhatsApp number is linked, so nothing can be sent. The owner needs to link a number on the WhatsApp page.', '_lead' => $lead->id];
        }
        $conv = self::conversationFor($lead, $channel);
        $msg = Outbox::queue($conv, $text, 'ai', $this->agent, $this->sent * 20); // a gap between messages, like a person typing them one by one
        $conv->update(['last_message_at' => now(), 'last_preview' => mb_substr($text, 0, 250)]);
        if ($this->sent === 0) {
            Outbox::flush();
        }
        $this->sent++;
        $lead->update(['last_outbound_at' => now(), 'stage' => $lead->stage === 'new' ? 'engaged' : $lead->stage]);
        Log::add($this->agent, 'message', 'Messaged '.$who.($channel->driver === 'simulator' ? ' (test phone)' : ''), $lead->id);

        return ['sent' => true, 'to' => $who, 'via' => $channel->driver === 'simulator' ? 'test phone (not real WhatsApp)' : 'WhatsApp '.($channel->phone ?: $channel->name), 'message_id' => $msg->id,
            '_summary' => 'Sent a WhatsApp message to '.$who, '_lead' => $lead->id];
    }

    private function do_read_chat(array $in): array
    {
        $lead = $this->findLead($in);
        if (! $lead) {
            return ['error' => 'No lead found for that id or number.'];
        }
        $msgs = Message::whereHas('conversation', fn ($q) => $q->where('contact_id', $lead->contact_id))->orderByDesc('id')->limit(min(40, max(1, (int) ($in['limit'] ?? 15))))->get()->reverse()->values();

        return ['with' => $lead->contact->name ?: $lead->contact->phone, 'lead' => $this->leadOut($lead),
            'messages' => $msgs->map(fn ($m) => ['from' => $m->direction === 'in' ? 'customer' : ($m->sender === 'human' ? 'team member' : ($m->sender === 'phone' ? 'owner (phone)' : 'AI')), 'text' => $m->forAi(), 'at' => $m->created_at?->format('d M H:i'), 'status' => $m->status])->all(),
            '_summary' => 'Read the chat with '.($lead->contact->name ?: $lead->contact->phone), '_lead' => $lead->id];
    }

    private function do_list_chats(array $in): array
    {
        $f = $in['filter'] ?? 'recent';
        $list = Conversation::with('contact', 'lead.assignee')->whereNotNull('last_message_at')
            ->when($f === 'unread', fn ($x) => $x->where('unread_count', '>', 0))
            ->when($f === 'needs_person', fn ($x) => $x->whereHas('lead', fn ($l) => $l->where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])))
            ->when($f === 'hot', fn ($x) => $x->whereHas('lead', fn ($l) => $l->where('temperature', 'hot')->whereNotIn('stage', ['won', 'lost'])))
            ->when($f === 'no_reply_24h', fn ($x) => $x->whereHas('lead', fn ($l) => $l->whereNotIn('stage', ['won', 'lost'])->where('last_outbound_at', '<', now()->subDay())->where(fn ($q) => $q->whereNull('last_inbound_at')->orWhereColumn('last_inbound_at', '<', 'last_outbound_at'))))
            ->orderByDesc('last_message_at')->limit(min(30, max(1, (int) ($in['limit'] ?? 15))))->get();

        return ['count' => $list->count(), 'chats' => $list->map(fn ($c) => ['lead_id' => $c->lead_id, 'name' => $c->contact?->name, 'phone' => $c->contact?->phone, 'last_message' => $c->last_preview, 'when' => $c->last_message_at?->diffForHumans(), 'unread' => $c->unread_count, 'stage' => $c->lead?->stage, 'handled_by' => $c->lead?->mode === 'human' ? ($c->lead?->assignee?->name ?? 'a person') : 'AI team'])->all(),
            '_summary' => 'Listed '.$list->count().' chats ('.$f.')'];
    }

    private function do_assign_chat(array $in): array
    {
        $lead = $this->findLead($in);
        if (! $lead) {
            return ['error' => 'No lead with that id.'];
        }
        $to = trim((string) ($in['to'] ?? ''));
        $who = $lead->contact->name ?: $lead->contact->phone;
        if (strcasecmp($to, 'ai') === 0 || stripos($to, 'ai team') !== false) {
            $lead->update(['mode' => 'ai', 'handoff_reason' => null, 'assigned_agent_id' => null]);

            return ['assigned_to' => 'AI team', '_summary' => "Gave the chat with {$who} back to the AI team", '_lead' => $lead->id];
        }
        $person = Agent::where('type', 'human')->where('name', 'like', "%{$to}%")->first() ?? Agent::where('name', 'like', "%{$to}%")->first();
        if (! $person) {
            return ['error' => "No team member called \"{$to}\". Team: ".Agent::where('type', 'human')->pluck('name')->implode(', ')];
        }
        $human = $person->isHuman();
        $lead->update(['assigned_agent_id' => $person->id, 'mode' => $human ? 'human' : 'ai', 'handoff_reason' => $human ? (($in['reason'] ?? '') ?: 'Assigned by '.($this->agent?->name ?? 'you')) : null]);
        Log::add($this->agent, 'handoff', "Gave the chat with {$who} to {$person->name}", $lead->id);

        return ['assigned_to' => $person->name, '_summary' => "Gave the chat with {$who} to {$person->name}", '_lead' => $lead->id];
    }

    private function do_schedule_followup(array $in): array
    {
        $lead = $this->findLead($in);
        if (! $lead) {
            return ['error' => 'No lead with that id.'];
        }
        $when = self::parseWhen((string) ($in['when'] ?? ''));
        if (! $when) {
            return ['error' => 'Could not understand the time "'.($in['when'] ?? '').'". Use for example "tomorrow 11am" or "2026-11-20 16:00".'];
        }
        $lead->update(['next_followup_at' => $when, 'notes' => trim(($lead->notes ? $lead->notes."\n" : '').'Follow up '.$when->format('d M H:i').': '.($in['note'] ?? ''))]);
        $who = $lead->contact->name ?: $lead->contact->phone;

        return ['scheduled_for' => $when->format('D d M Y, H:i'), '_summary' => "Follow-up with {$who} set for ".$when->format('d M H:i'), '_lead' => $lead->id];
    }

    public static function parseWhen(string $text): ?Carbon
    {
        $t = trim(strtolower($text));
        if ($t === '') {
            return null;
        }
        try {
            if (preg_match('/^in (\d+) (minute|hour|day|week)s?$/', $t, $m)) {
                return now()->add((int) $m[1], $m[2]);
            }
            $d = Carbon::parse($text, config('app.timezone'));

            return $d->isPast() ? null : $d;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ------------------------------------------------------------------ catalogue and orders

    private function do_list_products(array $in): array
    {
        $p = Product::where('is_active', true)->orderBy('price')->get(['sku', 'name', 'price', 'mrp', 'stock', 'description']);

        return ['products' => $p->map(fn ($x) => ['sku' => $x->sku, 'name' => $x->name, 'price' => (float) $x->price, 'mrp' => $x->mrp ? (float) $x->mrp : null, 'in_stock' => $x->stock, 'about' => mb_substr((string) $x->description, 0, 160)])->all(), '_summary' => 'Looked at the catalogue'];
    }

    private function do_create_order(array $in): array
    {
        $lead = $this->findLead($in);
        if (! $lead) {
            return ['error' => 'No lead with that id.'];
        }
        $product = Product::where('sku', $in['sku'] ?? '')->where('is_active', true)->first();
        if (! $product) {
            return ['error' => 'No active product with SKU "'.($in['sku'] ?? '').'". Use list_products.'];
        }
        $channel = self::sendingChannel($lead->contact);
        if (! $channel) {
            return ['error' => 'No WhatsApp number is linked, so the customer cannot be told about the order.'];
        }
        $order = Orders::createFromChat($lead, self::conversationFor($lead, $channel), [
            'items' => [['sku' => $product->sku, 'qty' => max(1, (int) ($in['quantity'] ?? 1))]],
            'address' => $in['address'] ?? $lead->contact->address, 'pincode' => $in['pincode'] ?? $lead->contact->pincode, 'payment_method' => $in['payment'] ?? 'upi', 'name' => $lead->contact->name,
        ]);
        if (! $order) {
            return ['error' => 'The order could not be created.'];
        }
        Outbox::flush();

        return ['order' => $order->number, 'total' => (float) $order->total, 'status' => $order->status, '_summary' => "Created order {$order->number} (₹".Orders::money($order->total).') for '.($lead->contact->name ?: $lead->contact->phone), '_lead' => $lead->id];
    }

    // ------------------------------------------------------------------ knowledge and team

    private function do_web_research(array $in): array
    {
        $q = trim((string) ($in['question'] ?? ''));
        if ($q === '') {
            return ['error' => 'Say what to look for.'];
        }
        $n = (int) ($in['how_many'] ?? 0);
        $r = app(LlmClient::class)->research(
            'You are a careful researcher. Search the live web and report only what you find, with the source link for each item. Never invent names, phone numbers, addresses or links. If you find fewer than asked, say how many and why. Lists go in a Markdown table.',
            $q.($n ? "\nFind up to {$n}." : ''), 3500);
        $this->web = $this->web || $r['web'];
        foreach ($r['sources'] as $s) {
            $this->sources[$s['url']] = $s;
        }

        return ['searched_the_web' => $r['web'], 'findings' => mb_substr($r['text'], 0, 9000), 'sources' => array_slice($r['sources'], 0, 15), '_summary' => 'Searched the web: '.mb_substr($q, 0, 90).($r['web'] ? ' ('.count($r['sources']).' sources)' : ' (no live search)')];
    }

    private function do_search_knowledge(array $in): array
    {
        $q = trim((string) ($in['question'] ?? ''));
        if ($q === '') {
            return ['error' => 'Say what to look up.'];
        }
        $hits = \App\Pilot\Knowledge\Knowledge::search($q, 6);

        return ['found' => count($hits), 'results' => array_map(fn ($h) => ['from' => $h['source'] ?: $h['title'], 'title' => $h['title'], 'text' => mb_substr($h['content'], 0, 1500), 'link' => $h['url']], $hits),
            'note' => $hits ? 'Use only these facts.' : 'Nothing in the knowledge base about this. Do not guess; say the team will check.',
            '_summary' => 'Looked up the knowledge base: '.mb_substr($q, 0, 80).' ('.count($hits).' found)'];
    }

    private function do_send_file(array $in, bool $approved = false): array
    {
        $file = \App\Models\KbSource::where('type', 'file')->where('is_active', true)->find((int) ($in['file_id'] ?? 0));
        if (! $file || ! $file->shareable) {
            return ['error' => 'That file is not in the list of files you may send.', '_status' => 'refused'];
        }
        $lead = $this->findLead($in);
        if (! $lead) {
            return ['error' => 'Say who to send it to: a lead_id or a phone number of an existing lead.'];
        }
        $contact = $lead->contact;
        $who = $contact->name ?: $contact->phone;
        if ($contact->opted_out) {
            return ['error' => "{$who} asked not to receive messages. Not sent.", '_status' => 'refused', '_lead' => $lead->id];
        }
        $knownChat = Message::whereHas('conversation', fn ($q) => $q->where('contact_id', $contact->id))->where('direction', 'in')->exists();
        if (! $approved && ($this->sent >= max(1, Settings::int('act_send_cap')) || (! $knownChat && (Settings::get('act_new_contacts') === 'ask' || $this->initiator !== 'owner')))) {
            Approval::create([
                'agent_id' => $this->agent?->id, 'type' => 'action', 'title' => "Send \"{$file->title}\" to {$who}",
                'details' => "Waiting for you because {$who} has never messaged us (or this task sent many messages).\n\nFile: {$file->file_name}".(trim((string) ($in['caption'] ?? '')) !== '' ? "\nMessage: {$in['caption']}" : ''),
                'payload' => ['action' => 'send_file', 'input' => ['lead_id' => $lead->id, 'file_id' => $file->id, 'caption' => (string) ($in['caption'] ?? '')], 'task_id' => $this->task?->id, 'agent_id' => $this->agent?->id],
            ]);

            return ['waiting_for_approval' => true, 'note' => 'Not sent yet: the owner must approve it first.', '_status' => 'waiting', '_summary' => "Asked the owner before sending \"{$file->title}\" to {$who}", '_lead' => $lead->id];
        }
        $channel = self::sendingChannel($contact);
        if (! $channel) {
            return ['error' => 'No WhatsApp number is linked, so nothing can be sent.', '_lead' => $lead->id];
        }
        $conv = self::conversationFor($lead, $channel);
        Outbox::queueFile($conv, $file, (string) ($in['caption'] ?? ''), 'ai', $this->agent, $this->sent * 20);
        if ($this->sent === 0) {
            Outbox::flush();
        }
        $this->sent++;
        Log::add($this->agent, 'message', "Sent \"{$file->title}\" to {$who}", $lead->id);

        return ['sent' => true, 'to' => $who, 'file' => $file->title, '_summary' => "Sent \"{$file->title}\" to {$who}", '_lead' => $lead->id];
    }

    private function do_business_numbers(array $in): array
    {
        [$from, $to] = match ($in['period'] ?? 'today') {
            'yesterday' => [now()->subDay()->startOfDay(), now()->subDay()->endOfDay()],
            'week' => [now()->subDays(6)->startOfDay(), now()],
            'month' => [now()->subDays(29)->startOfDay(), now()],
            default => [now()->startOfDay(), now()],
        };

        return app(\App\Pilot\Agents\Manager::class)->numbers($from, $to) + ['period' => $in['period'] ?? 'today', '_summary' => 'Checked the numbers ('.($in['period'] ?? 'today').')'];
    }

    private function do_save_to_data_room(array $in): array
    {
        $doc = DataRoom::store($this->agent, mb_substr((string) ($in['title'] ?? 'Document'), 0, 200), (string) ($in['content'] ?? ''), 'result', $this->task, array_values($this->sources), $this->web);

        return ['saved' => true, 'document_id' => $doc->id, '_summary' => 'Saved "'.$doc->title.'" to the Data room'];
    }

    private function do_hand_to_colleague(array $in): array
    {
        $name = trim((string) ($in['employee'] ?? ''));
        $to = Agent::where('type', 'ai')->where('enabled', true)->where(fn ($q) => $q->where('name', 'like', "%{$name}%")->orWhere('title', 'like', "%{$name}%"))->first();
        if (! $to) {
            return ['error' => "No AI colleague called \"{$name}\". Team: ".Agent::where('type', 'ai')->where('enabled', true)->get()->map(fn ($a) => "{$a->name} ({$a->title})")->implode(', ')];
        }
        if ($to->id === $this->agent?->id) {
            return ['error' => 'That is you. Do the work yourself.'];
        }
        $task = Task::create([
            'agent_id' => $to->id, 'title' => mb_substr((string) $in['instructions'], 0, 200), 'details' => 'From '.($this->agent?->name ?? 'a colleague').': '.$in['instructions'],
            'parent_task_id' => ($in['include_my_result'] ?? true) ? $this->task?->id : null, 'status' => 'queued', 'source' => 'handoff', 'priority' => $this->task?->priority ?? 'normal',
            // A hand-off waits for this task to finish, so the colleague gets the finished result.
            'due_at' => now()->addSeconds(5),
        ]);
        Log::add($this->agent, 'handoff', "Gave {$to->name} a task: ".mb_substr($task->title, 0, 80));

        return ['handed_to' => $to->name, 'task_id' => $task->id, '_summary' => "Gave {$to->name} a task: ".mb_substr($task->title, 0, 90)];
    }

    /** Called when the owner approves a waiting action. */
    public static function runApproved(Approval $approval): string
    {
        $p = $approval->payload ?? [];
        $acts = new self(Agent::find($p['agent_id'] ?? 0), Task::find($p['task_id'] ?? 0), 'approval');
        $action = $p['action'] ?? '';
        if (! in_array($action, ['send_whatsapp', 'send_file'], true)) {
            return 'Nothing to do.';
        }
        $out = $action === 'send_file' ? $acts->do_send_file((array) ($p['input'] ?? []), true) : $acts->do_send_whatsapp((array) ($p['input'] ?? []), true);
        AgentAction::where('task_id', $p['task_id'] ?? null)->where('action', $action)->where('status', 'waiting')
            ->where('lead_id', $p['input']['lead_id'] ?? null)->update(['status' => isset($out['error']) ? 'failed' : 'done', 'result' => isset($out['error']) ? $out['error'] : 'Sent after your approval']);

        return isset($out['error']) ? 'Could not send: '.$out['error'] : 'Message sent to '.($out['to'] ?? 'them').'.';
    }
}
