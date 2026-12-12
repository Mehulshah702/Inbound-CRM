@extends('layouts.app')
@section('title', \Illuminate\Support\Str::limit($doc->title, 60))
@section('subtitle', ($doc->agent?->name ?? 'Pilot').' · '.$doc->created_at->format('d M Y, H:i').($doc->web ? ' · collected with live web search' : ''))
@section('actions')
    <a class="btn" href="{{ route('dataroom') }}">Back to the data room</a>
@endsection

@section('content')
<div class="grid g-main">
    <article class="card doc">
        @if (! $doc->web && $doc->kind === 'research')<div class="chip amber" style="white-space:normal;border-radius:12px;padding:9px 12px;margin-bottom:14px;display:block"><b>Not verified on the web.</b> Check names, numbers and links before using them.</div>@endif
        {!! $html !!}
        @if ($doc->sources)
            <h3>Sources</h3>
            <ul>@foreach ($doc->sources as $s)<li><a href="{{ $s['url'] }}" target="_blank" rel="noopener noreferrer">{{ $s['title'] }}</a></li>@endforeach</ul>
        @endif
    </article>

    <aside class="stack" style="gap:16px">
        <div class="card stack" style="gap:10px">
            <h2>Use this document</h2>
            <div class="row wrap">
                <a class="btn sm" href="{{ route('dataroom.download', [$doc, 'md']) }}">Download (.md)</a>
                @if ($hasTable)<a class="btn sm" href="{{ route('dataroom.download', [$doc, 'csv']) }}">Download table (.csv)</a>@endif
                <button type="button" class="btn sm" data-copy="{{ $doc->body }}">Copy text</button>
            </div>
            <div class="small muted">Saved copy: {!! $doc->drive_status === 'saved' ? '<b style="color:var(--ok)">saved</b>' : ($doc->drive_status === 'failed' ? '<b style="color:var(--rose)">failed</b>' : 'kept in Pilot only') !!}@if ($doc->drive_ref)<div style="overflow-wrap:anywhere">{{ $doc->drive_ref }}</div>@endif</div>
            <form method="post" action="{{ route('dataroom.resync', $doc) }}">@csrf<button class="btn sm">Save a copy again</button></form>
        </div>

        <form class="card stack" style="gap:10px" method="post" action="{{ route('dataroom.forward', $doc) }}">
            @csrf
            <h2>Give it to another employee</h2>
            <div><label class="f" for="fw-who">Who</label><select id="fw-who" name="agent_id" required>@foreach ($agents->where('type', 'ai') as $a)<option value="{{ $a->id }}">{{ $a->name }} – {{ $a->title }}</option>@endforeach</select></div>
            <div><label class="f" for="fw-what">What should they do with it?</label><textarea id="fw-what" name="instructions" required maxlength="1000" placeholder="e.g. Write a WhatsApp introduction message for each shop in this list"></textarea></div>
            <button class="btn primary">Send to them</button>
        </form>

        @if ($used->count())
            <div class="card"><h2 style="margin-bottom:8px">Work built on this</h2>
                @foreach ($used as $t)<a class="row small" style="padding:8px 0;border-top:1px solid var(--line)" href="{{ $t->document_id ? route('dataroom.show', $t->document_id) : route('tasks') }}"><span class="chip {{ ['done' => 'mint', 'failed' => 'rose'][$t->status] ?? 'amber' }}">{{ ucfirst($t->status) }}</span><span class="grow truncate">{{ $t->agent?->name }}: {{ $t->title }}</span></a>@endforeach
            </div>
        @endif

        <form method="post" action="{{ route('dataroom.destroy', $doc) }}" data-confirm="Remove this document from the data room?">@csrf @method('delete')<button class="btn sm danger">Remove from the data room</button></form>
    </aside>
</div>
@endsection
