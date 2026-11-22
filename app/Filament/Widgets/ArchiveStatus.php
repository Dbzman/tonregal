<?php

namespace App\Filament\Widgets;

use App\Models\Project;
use App\Models\User;
use Filament\Widgets\Widget;

class ArchiveStatus extends Widget
{
    protected string $view = 'filament.widgets.archive-status';

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $projects = Project::query();

        return [
            'total' => (clone $projects)->count(),
            'offen' => (clone $projects)->whereNull('status')->whereNull('missing_since')->count(),
            'bytes' => (clone $projects)->sum('size_bytes'),
            'wegBytes' => (clone $projects)->where('status', 'weg')->sum('size_bytes'),
            'missing' => (clone $projects)->whereNotNull('missing_since')->count(),
            'lastScan' => (clone $projects)->max('scanned_at'),
            'root' => (string) config('archive.root'),
            'inArbeit' => (clone $projects)->whereNotNull('working_user_id')->count(),
            'agents' => User::whereNotNull('agent_seen_at')
                ->where('agent_seen_at', '>', now()->subMinutes(5))->count(),
        ];
    }
}
