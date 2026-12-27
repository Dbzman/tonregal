<?php

namespace App\Filament\Pages;

use App\Filament\Actions\OpenInLogicAction;
use App\Models\Project;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * Offene Projekte zügig entscheiden: einzeln per Taste oder als Gruppe
 * verwandter Projekte. Setzt nur Zustände, bewegt keine Dateien.
 */
class Cleanup extends Page
{
    protected string $view = 'filament.pages.cleanup';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?string $navigationLabel = 'Aufräumen';

    protected static ?string $title = 'Aufräumen';

    protected static ?string $slug = 'aufraeumen';

    protected static ?int $navigationSort = 10;

    #[Url(as: 'ansicht')]
    public string $mode = 'einzeln';

    #[Locked]
    public ?int $currentId = null;

    /**
     * Ein Mitglied der gezeigten Gruppe. Der Gruppenname selbst taugt nicht,
     * den vergibt jeder Scan neu.
     */
    #[Locked]
    public ?int $groupMemberId = null;

    /** @var array<int, int> */
    #[Locked]
    public array $skipped = [];

    /** @var array<int, int> */
    #[Locked]
    public array $seenGroupMembers = [];

    /**
     * @var array<int, array{mode: string, at: int, changes: array<int, array{id: int, from: ?string, to: ?string}>}>
     */
    #[Locked]
    public array $history = [];

    public ?string $note = null;

    public function openAction(): Action
    {
        return OpenInLogicAction::make('open')
            ->record(fn (): ?Project => $this->current());
    }

    public function mount(): void
    {
        $this->mode = $this->mode === 'gruppen' ? 'gruppen' : 'einzeln';
        $this->show($this->queue()->first());
        $this->groupMemberId = $this->nextGroupMember();
    }

    public function getHeading(): string
    {
        return '';
    }

    public function switchMode(string $mode): void
    {
        $this->mode = $mode === 'gruppen' ? 'gruppen' : 'einzeln';

        // In der anderen Ansicht kann es inzwischen entschieden worden sein.
        if ($this->mode === 'einzeln' && $this->current()?->status !== null) {
            $this->show($this->nextInQueue());
        }
    }

    /**
     * Die Id kommt vom Bildschirm mit, damit ein zu schneller zweiter Druck
     * nicht das nächste Projekt trifft, das noch niemand gesehen hat.
     */
    public function decide(int $id, string $status): void
    {
        if ($id !== $this->currentId || ! array_key_exists($status, Project::STATES)) {
            return;
        }

        $project = $this->current();

        if ($project !== null && $project->status !== null) {
            Notification::make()
                ->title($project->name.' steht schon auf „'.$project->stateLabel().'“')
                ->warning()
                ->send();
        } elseif ($project !== null) {
            $this->apply('einzeln', $id, [$project], $status);
        }

        $this->show($this->nextInQueue());
    }

    public function skip(int $id): void
    {
        if ($id !== $this->currentId) {
            return;
        }

        $this->skipped[] = $id;
        $this->remember('einzeln', $id, []);
        $this->show($this->nextInQueue());
    }

    public function restart(): void
    {
        $this->skipped = [];
        $this->show($this->queue()->first());
    }

    /**
     * In der Gruppe nimmt ein zweiter Klick auf denselben Zustand ihn zurück.
     */
    public function setStatus(int $id, string $status): void
    {
        $project = $this->group()->find($id);

        if ($project === null || ! array_key_exists($status, Project::STATES)) {
            return;
        }

        $this->apply('gruppen', $this->groupMemberId, [$project], $project->status === $status ? null : $status);
    }

    /**
     * Trifft nur, was noch offen ist, und nur, wenn etwas aus der Gruppe bleibt.
     */
    public function discardRest(): void
    {
        if (! $this->canDiscardRest()) {
            return;
        }

        $this->apply('gruppen', $this->groupMemberId, $this->group()->whereNull('status')->all(), 'weg');
    }

    public function canDiscardRest(): bool
    {
        $group = $this->group();

        return $group->whereNull('status')->isNotEmpty()
            && $group->contains(fn (Project $project): bool => $project->status !== null && $project->status !== 'weg');
    }

    public function nextGroup(int $memberId): void
    {
        if ($memberId !== $this->groupMemberId) {
            return;
        }

        $this->remember('gruppen', $memberId, []);
        $this->seenGroupMembers = [...$this->seenGroupMembers, ...$this->group()->modelKeys()];
        $this->groupMemberId = $this->nextGroupMember();
    }

    public function restartGroups(): void
    {
        $this->seenGroupMembers = [];
        $this->groupMemberId = $this->nextGroupMember();
    }

