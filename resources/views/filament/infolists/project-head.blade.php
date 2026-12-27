@php $p = $getRecord(); @endphp

<div class="ac">
    @if ($p->shot)
        <img class="ac-hero" src="{{ App\Models\Project::previewUrl($p->shot) }}" alt="Arrangierfenster von {{ $p->name }}">
    @endif
    <p class="ac-title">
        <i class="ac-bubble" style="--ac-state:{{ $p->stateColor() }}" title="{{ $p->stateLabel() }}"></i>
        <span>{{ $p->name }}</span>
    </p>
</div>
