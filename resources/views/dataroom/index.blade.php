@extends('layouts.app')
@section('title', 'Data room')
@section('subtitle', 'Everything your team has collected or written, in one place')
@section('actions')
    <form method="post" action="{{ route('datacenter.lock') }}" style="margin:0">@csrf<button class="btn" title="Open for {{ \App\Pilot\DataCenter::minutesLeft(request()) }} more minutes"><svg class="i" viewBox="0 0 24 24"><rect x="5" y="10.500" width="14" height="10" rx="2.500"/><path d="M8 10.500V7.500a4 4 0 0 1 8 0v3"/></svg> Lock now</button></form>
    <button class="btn primary task-btn" data-open="dlg-task" title="Assign a task"><x-icon name="plus" /> Task</button>
@endsection

@php $kinds = ['research' => 'Research', 'writing' => 'Writing', 'analysis' => 'Analysis', 'notes' => 'Notes', 'result' => 'Other results']; @endphp

@push('head')
<style>
.dr2 { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 16px; align-items: start; }
.dr2-side { padding: 12px 10px; display: flex; flex-direction: column; gap: 1px; position: sticky; top: 12px; }
.dr2-h { font-size: 11.5px; font-weight: 600; color: var(--muted); padding: 4px 10px 6px; }
.dr2-f { display: flex; align-items: center; gap: 10px; padding: 7px 10px; border-radius: 9px; color: var(--ink); text-decoration: none; font-size: 13.5px; }
.dr2-f:hover { background: var(--glass); } .dr2-f.on { background: rgb(var(--acc) / .1); color: var(--mint); font-weight: 600; }
.dr2-f svg { width: 16px; height: 16px; color: var(--muted); flex: none; } .dr2-f.on svg { color: var(--mint); }
.dr2-f small { color: var(--muted); font-size: 12px; }
.orb.xs { width: 20px; height: 20px; font-size: 10px; }
.dr2-sync { margin-top: 14px; padding: 12px 10px 4px; border-top: 1px solid var(--line); display: flex; flex-direction: column; gap: 3px; }
.dr2-sync .dr2-h { padding: 0 0 4px; }
#dr-folder-path { word-break: break-all; }
.dr2-main { display: flex; flex-direction: column; gap: 14px; min-width: 0; }
.dr2-bar { display: flex; align-items: center; gap: 12px; padding: 8px 10px; }
.dr2-search { flex: 1; display: flex; align-items: center; gap: 8px; height: 36px; padding: 0 12px; border-radius: 9px; background: var(--glass); }
.dr2-search svg { width: 16px; height: 16px; color: var(--muted); } .dr2-search input { flex: 1; border: 0 !important; background: transparent !important; box-shadow: none !important; padding: 0 !important; outline: 0; font: inherit; color: var(--ink); }
.dr2-bar .seg a { display: inline-grid; place-items: center; padding: 5px 8px; } .dr2-bar .seg svg { width: 15px; height: 15px; }
.dr2-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 14px; }
.dr2-doc { display: flex; flex-direction: column; gap: 8px; padding: 14px; text-decoration: none; color: var(--ink); transition: transform .15s, box-shadow .15s; }
.dr2-doc:hover { transform: translateY(-1px); box-shadow: 0 6px 18px -6px rgb(15 23 42 / .15); }
.dr2-ico { width: 34px; height: 34px; border-radius: 9px; display: grid; place-items: center; background: rgb(var(--acc) / .1); color: var(--mint); flex: none; }
.dr2-ico.sm { width: 28px; height: 28px; } .dr2-ico svg { width: 16px; height: 16px; }
.dr2-ico.k-analysis { background: rgb(155 107 242 / .12); color: #8a5ae6; } .dr2-ico.k-research { background: rgb(31 181 196 / .12); color: #179fad; }
.dr2-ico.k-writing { background: rgb(242 162 58 / .14); color: #c97c14; } .dr2-ico.k-notes { background: rgb(122 139 153 / .14); color: #5f7080; }
.dr2-title { font-size: 14px; line-height: 1.35; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.dr2-snip { margin: 0; font-size: 12.5px; color: var(--muted); line-height: 1.45; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; flex: 1; }
.dr2-meta { display: flex; align-items: center; gap: 6px; font-size: 12px; color: var(--muted); padding-top: 8px; border-top: 1px solid var(--line); }
.dr2-saved { display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: var(--line-2, #c9ced6); }
.dr2-saved.saved { background: var(--ok, #2fa84f); } .dr2-saved.failed { background: var(--rose); }
.dr2-empty { text-align: center; padding: 44px 20px; display: flex; flex-direction: column; align-items: center; gap: 8px; }
.dr2-empty svg { width: 30px; height: 30px; color: var(--mint); } .dr2-empty p { color: var(--muted); max-width: 440px; margin: 0 0 6px; }
.dr2-pages:empty { display: none; }
@media (max-width: 900px) { .dr2 { grid-template-columns: 1fr; } .dr2-side { position: static; } }
.dr-folder { display: flex; gap: 14px; align-items: flex-start; flex-wrap: wrap; }
.dr-folder-ico { width: 40px; height: 40px; border-radius: 10px; display: grid; place-items: center; background: rgb(var(--acc, 52 199 89) / .14); color: var(--mint); flex: none; }
.dr-folder-main { flex: 1; min-width: 260px; display: flex; flex-direction: column; gap: 3px; }
.dr-folder-acts { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
</style>
@endpush

@section('content')
@php
    $total = $counts->sum();
    $view = request('view') === 'list' ? 'list' : 'grid';
    $base = array_filter(['q' => $q ?: null, 'view' => $view === 'list' ? 'list' : null]);
    $kindIco = ['research' => 'search', 'writing' => 'edit', 'analysis' => 'chart', 'notes' => 'list', 'result' => 'file'];
@endphp
<div class="dr2">
    <aside class="dr2-side card">
        <div class="dr2-h">Folders</div>
        <a class="dr2-f {{ ! request('kind') && ! request('by') ? 'on' : '' }}" href="{{ route('dataroom', $base) }}"><x-icon name="folder" /><span class="grow">All documents</span><small>{{ $total }}</small></a>
        @foreach ($kinds as $k => $v)
            <a class="dr2-f {{ request('kind') === $k ? 'on' : '' }}" href="{{ route('dataroom', $base + ['kind' => $k]) }}"><x-icon :name="$kindIco[$k] ?? 'file'" /><span class="grow">{{ $v }}</span><small>{{ $counts[$k] ?? 0 }}</small></a>
        @endforeach
        <div class="dr2-h" style="margin-top:14px">Made by</div>
        @foreach ($agents->filter(fn ($a) => \App\Models\Document::where('agent_id', $a->id)->exists()) as $a)
            <a class="dr2-f {{ (string) request('by') === (string) $a->id ? 'on' : '' }}" href="{{ route('dataroom', $base + ['by' => $a->id]) }}"><span class="orb xs" style="--c:{{ $a->color ?? '#8a9d92' }}">{{ mb_substr($a->name, 0, 1) }}</span><span class="grow">{{ $a->name }}</span></a>
        @endforeach
        <div class="dr2-sync" id="dr-folder" data-choose="{{ route('dataroom.folder.choose') }}" data-save="{{ route('dataroom.folder.save') }}" data-copy="{{ route('dataroom.folder.copy') }}" data-open-url="{{ route('dataroom.folder.open') }}">
            <div class="dr2-h">Copy on this Mac</div>
            <div class="small" id="dr-folder-path" title="{{ $folder }}">{{ $folder ? basename($folder) : 'Off — documents stay in Pilot' }}</div>
            <div class="tiny muted">Google Drive: {{ $google ? 'connected' : 'not connected' }}</div>
            @if (auth()->user()->is_director || auth()->user()->can_do('settings'))
                <div class="row" style="gap:4px;flex-wrap:wrap;margin-top:6px">
                    <button type="button" class="btn sm" data-folder="choose">{{ $folder ? 'Change' : 'Choose folder' }}</button>
                    <button type="button" class="btn sm" data-folder="open" @if (! $folder) hidden @endif>Open</button>
                    <button type="button" class="btn sm" data-folder="copy" @if (! $folder) hidden @endif title="Copy every document to the folder now">Copy all</button>
                    <button type="button" class="btn sm ghost" data-folder="type" title="Type a folder path">Path…</button>
                    <button type="button" class="btn sm ghost" data-folder="stop" @if (! $folder) hidden @endif>Stop</button>
                </div>
            @endif
        </div>
    </aside>

    <section class="dr2-main">
        <form method="get" class="dr2-bar card">
            @foreach (['kind', 'by'] as $k)@if (request($k))<input type="hidden" name="{{ $k }}" value="{{ request($k) }}">@endif @endforeach
            @if ($view === 'list')<input type="hidden" name="view" value="list">@endif
            <label class="dr2-search"><x-icon name="search" /><input type="search" name="q" value="{{ $q }}" placeholder="Search titles and contents" aria-label="Search the data room"></label>
            <span class="tiny muted">{{ $docs->total() }} {{ $docs->total() === 1 ? 'document' : 'documents' }}</span>
            <div class="seg sm" role="group" aria-label="View">
                <a class="{{ $view === 'grid' ? 'on' : '' }}" href="{{ route('dataroom', array_diff_key(request()->query(), ['view' => 1])) }}" title="Cards"><x-icon name="grid" /></a>
                <a class="{{ $view === 'list' ? 'on' : '' }}" href="{{ route('dataroom', ['view' => 'list'] + request()->query()) }}" title="List"><x-icon name="list" /></a>
            </div>
        </form>

        @if ($docs->count())
            @if ($view === 'grid')
                <div class="dr2-grid">
                    @foreach ($docs as $d)
                        <a class="dr2-doc card" href="{{ route('dataroom.show', $d) }}">
                            <div class="row between"><span class="dr2-ico k-{{ $d->kind }}"><x-icon :name="$kindIco[$d->kind] ?? 'file'" /></span>
                                <span class="row" style="gap:4px">@if ($d->web)<span class="chip mint" title="Collected with live web search">Web</span>@endif<span class="dr2-saved {{ $d->drive_status ?: 'none' }}" title="{{ $d->drive_status === 'saved' ? 'Copy saved' : ($d->drive_status === 'failed' ? 'Copy failed' : 'In Pilot only') }}"></span></span></div>
                            <b class="dr2-title">{{ $d->title }}</b>
                            <p class="dr2-snip">{{ \Illuminate\Support\Str::limit(trim(preg_replace('/[#*|>_\-]+/', ' ', $d->body)), 150) }}</p>
                            <div class="dr2-meta"><span class="orb xs" style="--c:{{ $d->agent?->color ?? '#8a9d92' }}">{{ mb_substr($d->agent?->name ?? '?', 0, 1) }}</span>{{ $d->agent?->name ?? 'Pilot' }} · {{ $kinds[$d->kind] ?? ucfirst($d->kind) }}<span class="grow"></span>{{ $d->created_at->diffForHumans(null, true) }}</div>
                        </a>
                    @endforeach
                </div>
            @else
                <div class="card pad0"><table class="table dr2-table">
                    <thead><tr><th>Document</th><th>Made by</th><th>Kind</th><th>Copy</th><th>When</th></tr></thead>
                    <tbody>
                    @foreach ($docs as $d)
                        <tr onclick="location.href='{{ route('dataroom.show', $d) }}'" style="cursor:pointer">
                            <td><span class="row" style="gap:10px"><span class="dr2-ico sm k-{{ $d->kind }}"><x-icon :name="$kindIco[$d->kind] ?? 'file'" /></span><span style="min-width:0"><b>{{ $d->title }}</b><div class="tiny muted truncate" style="max-width:480px">{{ \Illuminate\Support\Str::limit(trim(preg_replace('/[#*|>_\-]+/', ' ', $d->body)), 100) }}</div></span></span></td>
                            <td><span class="row" style="gap:6px"><span class="orb xs" style="--c:{{ $d->agent?->color ?? '#8a9d92' }}">{{ mb_substr($d->agent?->name ?? '?', 0, 1) }}</span>{{ $d->agent?->name ?? 'Pilot' }}</span></td>
                            <td class="small">{{ $kinds[$d->kind] ?? ucfirst($d->kind) }}</td>
                            <td><span class="dr2-saved {{ $d->drive_status ?: 'none' }}"></span> <span class="tiny muted">{{ $d->drive_status === 'saved' ? 'Saved' : ($d->drive_status === 'failed' ? 'Failed' : 'Pilot only') }}</span></td>
                            <td class="small muted" style="white-space:nowrap">{{ $d->created_at->format('d M, H:i') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
            <div class="dr2-pages">{{ $docs->links('pagination::simple-default') }}</div>
        @else
            <div class="card dr2-empty"><x-icon name="folder" /><b>{{ $q || request('by') || request('kind') ? 'Nothing matches' : 'No documents yet' }}</b>
                <p>{{ $q || request('by') || request('kind') ? 'Try another word or folder.' : 'Give an AI employee a task, for example "Collect 10 agri retail stores in Vadodara with phone numbers". The result is saved here.' }}</p>
                <button class="btn primary task-btn" data-open="dlg-task"><x-icon name="plus" /> Give a task</button></div>
        @endif
    </section>
</div>
@include('office._taskdialog', ['agents' => \App\Models\Agent::orderBy('id')->get()])
@endsection

@push('scripts')
<script>
(function () {
  const box = document.getElementById('dr-folder'); if (!box) return;
  const show = (folder) => {
    document.getElementById('dr-folder-path').textContent = folder ? folder.split('/').filter(Boolean).pop() : 'Off — documents stay in Pilot';
    box.querySelectorAll('[data-folder=open],[data-folder=copy],[data-folder=stop]').forEach((b) => { b.hidden = !folder; });
    const c = box.querySelector('[data-folder=choose]'); if (c) c.textContent = folder ? 'Change' : 'Choose folder';
  };
  const call = async (url, body, btn, busy) => {
    const label = btn.textContent; btn.disabled = true; if (busy) btn.textContent = busy;
    try {
      const res = await pilot.post(url, body || {});
      const d = await res.json().catch(() => ({}));
      if (!res.ok || d.error) { pilot.toast(d.error || d.message || 'That did not work.', true); return null; }
      return d;
    } finally { btn.disabled = false; btn.textContent = label; }
  };
  box.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-folder]'); if (!b) return;
    const act = b.dataset.folder;
    if (act === 'choose') {
      pilot.toast('A folder window opened on this Mac. It may be behind this window.');
      const d = await call(box.dataset.choose, {}, b, 'Waiting for your choice…');
      if (d && !d.cancelled) { show(d.folder); pilot.toast(d.message); }
    } else if (act === 'type') {
      const path = prompt('Full folder path (e.g. /Users/you/Pilot Data Room). Leave empty to stop copying.', document.getElementById('dr-folder-path').title || '');
      if (path === null) return;
      const d = await call(box.dataset.save, { folder: path }, b); if (d) { show(d.folder); pilot.toast(d.message); }
    } else if (act === 'stop') {
      if (!confirm('Stop saving copies to this folder? Files already there stay.')) return;
      const d = await call(box.dataset.save, { folder: '' }, b); if (d) { show(''); pilot.toast(d.message); }
    } else if (act === 'copy') {
      const d = await call(box.dataset.copy, {}, b, 'Copying…'); if (d) { pilot.toast(d.message, !!d.failed); setTimeout(() => location.reload(), 1200); }
    } else if (act === 'open') {
      await call(box.dataset.openUrl, {}, b);
    }
  });
})();
</script>
@endpush
