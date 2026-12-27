<?php

namespace App\Observers;

use App\Models\Project;
use App\Support\LiveStatus;
use App\Support\LocalSetup;
use App\Support\ProjectFile;

class ProjectObserver
{
    /**
     * Hält fest, wer eine Entscheidung oder Notiz geändert hat — egal ob
     * über das Auswahlfeld, die Massenaktion oder die Detailansicht.
     */
    public function updated(Project $project): void
    {
        if ($project->wasChanged('status')) {
            $this->record($project, 'status', null, [
                'from' => $project->getOriginal('status'),
                'to' => $project->status,
            ]);
        }

        if ($project->wasChanged('working_user_id')) {
            $this->record($project, 'work', null, [
                'to' => $project->working_user_id === null ? 'frei' : 'belegt',
            ]);
        }

        if (LocalSetup::active() && $project->wasChanged('working_user_id')) {
            app(LiveStatus::class)->publish();
        }

        if ($project->wasChanged('note')) {
            $this->record($project, 'note', $project->note);
        }

        if ($project->wasChanged(['status', 'note'])) {
            app(ProjectFile::class)->changed($project);
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function record(Project $project, string $kind, ?string $body = null, array $meta = []): void
    {
        $project->activities()->create([
            'user_id' => auth()->id(),
            'kind' => $kind,
            'source' => request()->is('api/*') ? 'agent' : 'app',
            'body' => $body,
            'meta' => $meta ?: null,
        ]);
    }
}
