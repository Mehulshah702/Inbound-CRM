@forelse ($feed as $a)
    <div class="it">
        @if ($a->agent)
            <div class="orb sm" style="--c:{{ $a->agent->color }}">{{ mb_substr($a->agent->name, 0, 1) }}</div>
        @else
            <div class="orb sm" style="--c:#8a9d92">•</div>
        @endif
        <div class="grow">
            <p>@if ($a->agent)<b>{{ $a->agent->name }}</b> @endif{{ $a->agent ? lcfirst($a->text) : $a->text }}</p>
            <div class="tiny muted">{{ $a->created_at?->diffForHumans() }}</div>
        </div>
    </div>
@empty
    <div class="empty"><b>Quiet so far</b>Activity appears here as soon as a customer messages your WhatsApp number.</div>
@endforelse
