@forelse ($messages as $m)
    <div class="b {{ $m->direction === 'in' ? 'me' : 'in' }}"><span class="t">{!! preg_replace('/\*([^*\n]+)\*/', '<b>$1</b>', e($m->body)) !!}</span><div class="m">{{ ($m->sent_at ?? $m->created_at)->format('H:i') }}</div></div>
@empty
    <div class="tiny muted" style="margin:auto;text-align:center;padding:20px">Say hi to start the chat.<br>Your AI team replies in a few seconds.</div>
@endforelse
