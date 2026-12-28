<?php

namespace App\Filament\Actions;

use App\Models\Project;
use App\Support\LocalSetup;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Native\Desktop\Facades\Shell;

/**
 * Zeigt das Projekt im Finder, ohne es zu öffnen. Das geht nur in der App: Der
 * Server kennt die Ordner auf dem Rechner davor nicht.
 */
class ShowInFinderAction
{
    public static function make(string $name): Action
    {
        return Action::make($name)
            ->label('Im Finder zeigen')
            ->icon('heroicon-o-folder-open')
            ->color('gray')
            ->visible(fn (Project $record): bool => LocalSetup::active() && ! $record->isMissing())
            ->action(function (Project $record): void {
                $path = rtrim((string) config('archive.root'), '/').'/'.$record->rel_path;

                if (! is_dir($path)) {
                    Notification::make()->title('Das Projekt liegt nicht mehr dort')->body('Wurde es im Archiv verschoben, findet es der nächste Scan wieder.')->danger()->send();

                    return;
                }

                Shell::showInFolder($path);
            });
    }
}
