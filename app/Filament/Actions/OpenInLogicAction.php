<?php

namespace App\Filament\Actions;

use App\Models\Project;
use App\Support\BounceQueue;
use App\Support\Bounces;
use App\Support\LiveStatus;
use App\Support\LocalSetup;
use App\Support\OpenInLogic;
use App\Support\SyncPause;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Native\Desktop\Facades\Shell;

/**
 * Öffnet ein Projekt in Logic. Sitzt schon jemand anderes daran, fragt es
 * vorher nach. Auf dem Server übernimmt das der Link an die Menüleisten-App.
 */
class OpenInLogicAction
{
    public static function make(string $name): Action
    {
        return Action::make($name)
            ->label('In Logic öffnen')
            ->icon('heroicon-m-play')
            ->color('gray')
            ->extraAttributes(['class' => 'ac-play'])
            ->visible(fn (Project $record): bool => ! $record->isMissing())
            ->url(fn (Project $record): ?string => LocalSetup::active() ? null : $record->openUrl())
            ->requiresConfirmation()
            ->extraModalWindowAttributes(['class' => 'ac-modal'])
            ->modalHidden(fn (Project $record): bool => ! LocalSetup::active() || app(LiveStatus::class)->others($record) === [])
            ->modalHeading(fn (Project $record): string => $record->name.' ist gerade nicht frei')
            ->modalDescription(fn (Project $record): string => implode(' ', $record->occupancy(others: true))
                .' Sichert ihr beide, entstehen zwei Fassungen.')
            ->modalSubmitActionLabel('Trotzdem öffnen')
            ->action(function (Project $record): void {
                self::open($record);
            });
    }

    private static function open(Project $project): void
    {
        $path = rtrim((string) config('archive.root'), '/').'/'.$project->rel_path;

        // Logic arbeitet gerade an einer Kopie, und der Bounce bräche ab.
        if (LocalSetup::active() && app(Bounces::class)->isRunning()) {
            Notification::make()->title('Logic bounct gerade')->body('Öffne das Projekt, sobald der Bounce fertig ist.')->warning()->send();

            return;
        }

        if (LocalSetup::active() && app(BounceQueue::class)->isActive()) {
            Notification::make()->title('Logic ist mit den Bounces beschäftigt')->body('Halte sie unter „Bouncen“ an, danach kannst du das Projekt öffnen.')->warning()->send();

            return;
        }

        $exists = str_ends_with($path, '.logicx') && is_dir($path);

        if ($exists) {
            // Vor dem Öffnen, damit Syncthing nicht mehr dazwischenschreibt.
            app(SyncPause::class)->apply([...app(OpenInLogic::class)->projects(), $project->rel_path]);
        }

        $error = $exists ? Shell::openFile($path) : 'Das Projekt liegt nicht mehr dort.';

        if ($error !== '') {
            Notification::make()->title('Logic konnte das Projekt nicht öffnen')->body($error)->danger()->send();

            return;
        }

        app(LiveStatus::class)->opening($project);
    }
}
