@php
    $p = $getRecord();
    $details = "mountAction('details', {}, ".\Illuminate\Support\Js::from(['table' => true, 'recordKey' => (string) $p->getKey()]).')';
@endphp

<div class="ac @if ($p->missing_since) ac-gone @endif">
    <button type="button" class="ac-open" wire:click="{{ $details }}" title="{{ $p->rel_path }}">
        @if ($p->shot_small ?? $p->shot)
            <span class="ac-shot">
                <img src="{{ App\Models\Project::previewUrl($p->shot_small ?? $p->shot) }}" loading="lazy" decoding="async" alt="">
            </span>
        @else
            <span class="ac-shot ac-none">kein Fensterbild</span>
        @endif
        <span class="ac-name">
            <i class="ac-bubble" style="--ac-state:{{ $p->stateColor() }}" title="{{ $p->stateLabel() }}"></i>
            <span>{{ $p->name }}</span>
            <span class="sr-only">Status: {{ $p->stateLabel() }}</span>
        </span>
    </button>

    <div class="ac-body">

    <p class="ac-meta">
        <span>{{ $p->saved_at?->timezone(config('app.display_timezone'))->format('d.m.Y') ?? 'ohne Datum' }}</span>
        <span>{{ $p->tracks ?? '–' }} Spuren</span>
        <span>{{ $p->sizeForHumans() }}</span>
    </p>

    <div class="ac-flags">
        @if (App\Support\LocalSetup::active())
            @foreach (app(App\Support\LiveStatus::class)->occupants($p) as $who)
                <span class="ac-flag {{ $who['stale'] ? '' : ($who['here'] ? 'ac-is-work' : 'ac-is-busy') }}">
                    @if ($who['kind'] === 'reserved')
                        {{ $who['here'] ? 'von dir reserviert' : 'reserviert von '.$who['name'] }}
                    @else
                        {{ $who['here'] ? 'hier offen' : ($who['stale'] ? 'zuletzt offen bei ' : 'offen bei ').$who['name'] }}
                    @endif
                </span>
            @endforeach
        @elseif ($p->working_user_id)
            <span class="ac-flag ac-is-work">
                {{ $p->working_source === 'agent' ? 'offen bei' : 'reserviert von' }} {{ $p->workingUser?->name }}
            </span>
        @endif
        @if ($p->missing_since)
            <span class="ac-flag ac-is-warn">verschwunden seit {{ $p->missing_since->timezone(config('app.display_timezone'))->format('d.m.Y') }}</span>
        @endif
        @if ($p->incomplete)<span class="ac-flag ac-is-warn">unvollständig</span>@endif
        @if ($p->family)<span class="ac-flag ac-is-fam">hat Verwandte</span>@endif
        @if ($p->bounce)<span class="ac-flag">Bounce</span>@endif
        @if ($p->note)<span class="ac-flag" title="{{ $p->note }}">Notiz</span>@endif
        @if ($p->unread_count ?? 0)
            <span class="ac-flag ac-is-new">{{ $p->unread_count === 1 ? '1 neuer Kommentar' : $p->unread_count.' neue Kommentare' }}</span>
        @elseif ($p->comments_count ?? 0)
            <span class="ac-flag">{{ $p->comments_count }} {{ $p->comments_count === 1 ? 'Kommentar' : 'Kommentare' }}</span>
        @endif
    </div>
    </div>
</div>
