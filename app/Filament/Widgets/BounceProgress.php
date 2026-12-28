<?php

namespace App\Filament\Widgets;

use App\Support\Bounces;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

/**
 * Zeigt oben in der Leiste, wie weit ein Bounce ist, und meldet das Ergebnis.
 */
class BounceProgress extends Widget
{
    protected string $view = 'filament.widgets.bounce-progress';

    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    #[On('projects-check')]
    #[On('bounce-started')]
    public function refreshProgress(): void {}

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $bounces = app(Bounces::class);
        $bounces->settle();
        $result = $bounces->takeResult();

        if ($result !== null) {
            $this->announce($result);
            $this->dispatch('bounce-finished');
        }

        return ['progress' => $bounces->progress(), 'needsPermission' => $bounces->needsPermission()];
    }

    /**
     * @param  array{ok: bool, name: string, text: string|null, notices: list<string>}  $result
     */
    private function announce(array $result): void
    {
        $notification = Notification::make();

        match (true) {
            ! $result['ok'] => $notification->title('Der Bounce von '.$result['name'].' hat nicht geklappt')->body(e($result['text']))->danger()->persistent(),
            $result['notices'] !== [] => $notification->title('Der Bounce von '.$result['name'].' ist unvollständig')->body(e(implode(' ', $result['notices'])))->warning()->persistent(),
            default => $notification->title('Der Bounce von '.$result['name'].' ist fertig')->success(),
        };

        $notification->send();
    }
}
