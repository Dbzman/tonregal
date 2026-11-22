<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Code bestätigen</x-slot>
        <x-slot name="description">
            Auf dem anderen Rechner steht ein sechsstelliger Code. Trag ihn hier ein,
            dann meldet dieser Rechner ab sofort als {{ auth()->user()->name }}.
        </x-slot>

        <div style="display:flex;gap:.75rem;align-items:flex-end;flex-wrap:wrap">
            <div style="flex:1 1 220px">
                <label for="code" style="display:block;font-size:.8rem;margin-bottom:.35rem">Code</label>
                <input id="code" wire:model="code" placeholder="ABC-123" autocomplete="off"
                       style="width:100%;padding:.5rem .7rem;border-radius:.5rem;border:1px solid var(--ac-line,#d6dae0);
                              background:transparent;color:inherit;font-family:ui-monospace,monospace;
                              font-size:1.1rem;letter-spacing:.12em;text-transform:uppercase">
            </div>
            <x-filament::button wire:click="confirm" size="lg">Verbinden</x-filament::button>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Wartet gerade</x-slot>

        @if ($offen->isEmpty())
            <p style="font-size:.875rem;opacity:.7">Kein Rechner wartet auf Bestätigung.</p>
        @else
            <ul style="list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:.5rem">
                @foreach ($offen as $wartend)
                    <li style="display:flex;gap:.75rem;align-items:baseline">
                        <code style="font-size:1rem;letter-spacing:.1em">{{ $wartend->code }}</code>
                        <span>{{ $wartend->name }}</span>
                        <span style="opacity:.6;font-size:.8rem">
                            läuft ab {{ $wartend->expires_at->diffForHumans() }}
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-panels::page>
