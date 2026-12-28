@php
    use App\Models\Project;
@endphp

<x-filament-panels::page>
    <div class="ac ac-clean ac-many" @if ($state && ($isActive || $isRunning)) wire:poll.2s @endif>
        <div class="ac-clean-bar">
            <a href="{{ \App\Filament\Resources\Projects\ProjectResource::getUrl() }}" class="ac-back">← Archiv</a>
        </div>

        @if ($state === null)
            <section class="ac-panel ac-many-body">
                <h2>Fehlende Bounces erzeugen</h2>
                <p>Tonregal öffnet ein Projekt nach dem anderen in Logic, immer als Kopie. Deine Projekte bleiben unberührt.</p>

                @if ($counts === [])
                    <p>Alle Projekte haben schon einen Bounce.</p>
                @else
                    <fieldset class="ac-many-states">
                        <legend class="ac-label">Welche Projekte?</legend>
                        @foreach (Project::STATE_COLORS as $key => $color)
                            @if ($counts[$key] ?? 0)
                                <label style="--ac-state:{{ $color }}" wire:key="zustand-{{ $key }}">
                                    <x-filament::input.checkbox wire:model.live="states" value="{{ $key }}" />
                                    <i class="ac-bubble"></i>{{ $key === 'offen' ? 'offen' : Project::STATES[$key] }}
                                    <span>{{ $counts[$key] }}</span>
                                </label>
                            @endif
                        @endforeach
                    </fieldset>

                    <ul class="ac-many-hints">
                        <li>Lass Logic so lange zu und den Mac entsperrt. Der Bildschirm bleibt dafür an.</li>
                        <li>Logic kommt bei jedem Projekt kurz nach vorne. Am besten läuft es, wenn du den Mac gerade nicht brauchst.</li>
                        <li>Du kannst jederzeit anhalten und später weitermachen.</li>
                    </ul>

                    <button type="button" class="ac-key-btn ac-go" wire:click="start" wire:loading.attr="disabled" @disabled($chosen === 0 || ! $available)>
                        {{ $chosen === 1 ? '1 Projekt' : $chosen.' Projekte' }} bouncen
                    </button>
                    @unless ($available)<p>Das geht nur im fertigen Programm.</p>@endunless
                @endif
            </section>
        @else
            @php
                $left = count($state['ids']) + ($state['current'] ? 1 : 0);
                $succeeded = $state['done'] - count($state['failed']);
            @endphp
            <section class="ac-panel ac-many-body">
                <h2>
                    @if ($isActive) {{ $state['done'] }} von {{ $state['total'] }} erledigt
                    @elseif ($left > 0) Angehalten bei {{ $state['done'] }} von {{ $state['total'] }}
                    @else Fertig: {{ $succeeded }} von {{ $state['total'] }} haben geklappt
                    @endif
                </h2>
                <progress value="{{ $state['done'] }}" max="{{ max(1, $state['total']) }}">{{ $state['done'] }} von {{ $state['total'] }}</progress>
                <p role="status">
                    @if ($progress) {{ $progress }} @if (! $isActive) Danach ist Pause. @endif
                    @elseif ($isActive) {{ $state['waiting'] ? $state['waiting'].' …' : 'Nächstes Projekt …' }}
                    @elseif ($state['reason']) {{ $state['reason'] }}
                    @elseif ($left > 0) Mach weiter, wann du willst.
                    @endif
                    @if ($isActive && $remaining && ! $state['waiting'])<span class="ac-many-rest">{{ $remaining }}</span>@endif
                </p>
                <div class="ac-decide">
                    @if ($isActive)
                        <button type="button" class="ac-key-btn" wire:click="pause" wire:loading.attr="disabled">{{ $isRunning ? 'Nach diesem anhalten' : 'Anhalten' }}</button>
                    @elseif ($left > 0)
                        <button type="button" class="ac-key-btn ac-go" wire:click="resume" wire:loading.attr="disabled">Weitermachen</button>
                        <button type="button" class="ac-key-btn" wire:click="clear" wire:loading.attr="disabled">Rest weglassen</button>
                    @else
                        <button type="button" class="ac-key-btn ac-go" wire:click="clear" wire:loading.attr="disabled">Schließen</button>
                    @endif
                </div>
            </section>

            @foreach (['failed' => 'Nicht geklappt', 'incomplete' => 'Unvollständig, weil etwas fehlt'] as $kind => $label)
                @if ($state[$kind] !== [])
                    <section class="ac-panel ac-many-body">
                        <h3>{{ $label }} <span>{{ count($state[$kind]) }}</span></h3>
                        <dl>
                            @foreach ($state[$kind] as $entry)
                                <div wire:key="{{ $kind }}-{{ $entry['project'] }}"><dt>{{ $entry['name'] }}</dt><dd>{{ $entry['text'] }}</dd></div>
                            @endforeach
                        </dl>
                    </section>
                @endif
            @endforeach
        @endif
    </div>
</x-filament-panels::page>
