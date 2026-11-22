@php $p = $getRecord(); @endphp
@if ($p->bounce)
    <div>
        <p style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;opacity:.6">Bounce</p>
        <audio controls preload="none" style="width:100%;margin-top:6px"
               src="{{ route('bounce', $p) }}"></audio>
        <p style="font-size:11px;opacity:.6;margin-top:4px">{{ $p->bounce }}</p>
    </div>
@endif
