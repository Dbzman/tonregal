@php
    $activities = $getRecord()->activities()->with('user')->limit(50)->get();
@endphp

<div class="ac">
    <p style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;opacity:.6;margin-bottom:.5rem">
        Verlauf
    </p>

    @if ($activities->isEmpty())
        <p style="font-size:.875rem;color:var(--ac-dim)">Noch nichts passiert.</p>
    @else
        <ol style="list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:.6rem">
            @foreach ($activities as $activity)
                <li style="display:flex;gap:.6rem;align-items:baseline">
                    <span style="font:11px ui-monospace,monospace;color:var(--ac-faint);white-space:nowrap;min-width:9ch">
                        {{ $activity->created_at->format('d.m. H:i') }}
                    </span>
                    <span style="font-size:.875rem">
                        <strong>{{ $activity->actor() }}</strong>
                        {{ $activity->sentence() }}@if ($activity->isUncertain())<span class="ac-flag" style="margin-left:.4rem">laut Syncthing</span>@endif
                        @if ($activity->kind === 'comment' || ($activity->kind === 'note' && $activity->body))
                            <span style="display:block;color:var(--ac-dim);white-space:pre-line;margin-top:.15rem">{{ $activity->body }}</span>
                        @endif
                    </span>
                </li>
            @endforeach
        </ol>
    @endif
</div>
