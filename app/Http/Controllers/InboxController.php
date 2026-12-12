<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Order;
use App\Models\Task;
use App\Pilot\Actions\Actions;
use App\Pilot\Ai\Brain;
use App\Pilot\Log;
use App\Pilot\Settings;
use App\Pilot\WhatsApp\Inbound;
use App\Pilot\WhatsApp\Outbox;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The WhatsApp workspace: every chat, like WhatsApp Web, shared by the AI team and the people in it.
 * The page loads once; chats and messages update through the small JSON endpoints below.
 */
class InboxController extends Controller
{
    public const FILTERS = ['all' => 'Customers', 'team' => 'Office staff', 'unread' => 'Unread', 'mine' => 'Mine', 'person' => 'Needs a person', 'ai' => 'AI handling', 'hot' => 'Hot', 'starred' => 'Starred'];

    /** People who are not managers see their own chats and the ones nobody has taken. */
    private function scope(Request $request)
    {
        $user = $request->user();
        $q = Conversation::query()->whereNotNull('last_message_at');
        $seesAll = $user->is_director || $user->allows('team') || ($user->role?->abilities !== null && $user->can_do('all_chats') && $user->role?->data_scope !== 'own');
        if (! $seesAll) {
            $me = $user->agent?->id;
            $q->whereHas('lead', fn ($l) => $l->whereNull('assigned_agent_id')->orWhere('assigned_agent_id', $me)->orWhereHas('assignee', fn ($a) => $a->where('type', 'ai')));
        }

        return $q;
    }

