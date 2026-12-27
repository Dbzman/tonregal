@php
    use App\Models\Project;

    $tz = config('app.display_timezone');
    $keys = array_keys(Project::STATES);
@endphp

<x-filament-panels::page>
    <div
        class="ac ac-clean"
        x-data="{
            keys: @js($keys),
            busy: false,
            async run(method, ...args) {
                if (this.busy) return;
                this.busy = true;
                try { await $wire.call(method, ...args) } finally { this.busy = false }
            },
            press(event) {
                if (event.repeat || event.metaKey || event.ctrlKey || event.altKey) return;
                if (event.target.closest('input, textarea, select, audio, [contenteditable]')) return;

                const stage = this.$root.querySelector('[data-stage]');
                const id = stage ? Number(stage.dataset.stage) : null;
                const single = $wire.mode === 'einzeln';
                const state = this.keys[Number(event.key) - 1];
                const key = event.key.toLowerCase();

                if (key === 'z' || key === 'arrowleft') {
                    this.run('undo');
                } else if (key === 'arrowright' && id) {
                    this.run(single ? 'skip' : 'nextGroup', id);
                } else if (single && id && state) {
                    this.run('decide', id, state);
                } else if (single && key === ' ' && this.$root.querySelector('audio')) {
                    const audio = this.$root.querySelector('audio');
                    audio.paused ? audio.play() : audio.pause();
                } else {
                    return;
                }

                event.preventDefault();
            },
        }"
        x-on:keydown.window="press($event)"
    >
        <div class="ac-clean-bar">
            <a href="{{ \App\Filament\Resources\Projects\ProjectResource::getUrl() }}" class="ac-back">← Archiv</a>
            <div class="ac-switch" role="group" aria-label="Ansicht">
                <button type="button" wire:click="switchMode('einzeln')" aria-pressed="{{ $mode === 'einzeln' ? 'true' : 'false' }}">Durchgehen</button>
                <button type="button" wire:click="switchMode('gruppen')" aria-pressed="{{ $mode === 'gruppen' ? 'true' : 'false' }}">Verwandte vergleichen</button>
            </div>
            <span class="ac-left" aria-live="polite">
                {{ $mode === 'einzeln' ? 'noch '.$left.' offen' : 'noch '.$groupsLeft.' '.($groupsLeft === 1 ? 'Gruppe' : 'Gruppen').' mit offenen' }}
            </span>
            <button type="button" class="ac-key-btn" x-on:click="run('undo')" @disabled($history === [])><kbd>Z</kbd> Zurück</button>
        </div>

        @if ($mode === 'einzeln')
            @if ($project)
                <section class="ac-panel ac-single" data-stage="{{ $project->id }}" wire:key="projekt-{{ $project->id }}">
                    @if ($project->shot)
                        <img class="ac-big" src="{{ asset('storage/'.$project->shot) }}" alt="Arrangierfenster von {{ $project->name }}">
                    @else
                        <div class="ac-big ac-none">kein Fensterbild</div>
                    @endif

                    <div class="ac-single-body">
                        <div class="ac-single-main">
                            <h2>{{ $project->name }}</h2>
                            <p class="ac-where">{{ $project->rel_path }}</p>
                            <p class="ac-meta">
                                <span>{{ $project->saved_at?->timezone($tz)->format('d.m.Y') ?? 'ohne Datum' }}</span>
                                <span>{{ $project->tracks ?? '–' }} Spuren</span>
                                <span>{{ $project->audio_count }} Takes</span>
                                @if ($project->bpm)<span>{{ round($project->bpm) }} bpm</span>@endif
                                @if ($project->song_key)<span>{{ $project->song_key }}</span>@endif
                                <span>{{ $project->sizeForHumans() }}</span>
                            </p>

                            @if ($project->bounce)
                                <audio controls preload="none" src="{{ route('bounce', $project) }}"></audio>
                            @endif

                            @if ($relatives->isNotEmpty())
                                <p class="ac-relatives">
                                    Verwandt:
                                    @foreach ($relatives as $relative)
                                        <span><i class="ac-bubble" style="--ac-state:{{ $relative->stateColor() }}" title="{{ $relative->stateLabel() }}"></i> {{ $relative->name }}</span>
                                    @endforeach
                                    <button type="button" class="ac-link" x-on:click="run('compare', {{ $project->id }})">Vergleichen</button>
                                </p>
                            @endif
                        </div>
                        <label class="ac-single-note">
                            <span class="ac-label">Notiz</span>
                            <textarea wire:model.live.debounce.600ms="note" rows="3" placeholder="Was ist das, was fehlt?"></textarea>
                        </label>
                    </div>

                    <div class="ac-decide">
                        @foreach (Project::STATES as $key => $label)
                            <button type="button" class="ac-key-btn" style="--ac-state:{{ Project::STATE_COLORS[$key] }}"
                                    x-on:click="run('decide', {{ $project->id }}, '{{ $key }}')">
                                <kbd>{{ $loop->iteration }}</kbd><i class="ac-bubble"></i>{{ $label }}
                            </button>
                        @endforeach
                        <button type="button" class="ac-key-btn ac-push" x-on:click="run('skip', {{ $project->id }})"><kbd>→</kbd> Überspringen</button>
                        <a class="ac-key-btn" href="{{ $project->openUrl() }}">In Logic öffnen</a>
                    </div>
                </section>

                @if ($upcoming?->shot)
                    <link rel="prefetch" as="image" href="{{ asset('storage/'.$upcoming->shot) }}">
                @endif
            @else
                <section class="ac-panel ac-done">
                    @if ($left > 0)
                        <h2>Einmal durch</h2>
                        <p>{{ $left }} {{ $left === 1 ? 'Projekt ist' : 'Projekte sind' }} noch offen, weil du sie übersprungen hast.</p>
                        <button type="button" class="ac-key-btn" x-on:click="run('restart')">Nochmal durchgehen</button>
                    @else
                        <h2>Alles entschieden</h2>
                        <p>Kein Projekt ist mehr offen.</p>
                    @endif
                </section>
            @endif
        @elseif ($group->isNotEmpty())
            @php
                $newest = $group->max('saved_at');
                $most = $group->max('tracks');
            @endphp
            <section data-stage="{{ $this->groupMemberId }}" wire:key="gruppe-{{ $this->groupMemberId }}">
                <div class="ac-group">
                    @foreach ($group as $member)
                        <article class="ac-panel" wire:key="mitglied-{{ $member->id }}">
                            @if ($member->shot)
                                <img class="ac-big" src="{{ asset('storage/'.$member->shot) }}" alt="Arrangierfenster von {{ $member->name }}">
                            @else
                                <div class="ac-big ac-none">kein Fensterbild</div>
                            @endif
                            <div class="ac-member">
                                <h3><i class="ac-bubble" style="--ac-state:{{ $member->stateColor() }}" title="{{ $member->stateLabel() }}"></i>{{ $member->name }}</h3>
                                <p class="ac-where">{{ $member->rel_path }}</p>
                                <dl>
                                    <div><dt>gespeichert</dt><dd>{{ $member->saved_at?->timezone($tz)->format('d.m.Y') ?? '–' }} @if ($newest && $member->saved_at?->equalTo($newest))<b>neueste</b>@endif</dd></div>
                                    <div><dt>Spuren</dt><dd>{{ $member->tracks ?? '–' }} @if ($most && $member->tracks === $most)<b>meiste</b>@endif</dd></div>
                                    <div><dt>Takes</dt><dd>{{ $member->audio_count }}</dd></div>
                                    <div><dt>Größe</dt><dd>{{ $member->sizeForHumans() }}</dd></div>
                                </dl>
                                @if ($member->note)<p class="ac-member-note">{{ $member->note }}</p>@endif
                                @if ($member->bounce)<audio controls preload="none" src="{{ route('bounce', $member) }}"></audio>@endif
                                <div class="ac-decide">
                                    @foreach (Project::STATES as $key => $label)
                                        <button type="button" class="ac-key-btn" style="--ac-state:{{ Project::STATE_COLORS[$key] }}"
                                                aria-pressed="{{ $member->status === $key ? 'true' : 'false' }}"
                                                x-on:click="run('setStatus', {{ $member->id }}, '{{ $key }}')">{{ $label }}</button>
                                    @endforeach
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
                <div class="ac-group-foot">
                    @php $rest = $group->whereNull('status')->count(); @endphp
                    @if ($this->canDiscardRest())
                        <button type="button" class="ac-key-btn" style="--ac-state:{{ Project::STATE_COLORS['weg'] }}" x-on:click="run('discardRest')">
                            <i class="ac-bubble"></i>{{ $rest === 1 ? 'Das letzte offene' : 'Die '.$rest.' offenen' }} auf „weg“
                        </button>
                    @elseif ($rest > 0)
                        <span>Entscheide zuerst, was bleibt. Den Rest kannst du dann auf einmal auf „weg“ setzen.</span>
                    @else
                        <span>Diese Gruppe ist fertig.</span>
                    @endif
                    <button type="button" class="ac-key-btn ac-push" x-on:click="run('nextGroup', {{ $this->groupMemberId }})"><kbd>→</kbd> Nächste Gruppe</button>
                </div>
            </section>
        @else
            <section class="ac-panel ac-done">
                @if ($groupsLeft > 0)
                    <h2>Einmal durch</h2>
                    <p>In {{ $groupsLeft }} {{ $groupsLeft === 1 ? 'Gruppe' : 'Gruppen' }} ist noch etwas offen.</p>
                    <button type="button" class="ac-key-btn" x-on:click="run('restartGroups')">Nochmal durchgehen</button>
                @else
                    <h2>Alle Gruppen entschieden</h2>
                    <p>Nichts Verwandtes ist mehr offen.</p>
                @endif
            </section>
        @endif
    </div>
</x-filament-panels::page>
