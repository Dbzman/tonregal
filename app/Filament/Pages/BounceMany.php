<?php

namespace App\Filament\Pages;

use App\Models\Project;
use App\Support\BounceQueue;
use App\Support\Bounces;
use App\Support\LocalSetup;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Str;

/**
 * Viele Projekte nacheinander bouncen: auswählen, zusehen, anhalten. Die
 * Arbeit macht die Warteschlange, die Seite darf dabei zu sein.
 */
class BounceMany extends Page
{
    protected string $view = 'filament.pages.bounce-many';

    protected static ?string $title = 'Bouncen';

    protected static ?string $slug = 'bouncen';

    protected static bool $shouldRegisterNavigation = false;

    /** @var list<string> */
    public array $states = [];

    public static function canAccess(): bool
    {
        return LocalSetup::active();
    }

    public function mount(): void
    {
        $this->states = array_values(array_diff(array_keys(Project::STATE_COLORS), ['weg']));
    }

    public function getHeading(): string
    {
        return '';
    }

    public function start(BounceQueue $queue): void
    {
        $obstacle = $queue->start($this->states);

        if ($obstacle !== null) {
            Notification::make()->title('Die Bounces können nicht starten')->body($obstacle)->warning()->send();
        }

        $this->dispatch('bounce-started');
    }

    public function pause(BounceQueue $queue): void
    {
        $queue->pause();
        $this->dispatch('bounce-started');
    }

    public function resume(BounceQueue $queue): void
    {
        $queue->resume();
        $this->dispatch('bounce-started');
    }

    public function clear(BounceQueue $queue): void
    {
        $queue->clear();
        $this->dispatch('bounce-started');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $bounces = app(Bounces::class);
        $queue = app(BounceQueue::class);
        $bounces->settle();
        $state = $queue->state();

        if ($state === null) {
            $counts = $queue->candidates()->selectRaw("coalesce(status, 'offen') as state, count(*) as total")
                ->groupBy('state')->pluck('total', 'state')->all();

            return [
                'state' => null,
                'counts' => $counts,
                'chosen' => array_sum(array_intersect_key($counts, array_flip($this->states))),
                'available' => $bounces->isAvailable(),
            ];
        }

        return [
            'state' => $state,
            'isActive' => $queue->isActive(),
            'isRunning' => $bounces->isRunning(),
            'progress' => $bounces->progress(),
            'remaining' => $this->duration($queue->remainingSeconds()),
        ];
    }

    private function duration(?int $seconds): ?string
    {
        return match (true) {
            $seconds === null => null,
            $seconds < 90 => 'noch etwa eine Minute',
            $seconds < 5400 => 'noch etwa '.round($seconds / 60).' Minuten',
            default => 'noch etwa '.Str::replace('.', ',', (string) (round($seconds / 1800) / 2)).' Stunden',
        };
    }
}
