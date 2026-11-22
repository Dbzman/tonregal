@php
    use Illuminate\Support\Carbon;

    $gb = fn (float|int $b): string => $b >= 1_000_000_000
        ? number_format($b / 1_000_000_000, 1, ',', '.').' GB'
        : number_format($b / 1_000_000, 0, ',', '.').' MB';

    $scanned = $lastScan ? Carbon::parse($lastScan) : null;

    $tiles = [
        ['Projekte', (string) $total],
        ['noch offen', (string) $offen],
        ['auf der Platte', $gb($bytes)],
        ['auf weg gesetzt', $gb($wegBytes)],
        ['verschwunden', (string) $missing],
        ['in Arbeit', (string) $inArbeit],
        ['zuletzt gescannt', $scanned?->diffForHumans() ?? 'nie'],
        ['Agenten aktiv', (string) $agents],
    ];
@endphp

{{-- Fragt nur nach, solange der Tab im Vordergrund ist. --}}
<x-filament::section
    x-data="{
        timer: null,
        start() {
            this.stop();
            this.timer = setInterval(() => {
                if (! document.hidden) {
                    $wire.$refresh();
                }
            }, 30000);
        },
        stop() {
            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
        },
    }"
    x-init="start()"
    x-on:visibilitychange.document="document.hidden ? stop() : start()"
    x-on:destroy="stop()"
>
    <x-slot name="heading">Stand</x-slot>
    <x-slot name="description">{{ $root }}</x-slot>

    <div class="ac" style="display:grid;gap:1rem;grid-template-columns:repeat(auto-fit,minmax(130px,1fr))">
        @foreach ($tiles as [$label, $value])
            <div>
                <div style="font-size:1.25rem;font-weight:600;letter-spacing:-.02em">{{ $value }}</div>
                <div style="font-size:.75rem;color:var(--ac-dim)">{{ $label }}</div>
            </div>
        @endforeach
    </div>
</x-filament::section>
