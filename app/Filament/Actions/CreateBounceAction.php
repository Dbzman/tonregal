<?php

namespace App\Filament\Actions;

use App\Models\Project;
use App\Support\BounceQueue;
use App\Support\Bounces;
use App\Support\LocalSetup;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Livewire\Component;

/**
 * Lässt Logic im Hintergrund die Audiodatei zu einem Projekt erzeugen. Das
 * geht nur im eigenständigen Programm.
 */
class CreateBounceAction
{
    public static function make(string $name): Action
    {
        return Action::make($name)
            ->label('Bounce erzeugen')
            ->icon('heroicon-m-musical-note')
            ->color('gray')
            ->visible(fn (Project $record): bool => LocalSetup::active() && $record->bounce === null && ! $record->isMissing())
            ->disabled(fn (): bool => app(Bounces::class)->isRunning() || app(BounceQueue::class)->isActive())
            ->action(function (Project $record, Component $livewire): void {
                $obstacle = app(Bounces::class)->start($record);

                if ($obstacle !== null) {
                    Notification::make()->title('Der Bounce kann nicht starten')->body($obstacle)->warning()->send();

                    return;
                }

                Notification::make()
                    ->title('Der Bounce läuft')
                    ->body('Logic öffnet dafür eine Kopie im Hintergrund. Benutz Logic bitte erst wieder, wenn er fertig ist.')
                    ->success()
                    ->send();

                $livewire->dispatch('bounce-started');
            });
    }
}
