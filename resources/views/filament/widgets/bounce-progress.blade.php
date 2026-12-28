<div class="ac-bounce" role="status" @if ($isBusy) wire:poll.2s @endif>
    @if ($queue)
        <a href="{{ \App\Filament\Pages\BounceMany::getUrl() }}" @class(['ac-bounce-ask' => $needsPermission])>
            <b>{{ $queue['done'] }}/{{ $queue['total'] }}</b> {{ $progress ?? $queue['waiting'] ?? ($isActive ? 'Nächstes Projekt …' : 'Bounces angehalten') }}
        </a>
    @elseif ($progress)
        <span @class(['ac-bounce-ask' => $needsPermission])>{{ $progress }}</span>
    @endif
</div>
