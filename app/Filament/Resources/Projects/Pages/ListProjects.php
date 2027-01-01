<?php

namespace App\Filament\Resources\Projects\Pages;

use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Activity;
use App\Models\Project;
use App\Support\LiveStatus;
use App\Support\LocalSetup;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

class ListProjects extends ListRecords
{
    protected static string $resource = ProjectResource::class;

    /** @var array<string, int>|null */
    private ?array $stateCounts = null;

    public function getTitle(): string
    {
        return 'Projekte';
    }

    /**
     * Titel und Zahlen stehen schon in der Leiste oben.
     */
    public function getHeading(): string
    {
        return '';
    }

    public function getDefaultActiveTab(): string
    {
        return Project::where('status', 'aktuell')->exists() ? 'aktuell' : 'offen';
    }

    /**
     * Ein Reiter je Entscheidung. Geöffnete und verschwundene Projekte
     * bekommen nur dann einen, wenn es welche gibt.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $occupied = LocalSetup::active() ? app(LiveStatus::class)->occupiedIds() : null;
        $opened = $occupied === null ? Project::whereNotNull('working_user_id')->count() : count($occupied);
        $missing = Project::whereNotNull('missing_since')->count();

        $state = fn (string $key, string $label): Tab => Tab::make($label)
            ->badge(fn (): ?int => $this->stateCounts()[$key] ?? null)
            ->badgeColor('gray')
            ->extraAttributes(['class' => 'ac-tab', 'style' => '--ac-state:'.Project::STATE_COLORS[$key]])
            // Sonst verlöre das offene Fenster sein Projekt, sobald man darin
            // die Entscheidung ändert.
            ->excludeQueryWhenResolvingRecord()
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('missing_since')
                ->where('status', $key === 'offen' ? null : $key));

        $tabs = ['aktuell' => $state('aktuell', 'Aktuell')];

        // Wer gerade darauf schaut, behält den Reiter auch, wenn der letzte schließt.
        if ($opened > 0 || $this->activeTab === 'arbeit') {
            $tabs['arbeit'] = Tab::make('Gerade geöffnet')
                ->badge($opened ?: null)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query): Builder => $occupied === null
                    ? $query->whereNotNull('working_user_id')
                    : $query->whereKey($occupied));
        }

        $unread = Project::whereHas('activities', $this->unread(...))->count();

        if ($unread > 0 || $this->activeTab === 'kommentare') {
            $tabs['kommentare'] = Tab::make('Neue Kommentare')
                ->badge($unread ?: null)
                ->badgeColor('info')
                // Beim Öffnen gelten sie als gelesen, das Fenster bleibt trotzdem.
                ->excludeQueryWhenResolvingRecord()
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereHas('activities', $this->unread(...)));
        }

        $tabs['offen'] = $state('offen', 'Offen');

        foreach (array_diff_key(Project::STATES, ['aktuell' => '']) as $key => $label) {
            $tabs[$key] = $state($key, Str::ucfirst($label));
        }

        if ($missing > 0) {
            $tabs['verschwunden'] = Tab::make('Verschwunden')
                ->badge($missing)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('missing_since'));
        }

        $tabs['alle'] = Tab::make('Alle');

        return $tabs;
    }

    /**
     * @param  Builder<Activity>  $query
     */
    private function unread(Builder $query): void
    {
        $query->unreadBy(auth()->user());
    }

    /**
     * Erst beim Zeichnen gezählt: Filament baut die Reiter vor der Änderung,
     * fertige Zahlen wären einen Klick hinterher.
     *
     * @return array<string, int>
     */
    private function stateCounts(): array
    {
        return $this->stateCounts ??= Project::query()->whereNull('missing_since')
            ->selectRaw("coalesce(status, 'offen') as state, count(*) as total")
            ->groupBy('state')->pluck('total', 'state')->all();
    }

    /**
     * Bei offenem Fenster zeichnet Filament nur dieses neu, die Liste dahinter
     * bliebe sonst stehen.
     */
    public function refreshAfterDecision(): void
    {
        $this->showNews();
        $this->dispatch('projects-changed');
    }

    /**
     * Ist nichts mehr verschwunden, gibt es auch den Reiter nicht mehr.
     */
    public function refreshAfterForgetting(): void
    {
        if ($this->activeTab === 'verschwunden' && Project::whereNotNull('missing_since')->doesntExist()) {
            $this->activeTab = $this->getDefaultActiveTab();
        }

        $this->refreshAfterDecision();
    }

    /**
     * Zeigt im Takt der Leiste oben, was von einem anderen Rechner kam.
     * Filaments eigenes poll() lässt leere Listen aus.
     */
    #[On('projects-check')]
    #[On('bounce-finished')]
    public function showNews(): void
    {
        $this->stateCounts = null;

        // Ob es einen Reiter für neue Kommentare gibt, kann sich gerade geändert haben.
        unset($this->cachedTabs);
        $this->cacheSchema('content');

        $this->forceRender();
    }
}
