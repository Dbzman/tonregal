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
            <x-filament::button type="button" wire:click="chooseFolder" color="gray" icon="heroicon-o-folder-open">
                {{ $root === '' ? 'Ordner auswählen' : 'Anderen Ordner auswählen' }}
            </x-filament::button>
            @if ($root !== '')
                <code style="overflow-wrap:anywhere;opacity:.8">{{ $root }}</code>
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

        <x-filament::button type="submit" size="lg">
            <span wire:loading.remove wire:target="save">Loslegen</span>
            <span wire:loading wire:target="save">Lese Projekte ein …</span>
        </x-filament::button>
    </form>
</x-filament-panels::page.simple>
