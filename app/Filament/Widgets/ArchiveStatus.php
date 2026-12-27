<?php

namespace App\Filament\Widgets;

use App\Models\Device;
use App\Models\Project;
use App\Support\LocalSetup;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

class ArchiveStatus extends Widget
{
    protected string $view = 'filament.widgets.archive-status';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    /**
     * Nach jeder Entscheidung sofort nachziehen statt erst beim nächsten Takt.
     */
    #[On('projects-changed')]
    public function refreshStatus(): void {}

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $projects = Project::query();
        $present = (clone $projects)->whereNull('missing_since');

        return [
            'total' => (clone $present)->count(),
            'current' => (clone $present)->where('status', 'aktuell')->count(),
            'open' => (clone $present)->whereNull('status')->count(),
            'bytes' => (clone $present)->sum('size_bytes'),
            'lastScan' => (clone $projects)->max('scanned_at'),
            'standalone' => LocalSetup::active(),
            'agents' => Device::where('last_seen_at', '>', now()->subMinutes(5))->count(),
        ];
    }
}
