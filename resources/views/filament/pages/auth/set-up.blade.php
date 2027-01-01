<x-filament-panels::page.simple>
    <form wire:submit="save" style="display:flex;flex-direction:column;gap:1rem">
        <label style="display:flex;flex-direction:column;gap:.4rem;font-size:.875rem">
            Dein Name
            <x-filament::input.wrapper :valid="! $errors->has('name')">
                <x-filament::input type="text" wire:model="name" autofocus />
            </x-filament::input.wrapper>
            @error('name') <span role="alert" style="color:#f08a7e">{{ $message }}</span> @enderror
        </label>

        <div style="display:flex;flex-direction:column;gap:.4rem;font-size:.875rem">
            Ordner mit deinen Logic-Projekten
            <span style="opacity:.7">Tonregal findet alle Projekte darin, auch in Unterordnern. Wie du sie sortierst, ist egal, es verschiebt nichts. Nur der Unterordner „{{ trim((string) config('archive.bounces'), '/') }}“ hat eine feste Aufgabe: Dort liegen die Bounces.</span>
            <x-filament::button type="button" wire:click="chooseFolder" color="gray" icon="heroicon-o-folder-open">
                {{ $root === '' ? 'Ordner auswählen' : 'Anderen Ordner auswählen' }}
            </x-filament::button>
            @if ($root !== '')
                <code style="overflow-wrap:anywhere;opacity:.8">{{ $root }}</code>
            @endif
            @if ($use = $this->folderUse())
                <ul style="list-style:none;margin:.2rem 0 0;padding:.7rem .9rem;border-radius:.6rem;background:rgb(127 127 127 / .14);display:flex;flex-direction:column;gap:.35rem">
                    <li style="display:flex;gap:.5rem;align-items:center"><x-heroicon-o-folder-open style="width:1.1rem;flex-shrink:0" /> <strong style="overflow-wrap:anywhere">{{ $use['name'] }}</strong></li>
                    <li style="display:flex;gap:.5rem;align-items:center;padding-left:1.4rem"><x-heroicon-o-musical-note style="width:1.1rem;flex-shrink:0" /> <span>deine Projekte, auch in Unterordnern</span></li>
                    <li style="display:flex;gap:.5rem;align-items:center;padding-left:1.4rem"><x-heroicon-o-folder style="width:1.1rem;flex-shrink:0" /> <span>{{ $use['bounces'] }} <span style="opacity:.7">· {{ match ($use['files']) { null => 'entsteht beim ersten Bounce', 0 => 'noch leer', 1 => '1 Datei', default => $use['files'].' Dateien' } }}</span></span></li>
                </ul>
                @if ($use['parent'])
                    <p role="status" style="margin:0;color:#e3bd45">Eine Ebene höher, in „{{ $use['parent'] }}“, gibt es schon einen Ordner „{{ $use['bounces'] }}“. Den benutzt Tonregal so nicht.</p>
                    <x-filament::link tag="button" type="button" wire:click="useParentFolder" size="sm" style="align-self:flex-start">Stattdessen „{{ $use['parent'] }}“ benutzen</x-filament::link>
                @endif
            @endif
            @error('root') <span role="alert" style="color:#f08a7e">{{ $message }}</span> @enderror
        </div>

        <div style="display:flex;flex-direction:column;gap:.4rem;font-size:.875rem">
            Ordner für den Live-Status (optional)
            <span style="opacity:.7">Zeigt euch gegenseitig, wer gerade welches Projekt offen hat. Nimm einen kleinen eigenen Ordner, den Syncthing auf allen Rechnern abgleicht.</span>
            <x-filament::button type="button" wire:click="chooseLiveFolder" color="gray" icon="heroicon-o-signal">
                {{ $live === '' ? 'Ordner auswählen' : 'Anderen Ordner auswählen' }}
            </x-filament::button>
            @if ($live !== '')
                <code style="overflow-wrap:anywhere;opacity:.8">{{ $live }}</code>
                <x-filament::link tag="button" type="button" wire:click="forgetLiveFolder" color="gray" size="sm">Nicht mehr teilen</x-filament::link>
            @endif
            @error('live') <span role="alert" style="color:#f08a7e">{{ $message }}</span> @enderror
        </div>

        <label style="display:flex;align-items:flex-start;gap:.6rem;font-size:.875rem">
            <x-filament::input.checkbox wire:model="autostart" style="margin-top:.15rem;flex-shrink:0" />
            <span style="display:flex;flex-direction:column;gap:.2rem">
                Beim Anmelden starten
                <span style="opacity:.7">Tonregal merkt nur, welches Projekt du offen hast, solange es läuft. Das Fenster kannst du schließen, oben in der Menüleiste läuft es weiter.</span>
            </span>
        </label>

        <x-filament::button type="submit" size="lg">
            <span wire:loading.remove wire:target="save">{{ $isFirstStart ? 'Loslegen' : 'Speichern' }}</span>
            <span wire:loading wire:target="save">Lese Projekte ein …</span>
        </x-filament::button>
    </form>
</x-filament-panels::page.simple>
