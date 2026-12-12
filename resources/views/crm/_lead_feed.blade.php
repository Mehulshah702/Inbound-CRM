{{-- Timeline items for the lead card (also sent on their own for live updates). Needs \$feed and \$day. --}}
@foreach ($feed as $f)
                @php $d = $f['at']->isToday() ? 'Today' : ($f['at']->isYesterday() ? 'Yesterday' : $f['at']->format('d M Y')); @endphp
                @if ($d !== $day)<div class="lc-day" data-day><span>{{ $d }}</span></div>@php $day = $d; @endphp @endif
                @if ($f['kind'] === 'msg')
                    <div data-key="{{ $f['key'] ?? '' }}" class="lc-item msg {{ $f['dir'] }} {{ $f['ai'] ? 'ai' : '' }}" data-k="msg">
                        <div class="lc-mact" aria-label="Message actions"><button type="button" data-msg-copy title="Copy text" aria-label="Copy text"><x-icon name="copy" /></button><button type="button" data-msg-note title="Save as a note" aria-label="Save as a note"><x-icon name="note" /></button></div>
                        <div class="lc-bub {{ in_array($f['type'], ['image', 'sticker', 'video'], true) && $f['file'] ? 'media' : '' }}"><div class="lc-who">{{ $f['who'] }}</div>
                            @if ($f['type'] !== 'text')
                                @if (! $f['file'] && $f['type'] !== 'location' && $f['type'] !== 'contact')
                                    <div class="lc-file missing"><x-icon name="file" /><span>{{ $f['label'] }} <small>not saved on this computer</small></span></div>
                                @elseif (in_array($f['type'], ['image', 'sticker'], true))
                                    <a href="{{ $f['file'] }}" class="lc-img {{ $f['type'] }}" data-zoom target="_blank" rel="noopener"><img src="{{ $f['file'] }}" alt="{{ $f['label'] }}" loading="lazy"></a>
                                @elseif ($f['type'] === 'video')
                                    <video class="lc-vid" src="{{ $f['file'] }}" controls preload="metadata"></video>
                                @elseif ($f['type'] === 'audio')
                                    <div class="lc-aud">@if ($f['ptt'])<x-icon name="mic" />@endif<audio src="{{ $f['file'] }}" controls preload="none"></audio></div>
                                @elseif ($f['type'] === 'location' && $f['loc'])
                                    <a class="lc-file" href="https://maps.google.com/?q={{ $f['loc']['lat'] ?? '' }},{{ $f['loc']['lng'] ?? ($f['loc']['lon'] ?? '') }}" target="_blank" rel="noopener"><x-icon name="pin" /><span>{{ $f['loc']['name'] ?? 'Location' }}<small>Open in Maps</small></span></a>
                                @elseif ($f['file'])
                                    <a class="lc-file" href="{{ $f['file'] }}" target="_blank" rel="noopener"><span class="lc-ext">{{ strtoupper(pathinfo((string) $f['fname'], PATHINFO_EXTENSION) ?: 'FILE') }}</span><span>{{ $f['fname'] ?: 'Document' }}<small>{{ $f['size'] ? ($f['size'] > 1048576 ? round($f['size'] / 1048576, 1).' MB' : max(1, round($f['size'] / 1024)).' KB') : 'Open' }}</small></span><x-icon name="download" /></a>
                                @else
                                    <div class="lc-txt">{{ $f['label'] }}</div>
                                @endif
                            @endif
                            @if (trim($f['text']) !== '')<div class="lc-txt">{{ $f['text'] }}</div>@endif
                            <div class="lc-at">{{ $f['at']->format('H:i') }}@if ($f['dir'] === 'out') <span class="lc-tick {{ in_array($f['status'], ['read', 'played'], true) ? 'read' : '' }}">{{ $f['status'] === 'failed' ? '' : (in_array($f['status'], ['read', 'played', 'delivered'], true) ? '✓✓' : ($f['status'] === 'pending' ? '…' : '✓')) }}</span>@endif @if ($f['status'] === 'failed')<span class="bad">not sent</span>@endif</div></div>
                    </div>
                @elseif ($f['kind'] === 'note')
                    <div data-key="{{ $f['key'] ?? '' }}" class="lc-item note" data-k="note"><div class="lc-card n"><div class="lc-who"><x-icon name="note" /> Note · {{ $f['who'] }} <span class="muted">{{ $f['at']->format('H:i') }}</span></div><div class="lc-txt">{{ $f['text'] }}</div></div></div>
                @elseif ($f['kind'] === 'task')
                    <div data-key="{{ $f['key'] ?? '' }}" class="lc-item note" data-k="note"><div class="lc-card t {{ $f['type'] === 'task_done' ? 'done' : '' }}"><div class="lc-who"><x-icon name="{{ $f['type'] === 'task_done' ? 'check' : 'clock' }}" /> Task · {{ $f['who'] }} <span class="muted">{{ $f['at']->format('H:i') }}</span></div><div class="lc-txt">{{ $f['text'] }}</div></div></div>
                @elseif ($f['kind'] === 'money')
                    <div data-key="{{ $f['key'] ?? '' }}" class="lc-item money" data-k="money"><span class="lc-ev m {{ ! empty($f['good']) ? 'good' : '' }}"><x-icon name="{{ $f['icon'] }}" />{{ $f['text'] }} <b>{{ $f['amount'] }}</b> <span class="muted">· {{ $f['at']->format('H:i') }}</span></span></div>
                @else
                    <div data-key="{{ $f['key'] ?? '' }}" class="lc-item event" data-k="event"><span class="lc-ev"><x-icon name="{{ $f['icon'] ?? 'clock' }}" />{{ $f['text'] }} <span class="muted">· {{ $f['who'] }}, {{ $f['at']->format('H:i') }}</span></span></div>
                @endif
            @endforeach
