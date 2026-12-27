<?php

namespace App\Observers;

use App\Models\Activity;
use App\Support\ProjectFile;

class ActivityObserver
{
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
