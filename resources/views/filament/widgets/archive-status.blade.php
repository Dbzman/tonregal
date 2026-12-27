@php
    use Illuminate\Support\Carbon;

    $gb = fn (float|int $b): string => $b >= 1_000_000_000
        ? number_format($b / 1_000_000_000, 1, ',', '.').' GB'
        : number_format($b / 1_000_000, 0, ',', '.').' MB';

    $scanned = $lastScan ? Carbon::parse($lastScan) : null;

    $facts = [
        [$current, 'aktuell'],
        [$open, 'offen'],
        [$total, 'Projekte'],
        [$gb($bytes), 'belegt'],
        [$scanned?->diffForHumans(['syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE, 'short' => true]) ?? 'nie', 'seit Scan'],
    ];
@endphp

{{-- Fragt nur nach, solange der Tab im Vordergrund ist. --}}
<div
    class="ac-lcd"
    x-data="{
        timer: null,
        start() {
            this.stop();
            this.timer = setInterval(() => {
                if (! document.hidden) {
                    $wire.$refresh();
                    Livewire.dispatch('projects-check');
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
    @foreach ($facts as [$value, $label])
        <div><strong>{{ $value }}</strong><small>{{ $label }}</small></div>
    @endforeach
    @unless ($standalone)
    <div title="Die Menüleisten-App öffnet Projekte in Logic und hält Syncthing so lange an.">
        <strong><i class="ac-dot @if ($agents > 0) ac-dot-on @endif"></i></strong>
        <small>{{ $agents > 0 ? 'Mac-App läuft' : 'Mac-App aus' }}</small>
    </div>
    @endunless
</div>
