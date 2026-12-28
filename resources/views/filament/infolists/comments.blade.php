@php
    $comments = $getRecord()->comments()->with('user')->limit(100)->get()->reverse();
    $tz = config('app.display_timezone');
@endphp

<div class="ac ac-comments">
    <p class="ac-label">Kommentare</p>

    @if ($comments->isEmpty())
        <p class="ac-comments-none">Noch keine. Anders als die Notiz kann hier niemand überschreiben, was der andere geschrieben hat.</p>
    @else
        <ol>
            @foreach ($comments as $comment)
                <li wire:key="kommentar-{{ $comment->id }}">
                    <p><strong>{{ $comment->actor() }}</strong> <time datetime="{{ $comment->created_at->toIso8601String() }}">{{ $comment->created_at->timezone($tz)->format('d.m.Y, H:i') }}</time>@if ($comment->meta['edited'] ?? null)<span class="ac-comments-edited">bearbeitet</span>@endif</p>
                    <p class="ac-comments-text">{{ $comment->body }}</p>
                    @if ($comment->user_id === auth()->id())
                        <div class="ac-comments-own">
                            {{ $getAction('editComment')(['comment' => $comment->id]) }}
                            {{ $getAction('removeComment')(['comment' => $comment->id]) }}
                        </div>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</div>
