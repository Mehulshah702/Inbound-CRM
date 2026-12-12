@extends('layouts.app')
@section('title', 'Knowledge')
@section('subtitle', 'Everything your team answers customers from: answers, policies, files and your website.')
@section('actions')
    <button class="btn" data-kb-tab="test"><x-icon name="search" /> Test</button>
    <button class="btn primary" data-open="dlg-kb-add"><x-icon name="plus" /> Add knowledge</button>
@endsection

@php
    $catChip = ['process' => 'violet', 'faq' => 'sky', 'objection' => 'amber', 'policy' => 'mint', 'pricing' => 'amber', 'shipping' => 'sky', 'returns' => 'rose', 'product' => 'mint', 'script' => '', 'tone' => 'sky', 'escalation' => 'rose', 'company' => 'mint', 'other' => ''];
    $statusChip = fn ($s) => match ($s->status) {
        'ready' => '<span class="chip mint">Ready</span>',
        'failed' => '<span class="chip rose" title="'.e($s->error).'">Could not read</span>',
        'queued' => '<span class="chip amber" data-kb-live>Waiting…</span>',
        default => '<span class="chip amber" data-kb-live>Reading…</span>',
    };
    $size = fn ($b) => $b >= 1048576 ? round($b / 1048576, 1).' MB' : max(1, round($b / 1024)).' KB';
    $fileIcon = fn ($s) => match (strtolower(pathinfo((string) $s->file_name, PATHINFO_EXTENSION))) {
        'pdf' => ['PDF', '#F27B6B'], 'docx' => ['DOC', '#6BC5F2'], 'xlsx', 'csv' => ['XLS', '#4FD1A0'], 'pptx' => ['PPT', '#F2B36B'],
        'jpg', 'jpeg', 'png', 'webp', 'gif' => ['IMG', '#B58BF2'], 'mp4' => ['VID', '#B58BF2'], 'mp3', 'ogg', 'm4a' => ['AUD', '#B58BF2'], default => ['TXT', '#9AA9B5'],
    };
    $empty = $stats['answers'] + $stats['files'] + $stats['websites'] + $stats['notes'] + $stats['processes'] === 0;
    $tabs = ['all' => 'Everything', 'answers' => 'Answers', 'files' => 'Files', 'websites' => 'Websites', 'notes' => 'Notes and policies', 'processes' => 'Company processes', 'test' => 'Test'];
    $counts = ['answers' => $stats['answers'], 'files' => $stats['files'], 'websites' => $stats['websites'], 'notes' => $stats['notes'], 'processes' => $stats['processes']];
@endphp

