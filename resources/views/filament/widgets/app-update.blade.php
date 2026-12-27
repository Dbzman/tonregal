<div class="ac-update" @if ($loading) wire:poll.2s @endif>
    @if ($this->installAction->isVisible())
        {{ $this->installAction }}
    @endif

    <x-filament-actions::modals />
</div>
