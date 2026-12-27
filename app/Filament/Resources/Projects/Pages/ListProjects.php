<?php

namespace App\Filament\Resources\Projects\Pages;

use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ListProjects extends ListRecords
{
    protected static string $resource = ProjectResource::class;

    /** @var array<string, int>|null */
    private ?array $stateCounts = null;

    public function getTitle(): string
    {
        return 'Logic-Archiv';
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
        return 'aktuell';
    }

    /**
     * Ein Reiter je Entscheidung. Geöffnete und verschwundene Projekte
     * bekommen nur dann einen, wenn es welche gibt.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $opened = Project::whereNotNull('working_user_id')->count();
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

        if ($opened > 0) {
            $tabs['arbeit'] = Tab::make('Gerade geöffnet')
                ->badge($opened)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('working_user_id'));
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
        $this->stateCounts = null;
        $this->forceRender();
        $this->dispatch('projects-changed');
    }
}
