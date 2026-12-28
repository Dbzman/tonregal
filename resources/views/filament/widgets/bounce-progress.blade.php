<div class="ac-bounce" role="status" @if ($progress) wire:poll.2s @endif>
    @if ($progress)
        <span @class(['ac-bounce-ask' => $needsPermission])>{{ $progress }}</span>
    @endif
</div>