    public function compare(int $id): void
    {
        if (Project::whereKey($id)->whereNotNull('family')->exists()) {
            $this->groupMemberId = $id;
            $this->mode = 'gruppen';
        }
    }

    /**
     * Geht einen Schritt zurück, auch über ein Überspringen.
     */
    public function undo(): void
    {
        $step = array_pop($this->history);

        if ($step === null) {
            return;
        }

        foreach ($step['changes'] as $change) {
            $project = Project::find($change['id']);

            if ($project === null) {
                continue;
            }

            if ($project->status !== $change['to']) {
                Notification::make()
                    ->title($project->name.' wurde inzwischen anders entschieden und bleibt so')
                    ->warning()
                    ->send();

                continue;
            }

            $project->update(['status' => $change['from']]);
        }

        $this->mode = $step['mode'];

        if ($step['mode'] === 'einzeln') {
            $this->skipped = array_values(array_diff($this->skipped, [$step['at']]));
            $this->show(Project::find($step['at']));
        } else {
            $this->groupMemberId = $step['at'];
            $this->seenGroupMembers = array_values(array_diff($this->seenGroupMembers, $this->group()->modelKeys()));
        }

        $this->dispatch('projects-changed');
    }

    public function updatedNote(?string $note): void
    {
        $this->current()?->update(['note' => $note ?: null]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        if ($this->mode === 'gruppen') {
            return [
                'group' => $this->group(),
                'groupsLeft' => $this->openGroups()->count(),
            ];
        }

        $current = $this->current();

        return [
            'project' => $current,
            'relatives' => $current?->family === null ? new Collection : Project::whereNull('missing_since')
                ->where('family', $current->family)->whereKeyNot($current->id)->latest('saved_at')->get(),
            'left' => Project::whereNull('missing_since')->whereNull('status')->count(),
            'upcoming' => $this->nextInQueue(),
        ];
    }

    /**
     * @param  array<int, Project>  $projects
     */
    private function apply(string $mode, int $at, array $projects, ?string $status): void
    {
        $changes = [];

        foreach ($projects as $project) {
            $changes[] = ['id' => $project->id, 'from' => $project->status, 'to' => $status];
            $project->update(['status' => $status]);
        }

        $this->remember($mode, $at, $changes);
        $this->dispatch('projects-changed');
    }

    /**
     * @param  array<int, array{id: int, from: ?string, to: ?string}>  $changes
     */
    private function remember(string $mode, int $at, array $changes): void
    {
        $this->history = array_slice([...$this->history, ['mode' => $mode, 'at' => $at, 'changes' => $changes]], -100);
    }

    private function show(?Project $project): void
    {
        $this->currentId = $project?->id;
        $this->note = $project?->note;
    }

    private function current(): ?Project
    {
        return $this->currentId === null ? null : Project::find($this->currentId);
    }

    /**
     * Zuletzt gespeicherte zuerst, an die erinnert man sich am besten.
     *
     * @return Builder<Project>
     */
    private function queue(): Builder
    {
        return Project::query()
            ->whereNull('missing_since')
            ->whereNull('status')
            ->whereNotIn('id', $this->skipped)
            ->orderByDesc('saved_at')
            ->orderBy('id');
    }

    private function nextInQueue(): ?Project
    {
        return $this->queue()->whereKeyNot($this->currentId ?? 0)->first();
    }

    /**
     * @return Collection<int, Project>
     */
    private function group(): Collection
    {
        $family = $this->groupMemberId === null ? null : Project::whereKey($this->groupMemberId)->value('family');

        return $family === null ? new Collection : Project::whereNull('missing_since')
            ->where('family', $family)->orderByDesc('saved_at')->orderBy('id')->get();
    }

    /**
     * Gruppen, in denen noch etwas offen ist, die größten zuerst.
     *
     * @return \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, Project>>
     */
    private function openGroups(): \Illuminate\Support\Collection
    {
        return Project::whereNull('missing_since')->whereNotNull('family')
            ->get(['id', 'family', 'status', 'size_bytes'])
            ->groupBy('family')
            ->filter(fn ($members): bool => $members->count() > 1 && $members->contains(fn (Project $p): bool => $p->status === null))
            ->sortByDesc(fn ($members): int => $members->sum('size_bytes'))
            ->values();
    }

    private function nextGroupMember(): ?int
    {
        return $this->openGroups()
            ->first(fn ($members): bool => $members->pluck('id')->intersect($this->seenGroupMembers)->isEmpty())
            ?->first()->id;
    }
}
