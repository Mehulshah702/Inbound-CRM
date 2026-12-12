<a href="{{ route($item[0]) }}" title="{{ $item[1] }}" data-nav="{{ $item[1] }}" class="{{ $on ? 'on' : '' }}">
    <x-icon :name="$item[2]" /> <span class="lbl">{{ $item[1] }}</span>
    @isset($item[3])<span class="badge {{ in_array($item[3], ['approvals', 'questions']) ? 'warn' : '' }}" data-badge="{{ $item[3] }}" @if (! $counts[$item[3]]) hidden @endif>{{ $counts[$item[3]] > 99 ? '99+' : $counts[$item[3]] }}</span>@endisset
</a>
