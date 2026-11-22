<x-filament-panels::page.simple>
    <div style="display:flex;flex-direction:column;gap:.75rem">
        @forelse ($users as $user)
            <x-filament::button wire:click="signIn({{ $user->id }})" size="lg" color="gray">
                {{ $user->name }}
                @if ($user->shared)
                    <span style="opacity:.6;font-weight:400">· geteilter Rechner</span>
                @endif
            </x-filament::button>
        @empty
            <p style="font-size:.875rem;opacity:.7">
                Noch kein Benutzer angelegt: <code>php artisan make:filament-user</code>
            </p>
        @endforelse

        <p style="font-size:.75rem;opacity:.6;text-align:center;margin-top:.25rem">
            Ohne Passwort, weil diese App nur im eigenen Netz erreichbar ist.
        </p>
    </div>
</x-filament-panels::page.simple>
