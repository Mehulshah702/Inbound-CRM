@php $day = null; @endphp
@forelse ($messages as $m)
    @php $d = ($m->sent_at ?? $m->created_at)->format('d M Y'); @endphp
    @if ($d !== $day)
        <div class="tiny muted" style="align-self:center;padding:6px 12px;border-radius:999px;background:var(--glass-2);margin:6px 0">{{ $d === now()->format('d M Y') ? 'Today' : $d }}</div>
        @php $day = $d; @endphp
    @endif
    @if ($m->direction === 'in')
        <div class="b in"><span class="t">{!! preg_replace('/\*([^*\n]+)\*/', '<b>$1</b>', e($m->body)) !!}</span><div class="m">{{ ($m->sent_at ?? $m->created_at)->format('H:i') }}</div></div>
    @else
        <div class="b out {{ $m->sender !== 'ai' ? 'human' : '' }} {{ $m->status === 'failed' ? 'failed' : '' }} {{ $m->status === 'pending' ? 'pending' : '' }}">
            <div class="who">{{ $m->sender === 'ai' ? ($m->agent?->name ?? 'AI').' · AI' : ($m->sender === 'phone' ? 'You · from phone' : 'You') }}</div><span class="t">{!! preg_replace('/\*([^*\n]+)\*/', '<b>$1</b>', e($m->body)) !!}</span>
            <div class="m">@if ($m->status === 'failed')<span style="color:var(--rose)">Not sent: {{ $m->error }}</span>@elseif ($m->status === 'pending')<span>typing…</span>@else<span>{{ ($m->sent_at ?? $m->created_at)->format('H:i') }}</span><span>{{ in_array($m->status, ['read', 'played']) ? '✓✓ read' : ($m->status === 'delivered' ? '✓✓' : '✓') }}</span>@endif</div>
        </div>
    @endif
@empty
    <div class="empty" style="margin:auto"><b>No messages yet</b></div>
@endforelse