@section('content')
<div class="kb stack" style="gap:18px" id="kb"
     data-status-url="{{ route('knowledge.status') }}" data-test-url="{{ route('knowledge.test') }}" data-upload-url="{{ route('knowledge.upload') }}" data-tab="{{ $tab }}">

    {{-- Numbers --}}
    <div class="grid g4">
        <div class="card kpi" style="--glow: rgba(107,197,242,.25)"><div class="l"><x-icon name="knowledge" /> Answers</div><div class="v">{{ $stats['answers'] }}</div><div class="s">{{ $stats['notes'] }} notes and policies</div></div>
        <div class="card kpi" style="--glow: rgba(242,123,107,.22)"><div class="l"><x-icon name="file" /> Files</div><div class="v">{{ $stats['files'] }}</div><div class="s">{{ $stats['sendable'] }} can be sent to customers</div></div>
        <div class="card kpi" style="--glow: rgba(79,209,160,.25)"><div class="l"><x-icon name="globe" /> Website pages</div><div class="v">{{ $stats['pages'] }}</div><div class="s">from {{ $stats['websites'] }} {{ Str::plural('website', $stats['websites']) }}</div></div>
        <div class="card kpi" style="--glow: rgba(242,179,107,.25)"><div class="l"><x-icon name="bolt" /> Used in replies</div><div class="v">{{ number_format($stats['used']) }}</div><div class="s">{{ number_format($stats['passages']) }} searchable passages · {{ $stats['chars'] >= 1000 ? number_format($stats['chars'] / 1000).'k' : $stats['chars'] }} characters</div></div>
    </div>

    {{-- Tabs + filter --}}
    <div class="card" style="padding:0">
        <div class="kb-bar">
            <div class="tasks-tabs" style="border:0;padding:0">
                @foreach ($tabs as $k => $v)
                    <a href="{{ route('knowledge', ['tab' => $k]) }}" data-kb-tab="{{ $k }}" class="{{ $tab === $k ? 'on' : '' }}">{{ $v }}@if (! empty($counts[$k]))<em>{{ $counts[$k] }}</em>@endif</a>
                @endforeach
            </div>
            <label class="kb-filter"><x-icon name="search" /><input type="search" id="kb-filter" placeholder="Filter what is listed…" aria-label="Filter knowledge"></label>
        </div>
    </div>

    {{-- ── Everything ── --}}
    <section data-kb-panel="all" @if ($tab !== 'all') hidden @endif>
        @if ($empty)
            <div class="card stack" style="gap:16px">
                <div><h2>Teach your team about your business</h2><p class="muted" style="margin-top:4px">Your AI team only says what is written here and in your Catalogue. Start with your website, then add your price list, policies and the answers to common questions.</p></div>
                <div class="kb-start">
                    <button class="kb-tile" data-open="dlg-kb-website"><x-icon name="globe" /><b>Add your website</b><span>Pilot reads your pages: products, about us, contact, FAQs.</span></button>
                    <button class="kb-tile" data-kb-tab="files"><x-icon name="upload" /><b>Upload files</b><span>Brochures, price lists, catalogues, policies (PDF, Word, Excel…).</span></button>
                    <button class="kb-tile" data-open="dlg-kb-answer" data-title="Add an answer" data-fill='{"category":"faq"}'><x-icon name="knowledge" /><b>Write answers</b><span>The questions customers ask most, with your answer.</span></button>
                    <button class="kb-tile" data-open="dlg-kb-note" data-title="Write a note or policy" data-fill='{"category":"policy"}'><x-icon name="note" /><b>Notes and policies</b><span>Return policy, delivery rules, how to talk to customers.</span></button>
                    <button class="kb-tile" data-open="dlg-kb-process" data-title="Write a company process" data-fill='{"category":"process","always_use":1}'><x-icon name="tasks" /><b>Company processes</b><span>How your business works, step by step, in Markdown. Your whole AI team follows it.</span></button>
                </div>
            </div>
        @else
            <div class="grid g2">
                <div class="card stack" style="gap:10px">
                    <div class="row"><h3>Latest answers</h3><a class="btn sm right" href="{{ route('knowledge', ['tab' => 'answers']) }}" data-kb-tab="answers">All answers</a></div>
                    @forelse ($articles->sortByDesc('updated_at')->take(5) as $a)
                        <div class="kb-mini" data-kb-item><span class="chip {{ $catChip[$a->category] ?? '' }}">{{ $categories[$a->category] ?? $a->category }}</span><span class="truncate">{{ $a->question }}</span></div>
                    @empty
                        <p class="muted small">No written answers yet.</p>
                    @endforelse
                </div>
                <div class="card stack" style="gap:10px">
                    <div class="row"><h3>Files, websites and notes</h3><a class="btn sm right" href="{{ route('knowledge', ['tab' => 'files']) }}" data-kb-tab="files">All files</a></div>
                    @forelse ($files->concat($websites)->concat($notes)->sortByDesc('updated_at')->take(6) as $s)
                        <div class="kb-mini" data-kb-item>
                            <x-icon :name="$s->type === 'website' ? 'globe' : ($s->type === 'note' ? 'note' : 'file')" />
                            <span class="truncate">{{ $s->title }}</span>
                            <span class="right">{!! $statusChip($s) !!}</span>
                        </div>
                    @empty
                        <p class="muted small">No files, websites or notes yet.</p>
                    @endforelse
                </div>
            </div>
        @endif
    </section>

    {{-- ── Answers ── --}}
    <section data-kb-panel="answers" @if ($tab !== 'answers') hidden @endif class="stack" style="gap:14px">
        <div class="row" style="gap:8px;flex-wrap:wrap">
            <button class="btn primary" data-open="dlg-kb-answer" data-title="Add an answer" data-fill='{"category":"faq"}'><x-icon name="plus" /> Add answer</button>
            <button class="btn" data-open="dlg-kb-import"><x-icon name="upload" /> Import from CSV</button>
            @if ($stats['answers'])<a class="btn" href="{{ route('knowledge.answers.export') }}"><x-icon name="download" /> Export CSV</a>@endif
            <span class="muted small right">Answers are matched to what customers write. Written answers count more than file text.</span>
        </div>
        <div class="grid g2">
            @forelse ($articles as $a)
                <div class="card stack kb-answer {{ $a->is_active ? '' : 'off' }}" style="gap:8px" data-kb-item>
                    <div class="row" style="gap:6px;flex-wrap:wrap">
                        <span class="chip {{ $catChip[$a->category] ?? '' }}">{{ $categories[$a->category] ?? $a->category }}</span>
                        @if ($a->always_use)<span class="chip sky" title="Always given to the AI"><x-icon name="pin" /> Always used</span>@endif
                        @if ($a->origin === 'web')<span class="chip amber" title="Your AI team found this on the internet when a customer asked"><x-icon name="globe" /> From the internet{{ $a->is_active ? '' : ' · check it' }}</span>@endif
                        @unless ($a->is_active)<span class="chip">Switched off</span>@endunless
                        <span class="muted small right" title="Times used in replies">{{ $a->used_count }}× used</span>
                    </div>
                    <h3>{{ $a->question }}</h3>
                    <p class="muted kb-clamp">{{ $a->answer }}</p>
                    @if ($a->keywords)<p class="small muted"><b>Also matches:</b> {{ $a->keywords }}</p>@endif
                    @if ($a->source_url)<p class="small"><a href="{{ $a->source_url }}" target="_blank" rel="noopener" style="color:var(--mint)">Source: {{ Str::limit(preg_replace('#^https?://(www\.)?#', '', $a->source_url), 60) }}</a></p>@endif
                    <div class="row" style="gap:6px;margin-top:2px">
                        <button class="btn sm" data-open="dlg-kb-answer" data-title="Edit answer" data-fill="{{ json_encode(['id' => $a->id, 'category' => $a->category, 'question' => $a->question, 'answer' => $a->answer, 'keywords' => $a->keywords, 'always_use' => $a->always_use ? 1 : 0, 'is_active' => $a->is_active ? 1 : 0]) }}"><x-icon name="edit" /> Edit</button>
                        <form method="post" action="{{ route('knowledge.answer.toggle', $a) }}">@csrf<button class="btn sm {{ ! $a->is_active && $a->origin === 'web' ? 'primary' : '' }}">{{ $a->is_active ? 'Switch off' : ($a->origin === 'web' ? 'Correct: use it' : 'Switch on') }}</button></form>
                        <form method="post" action="{{ route('knowledge.answer.delete', $a) }}" data-confirm="Remove this answer?" class="right">@csrf @method('delete')<button class="btn sm danger" aria-label="Remove"><x-icon name="trash" /></button></form>
                    </div>
                </div>
            @empty
                <div class="card empty" style="grid-column:1/-1"><b>No answers yet</b>Add the questions customers ask most, with the answer you want given, or import them from a CSV file.</div>
            @endforelse
        </div>
    </section>

    {{-- ── Files ── --}}
    <section data-kb-panel="files" @if ($tab !== 'files') hidden @endif class="stack" style="gap:14px">
        <form class="card kb-drop" id="kb-drop" method="post" action="{{ route('knowledge.upload') }}" enctype="multipart/form-data">
            @csrf
            <input type="file" name="files[]" id="kb-files" multiple hidden
                   accept=".pdf,.docx,.xlsx,.pptx,.csv,.txt,.md,.json,.html,.htm,.rtf,.jpg,.jpeg,.png,.webp,.gif,.mp4,.mp3,.ogg,.m4a">
            <div class="kb-drop-zone" id="kb-zone" tabindex="0" role="button" aria-label="Choose files to upload">
                <x-icon name="upload" />
                <b>Drop files here, or click to choose</b>
                <span>PDF, Word, Excel, PowerPoint, CSV, text, web pages, pictures · up to {{ $maxUpload }} MB each · 20 at a time</span>
                <span class="kb-picked" id="kb-picked"></span>
            </div>
            <div class="kb-drop-opts">
                <div><label class="f" for="kb-up-cat">Type</label>
                    <select name="category" id="kb-up-cat"><option value="">Guess from the file name</option>@foreach ($categories as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
                <div style="flex:2"><label class="f" for="kb-up-desc">What is it? <span class="muted">(optional)</span></label>
                    <input type="text" name="description" id="kb-up-desc" maxlength="1000" placeholder="e.g. Price list for dealers, 2026"></div>
                <label class="switch" style="align-self:flex-end;padding-bottom:9px"><input type="checkbox" name="shareable" value="1"><i></i> Customers can receive these files</label>
                <button class="btn primary" style="align-self:flex-end" id="kb-up-btn" disabled><x-icon name="upload" /> Upload</button>
            </div>
            <div class="kb-progress" id="kb-progress" hidden><i></i><span>Uploading…</span></div>
        </form>

        <div class="card" style="padding:0">
            @forelse ($files as $f)
                @php [$tag, $col] = $fileIcon($f); @endphp
                <div class="kb-row {{ $f->is_active ? '' : 'off' }}" data-kb-item data-kb-source="{{ $f->id }}">
                    <span class="kb-ftype" style="--c: {{ $col }}">{{ $tag }}</span>
                    <div class="kb-main">
                        <div class="row" style="gap:8px;flex-wrap:wrap"><b class="truncate">{{ $f->title }}</b>{!! $statusChip($f) !!}<span class="chip {{ $catChip[$f->category] ?? '' }}">{{ $categories[$f->category] ?? $f->category }}</span>
                            @if ($f->shareable)<span class="chip sky" title="Your AI team may send this file on WhatsApp"><x-icon name="send" /> Sendable</span>@endif</div>
                        <div class="small muted">{{ $f->file_name }} · {{ $size($f->size) }}@if ($f->pages) · {{ $f->pages }} {{ Str::plural('page', $f->pages) }}@endif
                            @if ($f->chars) · {{ number_format($f->chars) }} characters read @elseif ($f->isImage()) · picture (not read, can be sent) @endif
                            · used {{ $f->used_count }}×</div>
                        @if ($f->description)<div class="small">{{ $f->description }}</div>@endif
                        @if ($f->status === 'failed')<div class="small" style="color:var(--rose)">{{ $f->error }}</div>@endif
                    </div>
                    <div class="kb-acts">
                        <label class="switch" title="Customers can receive this file"><input type="checkbox" data-kb-flag="shareable" {{ $f->shareable ? 'checked' : '' }} data-url="{{ route('knowledge.source.update', $f) }}"><i></i><span class="small">Send</span></label>
                        <label class="switch" title="Use this file in replies"><input type="checkbox" data-kb-flag="is_active" {{ $f->is_active ? 'checked' : '' }} data-url="{{ route('knowledge.source.update', $f) }}"><i></i><span class="small">On</span></label>
                        <button class="btn sm icon" title="See what was read" data-kb-preview="{{ route('knowledge.source.preview', $f) }}"><x-icon name="eye" /></button>
                        <a class="btn sm icon" title="Open the file" href="{{ route('knowledge.source.file', $f) }}" target="_blank" rel="noopener"><x-icon name="download" /></a>
                        <button class="btn sm icon" title="Edit" data-open="dlg-kb-source" data-title="Edit file" data-action="{{ route('knowledge.source.update', $f) }}" data-fill="{{ json_encode(['title' => $f->title, 'category' => $f->category, 'description' => $f->description, 'shareable' => $f->shareable ? 1 : 0, 'always_use' => $f->always_use ? 1 : 0]) }}"><x-icon name="edit" /></button>
                        <form method="post" action="{{ route('knowledge.source.refresh', $f) }}">@csrf<button class="btn sm icon" title="Read again"><x-icon name="refresh" /></button></form>
                        <form method="post" action="{{ route('knowledge.source.delete', $f) }}" data-confirm="Remove this file from Knowledge?">@csrf @method('delete')<button class="btn sm icon danger" title="Remove"><x-icon name="trash" /></button></form>
                    </div>
                </div>
            @empty
                <div class="empty"><b>No files yet</b>Upload your brochure, price list, catalogue or policies. Switch on "Customers can receive these files" for anything your team may send on WhatsApp.</div>
            @endforelse
        </div>
    </section>

    {{-- ── Websites ── --}}
    <section data-kb-panel="websites" @if ($tab !== 'websites') hidden @endif class="stack" style="gap:14px">
        <form class="card kb-site-form" method="post" action="{{ route('knowledge.website') }}">
            @csrf
            <div style="flex:3"><label class="f" for="kb-url">Website address</label><input type="text" name="url" id="kb-url" required maxlength="1000" placeholder="www.yourcompany.com" value="{{ $websites->isEmpty() ? $website : '' }}"></div>
            <div><label class="f" for="kb-max">Pages to read</label><select name="max_pages" id="kb-max"><option value="10">Up to 10</option><option value="30" selected>Up to 30</option><option value="100">Up to 100</option><option value="300">Up to 300</option></select></div>
            <div><label class="f" for="kb-wcat">Type</label><select name="category" id="kb-wcat">@foreach ($categories as $k => $v)<option value="{{ $k }}" @selected($k === 'company')>{{ $v }}</option>@endforeach</select></div>
            <button class="btn primary" style="align-self:flex-end"><x-icon name="globe" /> Read website</button>
            <p class="small muted" style="flex-basis:100%;margin:0">Pilot reads the pages of the site (it also uses the sitemap), skips menus repeated on every page, and reads linked PDFs. It keeps reading in the background; press "Read again" after you change your site.</p>
        </form>

        <div class="card" style="padding:0">
            @forelse ($websites as $w)
                @php $max = (int) ($w->meta['max'] ?? 30); @endphp
                <div class="kb-row {{ $w->is_active ? '' : 'off' }}" data-kb-item data-kb-source="{{ $w->id }}">
                    <span class="kb-ftype" style="--c:#4FD1A0"><x-icon name="globe" /></span>
                    <div class="kb-main">
                        <div class="row" style="gap:8px;flex-wrap:wrap"><b class="truncate">{{ $w->title }}</b>{!! $statusChip($w) !!}<span class="chip {{ $catChip[$w->category] ?? '' }}">{{ $categories[$w->category] ?? $w->category }}</span></div>
                        <div class="small muted"><a href="{{ $w->url }}" target="_blank" rel="noopener" class="truncate" style="color:inherit">{{ $w->url }}</a></div>
                        <div class="small muted"><span data-kb-pages>{{ $w->pages }}</span> of up to {{ $max }} pages read · {{ number_format($w->chars) }} characters · used {{ $w->used_count }}×@if ($w->synced_at) · finished {{ $w->synced_at->diffForHumans() }}@endif</div>
                        @if (in_array($w->status, ['queued', 'reading']))<div class="meter" style="max-width:340px"><i style="width: {{ min(100, round(100 * $w->pages / max(1, $max))) }}%"></i></div>@endif
                        @if ($w->status === 'failed')<div class="small" style="color:var(--rose)">{{ $w->error }}</div>@endif
                    </div>
                    <div class="kb-acts">
                        <label class="switch" title="Use this website in replies"><input type="checkbox" data-kb-flag="is_active" {{ $w->is_active ? 'checked' : '' }} data-url="{{ route('knowledge.source.update', $w) }}"><i></i><span class="small">On</span></label>
                        <button class="btn sm icon" title="See the pages read" data-kb-preview="{{ route('knowledge.source.preview', $w) }}"><x-icon name="eye" /></button>
                        <button class="btn sm icon" title="Edit" data-open="dlg-kb-source" data-title="Edit website" data-action="{{ route('knowledge.source.update', $w) }}" data-fill="{{ json_encode(['title' => $w->title, 'category' => $w->category, 'max_pages' => $max, 'always_use' => $w->always_use ? 1 : 0]) }}"><x-icon name="edit" /></button>
                        <form method="post" action="{{ route('knowledge.source.refresh', $w) }}">@csrf<button class="btn sm icon" title="Read again"><x-icon name="refresh" /></button></form>
                        <form method="post" action="{{ route('knowledge.source.delete', $w) }}" data-confirm="Remove this website from Knowledge?">@csrf @method('delete')<button class="btn sm icon danger" title="Remove"><x-icon name="trash" /></button></form>
                    </div>
                </div>
            @empty
                <div class="empty"><b>No websites yet</b>Add your company website above. Product pages, "About us", contact details and FAQs become answers for your team.</div>
            @endforelse
        </div>
    </section>

    {{-- ── Notes and policies ── --}}
    <section data-kb-panel="notes" @if ($tab !== 'notes') hidden @endif class="stack" style="gap:14px">
        <div class="row" style="gap:8px;flex-wrap:wrap">
            <button class="btn primary" data-open="dlg-kb-note" data-title="Write a note or policy" data-fill='{"category":"policy"}'><x-icon name="plus" /> Write a note or policy</button>
            <button class="btn" data-open="dlg-kb-note" data-title="Brand voice" data-fill='{"category":"tone","title":"How we talk to customers","always_use":1}'><x-icon name="note" /> Brand voice</button>
            <button class="btn" data-open="dlg-kb-note" data-title="When to call a person" data-fill='{"category":"escalation","title":"When to hand a chat to a person","always_use":1}'><x-icon name="user" /> When to call a person</button>
            <span class="muted small right">No length limit. "Brand voice" and "When to call a person" notes are always given to the AI.</span>
        </div>
        <div class="grid g2">
            @forelse ($notes as $n)
                <div class="card stack {{ $n->is_active ? '' : 'off' }}" style="gap:8px" data-kb-item>
                    <div class="row" style="gap:6px;flex-wrap:wrap">
                        <span class="chip {{ $catChip[$n->category] ?? '' }}">{{ $categories[$n->category] ?? $n->category }}</span>
                        @if ($n->always_use || in_array($n->category, ['tone', 'escalation']))<span class="chip sky"><x-icon name="pin" /> Always used</span>@endif
                        <span class="muted small right">{{ number_format(mb_strlen((string) $n->body)) }} characters · used {{ $n->used_count }}×</span>
                    </div>
                    <h3>{{ $n->title }}</h3>
                    <p class="muted kb-clamp">{{ $n->body }}</p>
                    <div class="row" style="gap:6px">
                        <button class="btn sm" data-open="dlg-kb-note" data-title="Edit note" data-fill="{{ json_encode(['id' => $n->id, 'title' => $n->title, 'category' => $n->category, 'body' => $n->body, 'always_use' => $n->always_use ? 1 : 0]) }}"><x-icon name="edit" /> Edit</button>
                        <label class="switch" title="Use this note in replies"><input type="checkbox" data-kb-flag="is_active" {{ $n->is_active ? 'checked' : '' }} data-url="{{ route('knowledge.source.update', $n) }}"><i></i><span class="small">On</span></label>
                        <form method="post" action="{{ route('knowledge.source.delete', $n) }}" data-confirm="Remove this note?" class="right">@csrf @method('delete')<button class="btn sm danger" aria-label="Remove"><x-icon name="trash" /></button></form>
                    </div>
                </div>
            @empty
                <div class="card empty" style="grid-column:1/-1"><b>No notes yet</b>Write your return policy, delivery rules, warranty, payment terms, or how your team should talk to customers. Paste whole documents if you like.</div>
            @endforelse
        </div>
    </section>

    {{-- ── Company processes ── --}}
    <section data-kb-panel="processes" @if ($tab !== 'processes') hidden @endif class="stack" style="gap:14px">
        <div class="card stack" style="gap:10px">
            <div class="row" style="gap:10px;flex-wrap:wrap;align-items:flex-start">
                <div style="flex:1 1 420px">
                    <h2>How your company works</h2>
                    <p class="muted small" style="margin-top:4px">Write down your processes (order handling, dispatch, approvals, follow-ups, complaints…) as Markdown documents. Every AI employee reads them and follows them in chats, tasks and meetings. Internal steps are not shared with customers unless it helps them.</p>
                </div>
                <div class="row" style="gap:8px;flex-wrap:wrap">
                    <button class="btn primary" data-open="dlg-kb-process" data-title="Write a company process" data-fill='{"category":"process","always_use":1}'><x-icon name="plus" /> Write a process</button>
                    <form method="post" action="{{ route('knowledge.upload') }}" enctype="multipart/form-data" id="kb-proc-up">@csrf
                        <input type="hidden" name="category" value="process">
                        <label class="btn" tabindex="0"><x-icon name="upload" /> Upload .md file<input type="file" name="files[]" accept=".md,.markdown,.txt,.docx,.pdf" multiple hidden onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()"></label>
                    </form>
                </div>
            </div>
        </div>
        <div class="grid g2">
            @forelse ($processes as $p)
                <div class="card stack {{ $p->is_active ? '' : 'off' }}" style="gap:8px" data-kb-item>
                    <div class="row" style="gap:6px;flex-wrap:wrap">
                        <span class="chip violet"><x-icon name="tasks" /> Process</span>
                        @if ($p->is_active)<span class="chip sky"><x-icon name="pin" /> Followed by your AI team</span>@endif
                        @if ($p->type === 'file'){!! $statusChip($p) !!}<span class="muted small">{{ $p->file_name }}</span>@endif
                        <span class="muted small right">{{ number_format($p->type === 'note' ? mb_strlen((string) $p->body) : (int) $p->chars) }} characters</span>
                    </div>
                    <h3>{{ $p->title }}</h3>
                    @if ($p->type === 'note')<div class="kb-md kb-clamp" data-md>{{ $p->body }}</div>@else<p class="muted small">{{ $p->description ?: 'Uploaded file. Its text is read and followed like a written process.' }}</p>@endif
                    <div class="row" style="gap:6px">
                        @if ($p->type === 'note')
                            <button class="btn sm" data-open="dlg-kb-process" data-title="Edit process" data-fill="{{ json_encode(['id' => $p->id, 'title' => $p->title, 'category' => 'process', 'body' => $p->body, 'always_use' => 1]) }}"><x-icon name="edit" /> Edit</button>
                            <a class="btn sm" href="{{ route('knowledge.note.md', $p) }}"><x-icon name="download" /> .md</a>
                        @else
                            <a class="btn sm" href="{{ route('knowledge.source.file', $p) }}" target="_blank"><x-icon name="download" /> Open</a>
                        @endif
                        <label class="switch" title="Follow this process"><input type="checkbox" data-kb-flag="is_active" {{ $p->is_active ? 'checked' : '' }} data-url="{{ route('knowledge.source.update', $p) }}"><i></i><span class="small">On</span></label>
                        <form method="post" action="{{ route('knowledge.source.delete', $p) }}" data-confirm="Remove this process?" class="right">@csrf @method('delete')<button class="btn sm danger" aria-label="Remove"><x-icon name="trash" /></button></form>
                    </div>
                </div>
            @empty
                <div class="card empty" style="grid-column:1/-1"><b>No processes yet</b>Press "Write a process" and start from the template, or upload a Markdown (.md) file you already have. One process per document works best: for example "How we handle a new order" or "Dispatch and delivery".</div>
            @endforelse
        </div>
    </section>

    {{-- ── Test ── --}}
    <section data-kb-panel="test" @if ($tab !== 'test') hidden @endif class="stack" style="gap:14px">
        <form class="card kb-test" id="kb-test">
            <label class="f" for="kb-q">Write a message as a customer would</label>
            <div class="row" style="gap:10px">
                <input type="text" id="kb-q" maxlength="1000" placeholder="e.g. Do you deliver to Nagpur? What is the return policy?" style="flex:1" required>
                <button class="btn primary"><x-icon name="send" /> Test</button>
            </div>
            <div class="small muted" style="margin-top:8px">{{ $aiOn ? 'Shows the knowledge Pilot finds and the reply your AI team would write.' : 'Shows the knowledge Pilot finds. Connect an AI key in Settings to also see the reply your AI team would write.' }}</div>
        </form>
        <div id="kb-test-out" class="stack" style="gap:14px"></div>
    </section>
</div>

{{-- Add: choose what --}}
<dialog id="dlg-kb-add">
    <div class="dh"><h2>Add knowledge</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
    <div class="db">
        <div class="kb-start">
            <button class="kb-tile" data-close data-kb-tab="files"><x-icon name="upload" /><b>Upload files</b><span>PDF, Word, Excel, PowerPoint, CSV, pictures.</span></button>
            <button class="kb-tile" data-close data-open="dlg-kb-website"><x-icon name="globe" /><b>Website</b><span>Your company website or any page about your products.</span></button>
            <button class="kb-tile" data-close data-open="dlg-kb-answer" data-title="Add an answer" data-fill='{"category":"faq"}'><x-icon name="knowledge" /><b>Answer</b><span>A question customers ask, and your answer.</span></button>
            <button class="kb-tile" data-close data-open="dlg-kb-note" data-title="Write a note or policy" data-fill='{"category":"policy"}'><x-icon name="note" /><b>Note or policy</b><span>Long text: policies, terms, scripts, brand voice.</span></button>
        </div>
    </div>
</dialog>

{{-- Website (quick add) --}}
<dialog id="dlg-kb-website">
    <form method="post" action="{{ route('knowledge.website') }}">
        @csrf
        <div class="dh"><h2>Add a website</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db stack">
            <div><label class="f" for="kbw-url">Website address</label><input type="text" id="kbw-url" name="url" required maxlength="1000" placeholder="www.yourcompany.com" value="{{ $website }}"></div>
            <div class="fields">
                <div><label class="f" for="kbw-max">Pages to read</label><select id="kbw-max" name="max_pages"><option value="10">Up to 10</option><option value="30" selected>Up to 30</option><option value="100">Up to 100</option><option value="300">Up to 300</option></select></div>
                <div><label class="f" for="kbw-cat">Type</label><select id="kbw-cat" name="category">@foreach ($categories as $k => $v)<option value="{{ $k }}" @selected($k === 'company')>{{ $v }}</option>@endforeach</select></div>
            </div>
            <div class="hint">The first page is read now and the rest in the background. Pages appear under Websites as they are read.</div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary"><x-icon name="globe" /> Read website</button></div>
    </form>
</dialog>

{{-- Answer --}}
<dialog id="dlg-kb-answer" style="width:min(720px, calc(100vw - 32px))">
    <form method="post" action="{{ route('knowledge.answer') }}">
        @csrf
        <input type="hidden" name="id">
        <div class="dh"><h2 data-title="Answer">Answer</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db stack">
            <div class="fields">
                <div><label class="f" for="kba-cat">Type</label><select id="kba-cat" name="category">@foreach ($categories as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
                <div><label class="f" for="kba-kw">Other words customers use <span class="muted">(optional)</span></label><input type="text" id="kba-kw" name="keywords" maxlength="500" placeholder="e.g. rate, kitna, price, cost"></div>
            </div>
            <div><label class="f" for="kba-q">Question or situation</label><input type="text" id="kba-q" name="question" required maxlength="500" placeholder='e.g. "Is it safe for organic farming?" or "Customer says it is too costly"'></div>
            <div><label class="f" for="kba-a">Answer to give</label><textarea id="kba-a" name="answer" required maxlength="20000" style="min-height:190px" data-kb-count></textarea><div class="hint"><span data-kb-count-for="kba-a">0</span> / 20,000 characters. Your AI team adapts the wording and language to each customer.</div></div>
            <div class="row" style="gap:18px;flex-wrap:wrap">
                <label class="switch"><input type="checkbox" name="always_use" value="1"><i></i> Always give this to the AI</label>
                <label class="switch"><input type="checkbox" name="is_active" value="1" checked><i></i> In use</label>
            </div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save</button></div>
    </form>
</dialog>

{{-- Note or policy --}}
<dialog id="dlg-kb-note" style="width:min(820px, calc(100vw - 32px))">
    <form method="post" action="{{ route('knowledge.note') }}">
        @csrf
        <input type="hidden" name="id">
        <div class="dh"><h2 data-title="Note">Note</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db stack">
            <div class="fields">
                <div><label class="f" for="kbn-t">Title</label><input type="text" id="kbn-t" name="title" required maxlength="200" placeholder="e.g. Return and refund policy"></div>
                <div><label class="f" for="kbn-cat">Type</label><select id="kbn-cat" name="category">@foreach ($categories as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
            </div>
            <div><label class="f" for="kbn-b">Text</label><textarea id="kbn-b" name="body" required maxlength="200000" style="min-height:320px" data-kb-count placeholder="Write or paste the full text. Headings, lists and long documents are fine."></textarea><div class="hint"><span data-kb-count-for="kbn-b">0</span> characters. Long notes are split into passages; only the parts that match a customer's question are used.</div></div>
            <label class="switch"><input type="checkbox" name="always_use" value="1"><i></i> Always give this to the AI (for short, important rules)</label>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save</button></div>
    </form>
</dialog>

{{-- Edit a file or website --}}
{{-- Write a company process (Markdown) --}}
<dialog id="dlg-kb-process" style="width:min(900px, calc(100vw - 32px))">
    <form method="post" action="{{ route('knowledge.note') }}" class="kb-proc">
        @csrf
        <input type="hidden" name="id">
        <input type="hidden" name="category" value="process">
        <input type="hidden" name="always_use" value="1">
        <div class="dh"><h2 data-title="Company process">Company process</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db stack">
            <div><label class="f" for="kbp-t">Process name</label><input type="text" id="kbp-t" name="title" required maxlength="200" placeholder="e.g. How we handle a new order"></div>
            <div class="row kb-md-bar" style="gap:6px;flex-wrap:wrap">
                <div class="seg" role="tablist"><button type="button" class="on" data-md-mode="write">Write</button><button type="button" data-md-mode="preview">Preview</button></div>
                <button type="button" class="btn sm" data-md-template><x-icon name="note" /> Use template</button>
                <label class="btn sm" tabindex="0"><x-icon name="upload" /> Open .md file<input type="file" accept=".md,.markdown,.txt" hidden data-md-open></label>
                <span class="muted small right">Markdown: <code># Heading</code> <code>**bold**</code> <code>- list</code> <code>1. step</code></span>
            </div>
            <textarea id="kbp-b" name="body" required maxlength="200000" style="min-height:360px;font-family:var(--mono, ui-monospace, monospace);font-size:13px" data-kb-count placeholder="# How we handle a new order&#10;&#10;## Steps&#10;1. …"></textarea>
            <div class="kb-md kb-md-preview" hidden data-md-preview></div>
            <div class="hint"><span data-kb-count-for="kbp-b">0</span> characters. Your whole AI team follows this in chats, tasks and meetings.</div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save process</button></div>
    </form>
</dialog>

<dialog id="dlg-kb-source">
    <form method="post" action="">
        @csrf
        <input type="hidden" name="_flags" value="1" data-default="1">
        <div class="dh"><h2 data-title="Edit">Edit</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db stack">
            <div><label class="f" for="kbs-t">Name</label><input type="text" id="kbs-t" name="title" required maxlength="200"></div>
            <div><label class="f" for="kbs-cat">Type</label><select id="kbs-cat" name="category">@foreach ($categories as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
            <div><label class="f" for="kbs-d">What is it? <span class="muted">(helps the AI pick the right file to send)</span></label><textarea id="kbs-d" name="description" maxlength="1000" style="min-height:80px"></textarea></div>
            <div><label class="f" for="kbs-max">Pages to read <span class="muted">(websites)</span></label><select id="kbs-max" name="max_pages"><option value="">Keep</option><option value="10">Up to 10</option><option value="30">Up to 30</option><option value="100">Up to 100</option><option value="300">Up to 300</option></select></div>
            <div class="row" style="gap:18px;flex-wrap:wrap">
                <label class="switch"><input type="checkbox" name="shareable" value="1"><i></i> Customers can receive this file</label>
                <label class="switch"><input type="checkbox" name="always_use" value="1"><i></i> Always give this to the AI</label>
            </div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save</button></div>
    </form>
</dialog>

{{-- CSV import --}}
<dialog id="dlg-kb-import">
    <form method="post" action="{{ route('knowledge.upload') }}" enctype="multipart/form-data">
        @csrf
        <input type="hidden" name="qa_import" value="1" data-default="1">
        <div class="dh"><h2>Import answers from CSV</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db stack">
            <p class="muted">A spreadsheet saved as CSV, with the columns <b>question</b> and <b>answer</b>. Optional columns: <b>category</b> ({{ implode(', ', array_keys($categories)) }}) and <b>keywords</b>.</p>
            <a class="btn sm" style="align-self:flex-start" download="knowledge-template.csv" href="data:text/csv;charset=utf-8,{{ rawurlencode("question,answer,category,keywords\n\"Do you deliver to my city?\",\"Yes, we deliver across India in 3-6 days.\",shipping,\"delivery courier kab tak\"\n") }}"><x-icon name="download" /> Download a template</a>
            <div><label class="f" for="kbi-f">CSV file</label><input type="file" id="kbi-f" name="files[]" accept=".csv" required></div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary"><x-icon name="upload" /> Import</button></div>
    </form>
</dialog>

{{-- Preview what was read --}}
<dialog id="dlg-kb-preview" style="width:min(900px, calc(100vw - 32px))">
    <div class="dh"><h2 id="kbp-title">What Pilot read</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
    <div class="db kb-preview" id="kbp-body"><p class="muted">Loading…</p></div>
</dialog>
@endsection

@push('head')<link rel="stylesheet" href="{{ asset('assets/knowledge.css') }}?v=3">@endpush
@push('scripts')<script src="{{ asset('assets/knowledge.js') }}?v=6" defer></script>@endpush