    public function index(Request $request)
    {
        $people = Agent::where('enabled', true)->orderByRaw("type = 'ai'")->orderBy('name')->get(['id', 'name', 'title', 'type', 'color']);

        return view('inbox.index', [
            'boot' => [
                'filters' => self::FILTERS,
                'filter' => array_key_exists($request->query('f'), self::FILTERS) ? $request->query('f') : (($request->query('f') === 'you') ? 'person' : 'all'),
                'open' => (int) $request->query('c'),
                'stages' => \App\Pilot\Pipeline::labels(),
                'people' => $people->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'title' => $p->title, 'ai' => $p->type === 'ai', 'color' => $p->color])->values(),
                'departments' => collect(\App\Models\Department::orderBy('sort')->get(['id', 'name'])->map(fn ($d) => ['id' => $d->id, 'name' => $d->name]))
                    ->concat(collect(\App\Pilot\Staff\StaffDesk::PRESETS)->reject(fn ($n) => \App\Models\Department::whereRaw('lower(name) = ?', [mb_strtolower($n)])->exists())->map(fn ($n) => ['id' => null, 'name' => $n]))->values(),
                'canStaff' => $request->user()->is_director || $request->user()->allows('team'),
                'canTask' => $request->user()->allows('tasks'),
                'me' => $request->user()->agent?->id,
                'quick' => self::quickReplies(),
                'files' => \App\Models\KbSource::where('type', 'file')->where('is_active', true)->orderByDesc('shareable')->orderBy('title')->limit(100)->get()
                    ->map(fn ($f) => ['id' => $f->id, 'title' => $f->title, 'name' => $f->file_name, 'sendable' => $f->shareable, 'image' => $f->isImage()])->values(),
                'urls' => [
                    'chats' => route('inbox.chats'), 'chat' => route('inbox.chat', ['conversation' => '__ID__']), 'send' => route('inbox.send', ['conversation' => '__ID__']),
                    'mode' => route('inbox.mode', ['conversation' => '__ID__']), 'lead' => route('inbox.lead', ['conversation' => '__ID__']), 'suggest' => route('inbox.suggest', ['conversation' => '__ID__']),
                    'retry' => route('inbox.retry', ['message' => '__ID__']), 'new' => route('inbox.new'), 'action' => route('inbox.action', ['conversation' => '__ID__']), 'older' => route('inbox.older', ['conversation' => '__ID__']), 'remove' => route('inbox.remove', ['conversation' => '__ID__']), 'export' => route('inbox.export', ['conversation' => '__ID__']),
                    'msgAction' => route('inbox.message.action', ['message' => '__ID__']), 'knowledge' => route('knowledge', ['tab' => 'files']), 'ask' => route('inbox.ask', ['conversation' => '__ID__']),
                    'orders' => route('orders'), 'leads' => route('leads'), 'accounts' => $request->user()->allows('accounts') ? route('accounts') : null, 'inbox' => url('inbox'), 'staff' => url('staff'),
                ],
                'testOnly' => ! \App\Models\Channel::where('driver', 'walite')->where('is_active', true)->exists(),
            ],
        ]);
    }

    public static function quickReplies(): array
    {
        $raw = (string) Settings::get('quick_replies', '');
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $raw))));
        $upi = Settings::get('upi_id');

        return $lines;
    }

    // ------------------------------------------------------------------ JSON

    private static function color(string $seed): string
    {
        $palette = ['#54C8FF', '#7BE0A4', '#F2B36B', '#E58BB5', '#B79CF5', '#6BC5F2', '#F27B6B', '#4FE0A6'];

        return $palette[abs(crc32($seed)) % count($palette)];
    }

    private function chatJson(Conversation $c): array
    {
        $lead = $c->lead;
        $last = $c->relationLoaded('lastMessage') ? $c->lastMessage : null;
        $typing = ($lead?->mode === 'ai' && $c->reply_due_at && $c->reply_due_at->isFuture());

        return [
            'id' => $c->id, 'name' => $c->contact?->name ?: '+'.$c->contact?->phone, 'phone' => $c->contact?->phone,
            'initial' => mb_strtoupper(mb_substr($c->contact?->name ?: '#', 0, 1)), 'color' => self::color((string) $c->contact_id),
            'preview' => $c->last_preview, 'at' => $c->last_message_at?->toIso8601String(),
            'time' => $c->last_message_at ? ($c->last_message_at->isToday() ? $c->last_message_at->format('H:i') : ($c->last_message_at->isYesterday() ? 'Yesterday' : $c->last_message_at->format('d/m/y'))) : '',
            'unread' => $c->unread_count, 'mode' => $lead?->mode ?? 'ai', 'handler' => $lead?->assignee?->name, 'handler_ai' => $lead?->assignee ? $lead->assignee->type === 'ai' : true,
            'lead_id' => $lead?->id, 'pipe' => $lead ? ($lead->pipeline ?: \App\Pilot\Pipeline::MAIN) : null, 'stage' => $lead?->stage, 'temperature' => $lead?->temperature, 'labels' => $lead?->labels ?? [], 'opted_out' => (bool) $c->contact?->opted_out,
            'staff' => $c->contact?->staff_agent_id ? ($c->contact->staffAgent?->department?->name ?: 'Staff') : null,
            'last_dir' => $last?->direction, 'last_status' => $last?->status, 'typing' => $typing, 'test' => $c->channel?->driver === 'simulator',
            'cover' => ($cv = \App\Pilot\Presence::coverFor($lead)) ? ['name' => $cv['name'] ?? 'The team', 'back' => \App\Pilot\Presence::backText($cv), 'waiting' => isset($cv['flagged'][(string) $lead->id])] : null,
            'pinned' => (bool) $c->pinned_at, 'archived' => (bool) $c->archived_at, 'marked_unread' => (bool) $c->marked_unread, 'blocked' => (bool) $c->contact?->blocked_at,
        ];
    }

    private function messageJson(Message $m): array
    {
        $who = match ($m->sender) {
            'customer' => null,
            'human' => $m->agent?->name ?? 'Team',
            'phone' => 'From phone',
            default => $m->agent?->name ?? 'AI',
        };

        return [
            'id' => $m->id, 'dir' => $m->direction, 'sender' => $m->sender, 'who' => $who, 'ai' => $m->sender === 'ai', 'type' => $m->type,
            // Photos, videos, voice notes and documents open inside Chats.
            'file' => $m->hasFile() || ! empty($m->meta['gateway_file']) ? route('inbox.media', $m) : null,
            'fileName' => $m->media_name ?: ($m->media_path ? basename($m->media_path) : null),
            'mime' => $m->media_mime, 'size' => $m->media_size, 'label' => $m->type !== 'text' ? $m->label() : null,
            'seconds' => $m->meta['seconds'] ?? null, 'ptt' => (bool) ($m->meta['ptt'] ?? false),
            'location' => $m->meta['location'] ?? null, 'contacts' => $m->meta['contacts'] ?? null,
            'tooBig' => (bool) ($m->meta['too_big'] ?? false), 'missing' => $m->type !== 'text' && ! $m->hasFile() && empty($m->meta['gateway_file']) && in_array($m->type, ['image', 'video', 'audio', 'document', 'sticker'], true),
            'body' => (string) $m->body, 'status' => $m->status, 'error' => $m->error,
            'at' => ($m->sent_at ?? $m->created_at)?->toIso8601String(), 'time' => ($m->sent_at ?? $m->created_at)?->format('H:i'),
            'day' => ($d = ($m->sent_at ?? $m->created_at)) ? ($d->isToday() ? 'Today' : ($d->isYesterday() ? 'Yesterday' : $d->format('d F Y'))) : '',
            'scheduled' => $m->status === 'pending' && $m->send_after && $m->send_after->isFuture(),
            'quote' => $m->quote ? ['text' => (string) ($m->quote['text'] ?? ''), 'mine' => $m->reply_to_id ? Message::whereKey($m->reply_to_id)->value('direction') === 'out' : null, 'id' => $m->reply_to_id] : null,
            'reactions' => $m->reactions, 'revoked' => (bool) $m->revoked_at, 'starred' => (bool) $m->starred,
            'canRevoke' => $m->direction === 'out' && $m->wa_message_id && ! $m->revoked_at && ($m->sent_at ?? $m->created_at)?->gt(now()->subHours(48)),
        ];
    }

    public function chats(Request $request)
    {
        $f = $request->query('f', 'all');
        $q = trim((string) $request->query('q'));
        $me = $request->user()->agent?->id;
        $digits = preg_replace('/\D+/', '', $q);

        $list = $this->scope($request)->with('contact', 'lead.assignee', 'channel')
            ->addSelect(['last_message_id' => Message::select('id')->whereColumn('conversation_id', 'conversations.id')->latest('id')->limit(1)])
            ->when($f === 'archived', fn ($x) => $x->whereNotNull('archived_at'), fn ($x) => $x->whereNull('archived_at'))
            // Office staff chats live in their own tab, away from customers.
            ->when($f === 'team', fn ($x) => $x->whereHas('contact', fn ($c) => $c->whereNotNull('staff_agent_id')), fn ($x) => $x->whereDoesntHave('contact', fn ($c) => $c->whereNotNull('staff_agent_id')))
            ->when($f === 'unread', fn ($x) => $x->where(fn ($y) => $y->where('unread_count', '>', 0)->orWhere('marked_unread', true)))
            ->when($f === 'starred', fn ($x) => $x->whereHas('messages', fn ($m) => $m->where('starred', true)))
            ->when($f === 'mine', fn ($x) => $x->whereHas('lead', fn ($l) => $l->where('assigned_agent_id', $me)))
            ->when($f === 'person', fn ($x) => $x->whereHas('lead', fn ($l) => $l->where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])))
            ->when($f === 'ai', fn ($x) => $x->whereHas('lead', fn ($l) => $l->where('mode', 'ai')))
            ->when($f === 'hot', fn ($x) => $x->whereHas('lead', fn ($l) => $l->where('temperature', 'hot')->whereNotIn('stage', ['won', 'lost'])))
            ->when($q !== '', fn ($x) => $x->where(fn ($y) => $y->whereHas('contact', fn ($c) => $c->where('name', 'like', "%{$q}%")
                ->when(strlen($digits) >= 3, fn ($cc) => $cc->orWhere('phone', 'like', "%{$digits}%")))->orWhere('last_preview', 'like', "%{$q}%")))
            ->orderByRaw('pinned_at is null')->orderByDesc('pinned_at')->orderByDesc('last_message_at')->limit(150)->get();

        $last = Message::whereIn('id', $list->pluck('last_message_id')->filter())->get()->keyBy('id');
        foreach ($list as $c) {
            $c->setRelation('lastMessage', $last[$c->last_message_id] ?? null);
        }
        $all = $this->scope($request);

        return response()->json([
            'chats' => $list->map(fn ($c) => $this->chatJson($c))->values(),
            'counts' => [
                'unread' => (clone $all)->whereNull('archived_at')->whereDoesntHave('contact', fn ($c) => $c->whereNotNull('staff_agent_id'))->where(fn ($y) => $y->where('unread_count', '>', 0)->orWhere('marked_unread', true))->count(),
                'team' => (clone $all)->whereNull('archived_at')->whereHas('contact', fn ($c) => $c->whereNotNull('staff_agent_id'))->where('unread_count', '>', 0)->count(),
                'archived' => (clone $all)->whereNotNull('archived_at')->count(),
                'archived_unread' => (clone $all)->whereNotNull('archived_at')->where('unread_count', '>', 0)->count(),
                'person' => (clone $all)->whereHas('lead', fn ($l) => $l->where('mode', 'human')->whereNotIn('stage', ['won', 'lost']))->count(),
                'mine' => $me ? (clone $all)->whereHas('lead', fn ($l) => $l->where('assigned_agent_id', $me))->count() : 0,
            ],
        ]);
    }

    public function chat(Request $request, Conversation $conversation)
    {
        abort_unless($this->scope($request)->whereKey($conversation->id)->exists() || ! $conversation->last_message_at, 403);
        $after = (int) $request->query('after');
        $conversation->load('contact', 'lead.assignee', 'lead.campaign', 'channel');
        if (($conversation->unread_count || $conversation->marked_unread) && $request->boolean('read', true)) {
            $conversation->update(['unread_count' => 0, 'marked_unread' => false]);
        }
        if ($request->boolean('read', true)) {
            Outbox::markRead($conversation);   // the customer sees blue ticks, as on WhatsApp Web
        }
        // Messages in time order: older chats from the phone arrive later than newer ones, so the id order is not the time order.
        $limit = max(250, min(5000, (int) $request->query('limit', 250)));
        $when = 'COALESCE(sent_at, created_at)';
        $msgs = $after
            ? $conversation->messages()->with('agent')->where('id', '>', $after)->orderByRaw("$when, id")->get()
            : $conversation->messages()->with('agent')->orderByRaw("$when DESC, id DESC")->limit($limit)->get()->reverse()->values();
        // Older messages arrived while the chat is open: the screen redraws instead of adding them at the bottom.
        $reload = false;
        if ($after && $msgs->isNotEmpty()) {
            $newestShown = $conversation->messages()->where('id', '<=', $after)->max(\Illuminate\Support\Facades\DB::raw($when));
            $reload = $newestShown && $msgs->contains(fn ($m) => ($m->sent_at ?? $m->created_at) < \Carbon\Carbon::parse($newestShown)->subSecond());
        }
        $total = $after ? null : $conversation->messages()->count();
        // Status changes (ticks) on recent outgoing messages, so the open chat stays current.
        $ticks = $after ? $conversation->messages()->where('direction', 'out')->where('id', '<=', $after)->where('updated_at', '>=', now()->subMinutes(10))->get(['id', 'status', 'error'])->map(fn ($m) => ['id' => $m->id, 'status' => $m->status, 'error' => $m->error]) : [];

        $lead = $conversation->lead;
        $contact = $conversation->contact;
        $pendingAi = $conversation->messages()->where('direction', 'out')->where('status', 'pending')->where('sender', 'ai')->with('agent')->first();

        return response()->json([
            'chat' => $this->chatJson($conversation),
            'messages' => $reload ? [] : $msgs->map(fn ($m) => $this->messageJson($m))->values(),
            'reload' => $reload,
            'older' => $after ? null : ['in_pilot' => max(0, $total - $msgs->count()), 'limit' => $limit,
                'phone' => $conversation->channel?->driver === 'walite' && $conversation->channel?->status === 'connected'],
            'ticks' => $ticks,
            // Reactions, stars and deletions on messages already on screen.
            'changed' => $after ? $conversation->messages()->with('agent')->where('id', '<=', $after)->where('updated_at', '>=', now()->subSeconds(20))->limit(30)->get()->map(fn ($m) => $this->messageJson($m))->values() : [],
            'typing' => ($lead?->mode === 'ai' && $conversation->reply_due_at?->isFuture()) || $pendingAi ? (($pendingAi?->agent?->name ?? $lead?->assignee?->name ?? \App\Pilot\Team::get('sales')?->name ?? 'AI').' is typing…') : null,
            'staff' => $after || ! $contact?->staff_agent_id ? null : (function () use ($contact) {
                $a = $contact->staffAgent()->with('department')->first();

                return $a ? ['id' => $a->id, 'name' => $a->name, 'title' => $a->title, 'department' => $a->department?->name, 'department_id' => $a->department_id, 'phone' => $contact->phone,
                    'tasks' => Task::where('agent_id', $a->id)->latest('id')->limit(12)->get()->map(fn ($t) => ['id' => $t->id, 'title' => $t->title, 'status' => $t->status, 'due' => $t->due_at?->format('d M, h:i A'), 'done' => $t->finished_at?->format('d M, h:i A'), 'result' => $t->status === 'done' ? $t->result : null]),
                ] : null;
            })(),
            'lead' => $after ? null : [
                'id' => $lead?->id, 'name' => $contact?->name, 'phone' => $contact?->phone,
                'saved_name' => $contact?->saved_name, 'wa_name' => $contact?->wa_name, 'name_source' => $contact?->name_source, 'city' => $contact?->city, 'address' => $contact?->address, 'language' => $contact?->language,
                'stage' => $lead?->stage, 'temperature' => $lead?->temperature, 'score' => $lead?->score, 'interest' => $lead?->interest, 'summary' => $lead?->summary,
                'notes' => $lead?->notes, 'labels' => $lead?->labels ?? [], 'mode' => $lead?->mode, 'assigned' => $lead?->assigned_agent_id, 'reason' => $lead?->handoff_reason,
                'ad' => $lead?->campaign?->name, 'followup' => $lead?->next_followup_at?->format('d M, H:i'), 'opted_out' => (bool) $contact?->opted_out,
                'channel' => $conversation->channel?->driver === 'simulator' ? 'Test phone' : ($conversation->channel?->phone ? '+'.$conversation->channel->phone : $conversation->channel?->name),
                'due' => $contact && $request->user()->allows('accounts') && ($pty = \App\Pilot\Accounts\Books::partyByPhone($contact->phone)) ? \App\Pilot\Accounts\Books::balance($pty['id']) : null,
                'orders' => $contact ? Order::where('contact_id', $contact->id)->latest('id')->limit(5)->get()->map(fn ($o) => ['number' => $o->number, 'status' => str_replace('_', ' ', $o->status), 'total' => '₹'.\App\Pilot\Orders::money($o->total)]) : [],
                'actions' => $lead ? \App\Models\AgentAction::with('agent')->where('lead_id', $lead->id)->latest('id')->limit(6)->get()->map(fn ($a) => ['text' => ($a->agent?->name ?? 'You').': '.$a->result, 'ago' => $a->created_at->diffForHumans(null, true)]) : [],
            ],
        ]);
    }

    public function send(Request $request, Conversation $conversation)
    {
        $data = $request->validate([
            'text' => 'required_without_all:file,file_id|nullable|max:4000',
            'file' => 'nullable|file|max:'.(30 * 1024),
            'file_id' => 'nullable|integer|exists:kb_sources,id',
            'reply_to' => 'nullable|integer',
        ], ['file.max' => 'The file is bigger than 30 MB. WhatsApp cannot take it here; send it from the phone.']);
        $me = $request->user()->agent;
        $text = trim((string) ($data['text'] ?? ''));
        if ($request->hasFile('file')) {
            // A file from this computer: photo, video, PDF, any document. The text goes with it as its caption.
            $up = $request->file('file');
            $name = Str::limit(preg_replace('/[^\pL\pN ._()\-]+/u', '_', $up->getClientOriginalName()) ?: 'file', 150, '');
            $path = $up->storeAs('whatsapp/'.$conversation->id.'/out', Str::random(8).'_'.$name, 'local');
            $msg = Outbox::queueMedia($conversation, $path, $name, \App\Support\Mime::of($up->getRealPath(), $up->getClientOriginalName()) ?: 'application/octet-stream', $text, 'human', $me);
        } elseif (! empty($data['file_id'])) {
            $file = \App\Models\KbSource::where('type', 'file')->findOrFail($data['file_id']);
            $msg = Outbox::queueFile($conversation, $file, $text, 'human', $me);
        } else {
            $msg = Outbox::queue($conversation, $text, 'human', $me);
        }
        if (! empty($data['reply_to']) && $conversation->messages()->whereKey($data['reply_to'])->exists()) {
            $q = Message::find($data['reply_to']);
            $msg->update(['reply_to_id' => $q->id, 'quote' => ['id' => $q->wa_message_id, 'text' => mb_substr((string) ($q->body ?: $q->label()), 0, 300)]]);
        }
        $conversation->update(['last_message_at' => now(), 'last_preview' => mb_substr($msg->media_path ? $msg->label().($text !== '' ? ' · '.$text : '') : $text, 0, 250), 'reply_due_at' => null, 'archived_at' => null]);
        Outbox::flush();

        // Typing a reply yourself means you have taken this chat over.
        if ($conversation->lead && $conversation->lead->mode === 'ai' && ! $request->boolean('keep_ai')) {
            $conversation->lead->update(['mode' => 'human', 'handoff_reason' => ($me?->name ?? 'You').' took over the chat', 'next_followup_at' => null, 'assigned_agent_id' => $me?->id]);
        }

        return response()->json(['ok' => true, 'message' => $this->messageJson($msg->fresh('agent'))]);
    }

    /** Newest message of a chat, as the phone needs it for archive / delete / mark unread. */
    private function lastKey(Conversation $c): ?array
    {
        $m = $c->messages()->whereNotNull('wa_message_id')->where('wa_message_id', 'not like', 'sim-%')->latest('id')->first();

        return $m ? ['id' => $m->wa_message_id, 'from_me' => $m->direction === 'out', 'timestamp' => ($m->sent_at ?? $m->created_at)->timestamp] : null;
    }

    /** Also do it on the phone (when the number is linked through the Lite connector). Returns a note when that failed. */
    private function onPhone(Conversation $c, string $action): ?string
    {
        $ch = $c->channel;
        if (! $ch || $ch->driver !== 'walite' || $ch->status !== 'connected') {
            return null;
        }
        try {
            app(\App\Pilot\WhatsApp\GatewayClient::class)->chatAction($ch->session_key, (string) $c->jid, $action, $this->lastKey($c));

            return null;
        } catch (\Throwable $e) {
            return ' (Done in Pilot; the phone did not confirm: '.mb_substr($e->getMessage(), 0, 120).')';
        }
    }

    /** Chat menu: pin, archive, mark unread, block, clear or delete a chat. */
    public function chatAction(Request $request, Conversation $conversation)
    {
        abort_unless($this->scope($request)->whereKey($conversation->id)->exists(), 403);
        $action = (string) $request->validate(['action' => 'required|in:pin,unpin,archive,unarchive,unread,read,block,unblock,clear,delete,close'])['action'];
        $user = $request->user();
        $phone = $request->boolean('phone', true);
        $who = $conversation->contact?->name ?: '+'.$conversation->contact?->phone;
        if (in_array($action, ['clear', 'delete', 'block'], true) && ! $user->is_director && ! $user->can_do('delete_chats')) {
            return response()->json(['message' => 'Your role cannot delete or block chats. Ask the Director.'], 403);
        }
        $note = null;
        switch ($action) {
            case 'pin':
                if (Conversation::whereNotNull('pinned_at')->count() >= 5) {
                    return response()->json(['message' => 'You can pin up to 5 chats. Unpin one first.'], 422);
                }
                $conversation->update(['pinned_at' => now()]);
                $msg = 'Chat pinned to the top.';
                break;
            case 'unpin': $conversation->update(['pinned_at' => null]); $msg = 'Chat unpinned.'; break;
            case 'archive': $conversation->update(['archived_at' => now(), 'pinned_at' => null]); $msg = 'Chat archived. Find it under "Archived".'; break;
            case 'unarchive': $conversation->update(['archived_at' => null]); $msg = 'Chat moved back to your chats.'; break;
            case 'close': // done with this client for now: the chat is archived, the AI stops waiting for a person, the client leaves the office
                $conversation->update(['archived_at' => now(), 'pinned_at' => null, 'reply_due_at' => null, 'unread_count' => 0]);
                if ($conversation->lead && $conversation->lead->mode === 'human') {
                    $conversation->lead->update(['mode' => 'ai', 'handoff_reason' => null, 'assigned_agent_id' => null]);
                }
                Log::add($user->agent, 'message', 'Closed the chat with '.$who, $conversation->lead_id);
                $msg = "Chat with {$who} closed. If they write again, it opens by itself.";
                $phone = false;
                break;
            case 'unread': $conversation->update(['marked_unread' => true]); $msg = 'Marked as unread.'; break;
            case 'read': $conversation->update(['marked_unread' => false, 'unread_count' => 0]); Outbox::markRead($conversation); $msg = 'Marked as read.'; break;
            case 'block':
                $conversation->contact?->update(['blocked_at' => now()]);
                $conversation->lead?->update(['mode' => 'human', 'next_followup_at' => null, 'handoff_reason' => 'Blocked by '.($user->name)]);
                $msg = "{$who} is blocked. Nothing will be sent to them.";
                break;
            case 'unblock': $conversation->contact?->update(['blocked_at' => null]); $msg = "{$who} is unblocked."; break;
            default: // clear, delete
                $note = $phone ? $this->onPhone($conversation, $action) : null;
                foreach ($conversation->messages()->whereNotNull('media_path')->pluck('media_path') as $p) {
                    if (str_starts_with($p, 'whatsapp/')) {
                        \Illuminate\Support\Facades\Storage::disk('local')->delete($p);
                    }
                }
                $conversation->messages()->delete();
                if ($action === 'delete') {
                    $conversation->delete();
                    if ($conversation->contact) {   // older history from the phone does not bring it back
                        \Illuminate\Support\Facades\DB::table('removed_chats')->insert(['channel_id' => $conversation->channel_id, 'phone_key' => $conversation->contact->phone_key, 'removed_at' => now()]);
                    }
                    $msg = "Chat with {$who} deleted. The lead and its history stay under Leads.";
                } else {
                    $conversation->update(['last_preview' => null, 'unread_count' => 0]);
                    $msg = 'All messages in this chat were cleared.';
                }
                Log::add($user->agent, 'message', ucfirst($action === 'delete' ? 'deleted' : 'cleared').' the chat with '.$who, $conversation->lead_id);

                return response()->json(['ok' => true, 'message' => $msg.($note ?? ''), 'gone' => $action === 'delete']);
        }
        if ($phone && in_array($action, ['pin', 'unpin', 'archive', 'unarchive', 'unread', 'read', 'block', 'unblock'], true) && $action !== 'read') {
            $note = $this->onPhone($conversation, $action);
        }

        return response()->json(['ok' => true, 'message' => $msg.($note ?? ''), 'chat' => $this->chatJson($conversation->fresh(['contact', 'lead.assignee', 'channel']))]);
    }

    /** Message menu: react, star, delete for me, delete for everyone. */
    public function messageAction(Request $request, Message $message)
    {
        abort_unless($this->scope($request)->whereKey($message->conversation_id)->exists(), 403);
        $d = $request->validate(['action' => 'required|in:react,star,delete_me,delete_all', 'emoji' => 'nullable|string|max:16']);
        $conv = $message->conversation;
        $ch = $conv->channel;
        $live = $ch && $ch->driver === 'walite' && $ch->status === 'connected' && $message->wa_message_id && ! str_starts_with($message->wa_message_id, 'sim-');
        $gw = app(\App\Pilot\WhatsApp\GatewayClient::class);
        try {
            switch ($d['action']) {
                case 'react':
                    $emoji = (string) ($d['emoji'] ?? '');
                    if ($live) {
                        $gw->react($ch->session_key, (string) $conv->jid, $message->wa_message_id, $message->direction === 'out', $emoji);
                    }
                    $re = $message->reactions ?? [];
                    if ($emoji === '' || ($re['team'] ?? null) === $emoji) {
                        unset($re['team']);
                    } else {
                        $re['team'] = $emoji;
                    }
                    $message->update(['reactions' => $re ?: null]);
                    break;
                case 'star':
                    $message->update(['starred' => ! $message->starred]);
                    break;
                case 'delete_all':
                    abort_unless($message->direction === 'out' && ! $message->revoked_at, 422, 'Only your own messages can be deleted for everyone.');
                    if ($live) {
                        $gw->revoke($ch->session_key, (string) $conv->jid, $message->wa_message_id);
                    }
                    Inbound::revoke($message);
                    break;
                case 'delete_me':
                    if ($message->media_path && str_starts_with($message->media_path, 'whatsapp/')) {
                        \Illuminate\Support\Facades\Storage::disk('local')->delete($message->media_path);
                    }
                    $message->delete();

                    return response()->json(['ok' => true, 'gone' => true]);
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => 'WhatsApp did not accept it: '.mb_substr($e->getMessage(), 0, 160)], 422);
        }

        return response()->json(['ok' => true, 'message' => $this->messageJson($message->fresh('agent'))]);
    }

    /** The whole chat as a text file. */
    public function export(Request $request, Conversation $conversation)
    {
        abort_unless($request->user()->can_do('export'), 403, 'Your role cannot export chats.');
        abort_unless($this->scope($request)->whereKey($conversation->id)->exists(), 403);
        $name = $conversation->contact?->name ?: '+'.$conversation->contact?->phone;
        $lines = ["WhatsApp chat with {$name} (+{$conversation->contact?->phone}) — exported from Pilot on ".now()->format('d M Y H:i'), ''];
        foreach ($conversation->messages()->with('agent')->orderBy('id')->cursor() as $m) {
            $who = $m->direction === 'in' ? $name : ($m->agent?->name ?? ($m->sender === 'phone' ? 'Phone' : 'Team'));
            $text = $m->revoked_at ? '(deleted)' : trim(($m->type !== 'text' ? '['.$m->label().'] ' : '').$m->body);
            $lines[] = ($m->sent_at ?? $m->created_at)->format('d/m/Y H:i').' - '.$who.': '.$text;
        }

        return response()->streamDownload(fn () => print(implode("\n", $lines)), 'chat-'.preg_replace('/[^A-Za-z0-9]+/', '-', $name).'.txt', ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** Opens a photo, video, voice note or document from a chat (fetched from the WhatsApp gateway if needed). */
    public function media(Request $request, Message $message)
    {
        abort_unless($this->scope($request)->whereKey($message->conversation_id)->exists(), 403);
        if (! $message->hasFile() && ! empty($message->meta['gateway_file'])) {
            Inbound::fetchMedia($message, (string) $message->meta['gateway_session'], (string) $message->meta['gateway_file']);
            $message->refresh();
        }
        $path = $message->filePath();
        abort_unless($path && is_file($path), 404, 'This file is no longer here. Open WhatsApp on the phone to see it.');
        $name = $message->media_name ?: basename($path);
        $mime = $message->media_mime ?: \App\Support\Mime::of($path, $message->media_name);

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.addslashes($name).'"',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function retry(Message $message)
    {
        abort_unless($message->direction === 'out' && $message->status === 'failed', 422);
        $message->update(['status' => 'pending', 'error' => null, 'send_after' => now()]);
        Outbox::flush();

        return response()->json(['ok' => true, 'message' => $this->messageJson($message->fresh('agent'))]);
    }

    public function mode(Request $request, Conversation $conversation)
    {
        $mode = $request->input('mode') === 'ai' ? 'ai' : 'human';
        $me = $request->user()->agent;
        // Remember the hand-over, so the AI knows a person had the chat and carries on from there (plus the person's note).
        if ($lead = $conversation->lead) {
            $mem = (array) $lead->memory;
            if ($mode === 'human') {
                $mem['human_since'] = now()->toIso8601String();
                unset($mem['handback']);
            } elseif ($lead->mode === 'human') {
                $mem['handback'] = ['at' => now()->toIso8601String(), 'since' => $mem['human_since'] ?? null, 'by' => $me?->name ?? 'A team member',
                    'note' => mb_substr(trim((string) $request->input('note')), 0, 400)];
                unset($mem['human_since']);
            }
            $lead->memory = $mem;
            $lead->save();
        }
        $conversation->lead?->update(['mode' => $mode, 'handoff_reason' => $mode === 'ai' ? null : ($me?->name ?? 'You').' took over the chat', 'next_followup_at' => null,
            'assigned_agent_id' => $mode === 'human' ? $me?->id : null]);
        // Handing back to the AI with customer messages unanswered: let the AI reply now.
        if ($mode === 'ai' && $conversation->messages()->latest('id')->value('direction') === 'in') {
            $conversation->update(['reply_due_at' => now()->addSeconds(3)]);
        }
        Log::add($me, 'mode', ($mode === 'ai' ? 'AI is back on the chat with ' : ($me?->name ?? 'You').' took over the chat with ').($conversation->contact->name ?: $conversation->contact->phone), $conversation->lead_id);

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'mode' => $mode])
            : back()->with('ok', $mode === 'ai' ? 'The AI team is handling this chat again.' : 'You are handling this chat. The AI will stay quiet.');
    }

    /** Asks the phone for messages older than the oldest one in Pilot (WhatsApp on-demand history). */
    public function older(Request $request, Conversation $conversation)
    {
        abort_unless($this->scope($request)->whereKey($conversation->id)->exists(), 403);
        $channel = $conversation->channel;
        if ($channel?->driver !== 'walite' || $channel->status !== 'connected') {
            return response()->json(['message' => 'Connect the WhatsApp number first. Older messages come from the phone.'], 422);
        }
        $oldest = $conversation->messages()->whereNotNull('wa_message_id')->orderByRaw('COALESCE(sent_at, created_at), id')->first();
        if (! $oldest) {
            return response()->json(['message' => 'There is no WhatsApp message in this chat yet to start from.'], 422);
        }
        try {
            app(\App\Pilot\WhatsApp\GatewayClient::class)->history($channel->session_key, (string) $conversation->jid, [
                'id' => $oldest->wa_message_id, 'from_me' => $oldest->direction === 'out', 'timestamp' => ($oldest->sent_at ?? $oldest->created_at)->getTimestamp(),
            ], 50);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'The phone could not be asked right now. Try again in a minute.'], 502);
        }

        return response()->json(['ok' => true, 'message' => 'Asked your phone for older messages. They appear here in a few seconds (the phone must be online).']);
    }

    /**
     * Removes a lead and/or a chat from Pilot. Nothing is deleted on the phone unless "phone" is ticked.
     * A removed chat is not brought back by older history from the phone; a new message from the person starts a fresh chat.
     */
    public function remove(Request $request, Conversation $conversation)
    {
        abort_unless($this->scope($request)->whereKey($conversation->id)->exists(), 403);
        $o = $request->validate(['lead' => 'boolean', 'chat' => 'boolean', 'phone' => 'boolean']);
        $user = $request->user();
        if (! $user->is_director && ! $user->can_do('delete_chats')) {
            return response()->json(['message' => 'Your role cannot remove chats or leads. Ask the Director.'], 403);
        }
        $removeLead = (bool) ($o['lead'] ?? false);
        $removeChat = (bool) ($o['chat'] ?? false);
        if (! $removeLead && ! $removeChat) {
            return response()->json(['message' => 'Choose what to remove.'], 422);
        }
        $contact = $conversation->contact;
        $who = $contact?->name ?: '+'.$contact?->phone;
        $done = [];

        if ($removeLead && ($lead = $conversation->lead)) {
            Conversation::where('lead_id', $lead->id)->update(['lead_id' => null]);
            \App\Models\Message::where('direction', 'out')->where('status', 'pending')->where('sender', 'ai')->where('conversation_id', $conversation->id)
                ->update(['status' => 'failed', 'error' => 'Not sent: the lead was removed']);
            $lead->delete();
            $conversation->update(['reply_due_at' => null]);
            $done[] = 'the lead was removed from the Sales pipeline';
        }

        if ($removeChat) {
            $note = ($o['phone'] ?? false) ? $this->onPhone($conversation, 'delete') : null;
            foreach ($conversation->messages()->whereNotNull('media_path')->pluck('media_path') as $p) {
                if (str_starts_with($p, 'whatsapp/')) {
                    \Illuminate\Support\Facades\Storage::disk('local')->delete($p);
                }
            }
            $conversation->messages()->delete();
            $conversation->delete();
            if ($contact) {
                \Illuminate\Support\Facades\DB::table('removed_chats')->insert(['channel_id' => $conversation->channel_id, 'phone_key' => $contact->phone_key, 'removed_at' => now()]);
            }
            $done[] = 'the chat was removed from Pilot'.(($o['phone'] ?? false) ? ' and from the phone' : ' (it stays on your phone)');
        }
        Log::add($user->agent, 'message', 'Removed '.($removeLead && $removeChat ? 'the lead and chat' : ($removeLead ? 'the lead' : 'the chat')).' for '.$who);

        return response()->json(['ok' => true, 'gone' => $removeChat, 'message' => ucfirst(implode(', and ', $done) ?: 'Nothing to remove').'.'.($note ?? '')]);
    }

    public function lead(Request $request, Conversation $conversation)
    {
        $data = $request->validate([
            'stage' => ['nullable', \Illuminate\Validation\Rule::in(\App\Pilot\Pipeline::allKeys())], 'temperature' => 'nullable|in:hot,warm,cold', 'name' => 'nullable|max:120',
            'city' => 'nullable|max:120', 'interest' => 'nullable|max:200', 'notes' => 'nullable|max:5000', 'labels' => 'nullable|array', 'labels.*' => 'string|max:30',
            'assigned_agent_id' => 'nullable', 'opted_out' => 'nullable|boolean',
        ]);
        $lead = $conversation->lead;
        if (! $lead) {
            return response()->json(['error' => 'This chat has no lead.'], 422);
        }
        $changes = array_intersect_key($data, array_flip(['stage', 'temperature', 'interest', 'notes', 'labels']));
        if (($data['stage'] ?? null) === 'won' && $lead->stage !== 'won') {
            $changes['won_at'] = now();
        }
        if (in_array($data['stage'] ?? '', ['won', 'lost'])) {
            $changes['next_followup_at'] = null;
        }
        if ($request->has('assigned_agent_id')) {
            $to = $data['assigned_agent_id'] ? Agent::find($data['assigned_agent_id']) : null;
            $changes['assigned_agent_id'] = $to?->id;
            // Giving the chat to a person makes it theirs; giving it to an AI employee (or to nobody) puts the AI back on.
            $changes['mode'] = $to && $to->isHuman() ? 'human' : 'ai';
            $changes['handoff_reason'] = $to && $to->isHuman() ? 'Assigned to '.$to->name.' by '.($request->user()->name) : null;
            Log::add($request->user()->agent, 'handoff', 'Gave the chat with '.($conversation->contact->name ?: $conversation->contact->phone).' to '.($to?->name ?? 'the AI team'), $lead->id);
        }
        $lead->update($changes);
        $conversation->contact->update(array_filter(['name' => $data['name'] ?? null, 'city' => $data['city'] ?? null], fn ($v) => $v !== null)
            + (isset($data['name']) && $data['name'] !== $conversation->contact->name ? ['name_source' => 'user'] : []));   // a name typed here is never replaced by WhatsApp names
        if ($request->has('opted_out')) {
            $conversation->contact->update(['opted_out' => (bool) $data['opted_out']]);
        }

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('ok', 'Lead updated.');
    }

    /** A draft reply from the AI for a person to check and send. Nothing is sent. */
    public function suggest(Conversation $conversation, Brain $brain)
    {
        $contact = $conversation->contact;
        $lead = $conversation->lead;
        $recent = $conversation->messages()->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))->orderByDesc('id')->limit(24)->get()->reverse()->values();
        if ($recent->isEmpty()) {
            return response()->json(['text' => 'Namaste! Thank you for contacting '.Settings::get('business_name').'. How can I help you?']);
        }
        $d = $brain->converse([
            'text' => (string) $recent->where('direction', 'in')->last()?->body,
            'history' => $recent->map(fn ($m) => ['role' => $m->direction === 'in' ? 'user' : 'assistant', 'content' => (string) $m->body])->all(),
            'contact_name' => $contact?->name, 'language' => $contact?->language,
            'lead' => $lead?->only(['stage', 'score', 'summary', 'temperature', 'interest']) ?? [], 'memory' => $lead?->memory ?? [],
            'orders' => $contact ? Order::where('contact_id', $contact->id)->latest('id')->limit(3)->get(['number', 'status', 'payment_status', 'total'])->toArray() : [],
        ]);

        return response()->json(['text' => trim(implode("\n\n", (array) ($d['replies'] ?? [])))]);
    }

    /** Ask an AI employee to do something about this chat ("send him the price list and a follow-up on Monday"). */
    public function ask(Request $request, Conversation $conversation)
    {
        $data = $request->validate(['agent_id' => 'required|exists:agents,id', 'text' => 'required|max:1000']);
        $agent = Agent::findOrFail($data['agent_id']);
        abort_unless($agent->type === 'ai', 422, 'Choose an AI employee.');
        $who = $conversation->contact->name ?: $conversation->contact->phone;
        $task = Task::create(['agent_id' => $agent->id, 'title' => mb_substr($data['text'], 0, 200), 'status' => 'queued', 'source' => 'owner',
            'details' => "About the WhatsApp chat with {$who} (lead id {$conversation->lead_id}, phone {$conversation->contact->phone}). Read the chat first (read_chat with lead_id {$conversation->lead_id}). Instruction from ".$request->user()->name.': '.$data['text']]);
        Log::add($agent, 'task_new', 'New task about '.$who.': '.$task->title, $conversation->lead_id);

        return response()->json(['ok' => true, 'text' => $agent->name.' is on it. You will see what was done here and in Tasks.']);
    }

    /** Start a chat with a new number: creates the contact and lead, then sends the first message. */
    public function newChat(Request $request)
    {
        $data = $request->validate(['phone' => 'required|max:30', 'name' => 'nullable|max:120', 'message' => 'required|max:4000', 'ai' => 'nullable|boolean']);
        $phone = Actions::normalisePhone($data['phone']);
        if (strlen($phone) < 10) {
            return response()->json(['error' => 'That number looks incomplete.'], 422);
        }
        $me = $request->user()->agent;
        $contact = Contact::firstOrCreate(['phone_key' => Inbound::phoneKey($phone)], ['phone' => $phone, 'name' => $data['name'] ?? null]);
        if ((! $contact->name || $contact->wasRecentlyCreated) && ! empty($data['name'])) {
            $contact->update(['name' => $data['name'], 'name_source' => 'user']);
        }
        if ($contact->opted_out) {
            return response()->json(['error' => ($contact->name ?: $phone).' asked not to receive messages.'], 422);
        }
        $lead = Lead::where('contact_id', $contact->id)->whereNotIn('stage', ['won', 'lost'])->latest('id')->first()
            ?? Lead::create(['contact_id' => $contact->id, 'source' => 'outgoing', 'stage' => 'engaged', 'mode' => 'ai', 'temperature' => 'warm', 'score' => 30, 'followup_step' => 0, 'memory' => [], 'notes' => 'Chat started by '.($me?->name ?? $request->user()->name)]);
        $channel = Actions::sendingChannel($contact);
        if (! $channel) {
            return response()->json(['error' => 'No WhatsApp number is linked yet. Link one on the WhatsApp page.'], 422);
        }
        if ($channel->driver === 'walite' && $channel->status === 'connected' && app(\App\Pilot\WhatsApp\GatewayClient::class)->hasWhatsApp($channel->session_key, $phone) === false) {
            return response()->json(['error' => "+{$phone} is not on WhatsApp. Check the number."], 422);
        }
        $conv = Actions::conversationFor($lead->load('contact'), $channel);
        Outbox::queue($conv, $data['message'], 'human', $me);
        $conv->update(['last_message_at' => now(), 'last_preview' => mb_substr($data['message'], 0, 250)]);
        Outbox::flush();
        $lead->update(['mode' => $request->boolean('ai', true) ? 'ai' : 'human', 'assigned_agent_id' => $request->boolean('ai', true) ? null : $me?->id, 'last_outbound_at' => now()]);
        Log::add($me, 'message', 'Started a chat with '.($contact->name ?: $phone), $lead->id);

        return response()->json(['ok' => true, 'id' => $conv->id]);
    }
}
