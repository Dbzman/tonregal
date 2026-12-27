<?php

namespace App\Observers;

use App\Models\Activity;
use App\Support\ProjectFile;
use App\Support\ProjectState;
use Illuminate\Support\Carbon;

class ActivityObserver
{
    /**
     * Geht die Uhr des anderen Rechners vor, stünde unsere spätere
     * Entscheidung sonst im Verlauf vor seiner und verlöre gegen sie.
     */
    public function creating(Activity $activity): void
    {
        $known = $activity->project?->annotated_at;

        if ($known !== null && $activity->created_at === null && in_array($activity->kind, ProjectState::KINDS, true) && Carbon::parse($known)->isFuture()) {
            $activity->created_at = Carbon::parse($known)->startOfSecond()->addSecond()->setTimezone(config('app.timezone'));
        }
    }

    /**
     * Status und Notiz schreibt schon der ProjectObserver ins Projekt.
     */
    public function created(Activity $activity): void
    {
        if ($activity->kind === 'comment' && $activity->project !== null) {
            app(ProjectFile::class)->changed($activity->project);
        }
    }
}
