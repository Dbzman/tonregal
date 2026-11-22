@php
    $p = $getRecord();
    $labels = ['skizze' => 'Skizze', 'schnipsel' => 'Schnipsel', 'angefangen' => 'angefangen', 'ausgebaut' => 'ausgebaut'];
    $gb = fn (float|int $b): string => $b >= 1_000_000_000
        ? number_format($b / 1_000_000_000, 1, ',', '.').' GB'
        : number_format($b / 1_000_000, 0, ',', '.').' MB';
@endphp

<div class="ac @if ($p->missing_since) ac-gone @endif">
    @if ($p->shot_small ?? $p->shot)
        <span class="ac-shot">
            <img src="{{ asset('storage/'.($p->shot_small ?? $p->shot)) }}" loading="lazy" decoding="async"
                 alt="Arrangierfenster von {{ $p->name }}">
        </span>
    @else
        <span class="ac-shot ac-none">kein Fensterbild</span>
    @endif

    <div class="ac-hd">
        <h3>{{ $p->name }}</h3>
        <span class="ac-cat ac-cat-{{ $p->category }}">{{ $labels[$p->category] ?? $p->category }}</span>
    </div>

    <p class="ac-path">{{ $p->rel_path }}</p>

    <p class="ac-meta">
        <span>{{ $p->saved_at?->format('d.m.Y') ?? 'ohne Datum' }}</span>
        <span>{{ $p->tracks ?? '–' }}<i> Spuren</i></span>
        <span>{{ $p->audio_count }}<i> Takes</i></span>
        <span>{{ $p->bpm ? rtrim(rtrim(number_format($p->bpm, 1, ',', ''), '0'), ',') : '–' }}<i> bpm</i></span>
        <span>{{ $p->song_key ?? '–' }}</span>
        <span>{{ $p->sizeForHumans() }}</span>
    </p>

    <div class="ac-flags">
        @if ($p->working_user_id)
            <span class="ac-flag ac-is-work">
                @if ($p->working_source === 'agent')
                    bei {{ $p->workingUser?->name }} in Logic offen
                @else
                    {{ $p->workingUser?->name }} ist dran
                @endif
                {{ $p->working_since ? '· seit '.$p->working_since->diffForHumans(short: true) : '' }}
            </span>
        @endif
        @if ($p->started_at && $p->saved_at && $p->started_at->year !== $p->saved_at->year)
            <span class="ac-flag">angefangen {{ $p->started_at->year }}</span>
        @endif
        @if ($p->missing_since)
            <span class="ac-flag ac-is-warn">verschwunden seit {{ $p->missing_since->format('d.m.Y') }}</span>
        @endif
        @if ($p->incomplete)<span class="ac-flag ac-is-warn">unvollständig</span>@endif
        @if ($p->family)<span class="ac-flag ac-is-fam">verwandt · {{ $gb($p->family_bytes ?? 0) }}</span>@endif
        @if ($p->bounce)<span class="ac-flag">Bounce da</span>@endif
        @if ($p->alternatives > 1)<span class="ac-flag">{{ $p->alternatives }} Alternatives</span>@endif
        @if ($p->unused_count)<span class="ac-flag">{{ $p->unused_count }} unbenutzt</span>@endif
        @if ($p->note)<span class="ac-flag ac-is-fam">Notiz</span>@endif
        @if ($p->comments_count ?? 0)
            <span class="ac-flag ac-is-fam">{{ $p->comments_count }} {{ $p->comments_count === 1 ? 'Kommentar' : 'Kommentare' }}</span>
        @endif
    </div>
</div>
