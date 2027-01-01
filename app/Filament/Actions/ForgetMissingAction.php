<?php

namespace App\Filament\Actions;

use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * Nimmt verschwundene Projekte aus der Liste. Das geschieht nie von selbst:
 * Nach einem versehentlich falschen Ordner wäre sonst alles leer.
 */
class ForgetMissingAction
{
    private const EXPLANATION = 'Tonregal löscht dabei keine Datei. Taucht ein Projekt wieder auf, liest der nächste Scan Status, Notiz und Kommentare daraus wieder ein. Gibt es das Projekt nirgends mehr, sind sie weg.';

    public static function one(string $name): Action
    {
        return self::action($name)
            ->label('Aus der Liste nehmen')
            ->visible(fn (Project $record): bool => $record->isMissing())
            ->modalHeading(fn (Project $record): string => '„'.$record->name.'“ aus der Liste nehmen?')
            ->action(function (Project $record, ListProjects $livewire): void {
                // Inzwischen kann ein Scan es wiedergefunden haben.
                if ($record->refresh()->isMissing()) {
                    $record->forget();
                }

                $livewire->refreshAfterForgetting();
            });
    }

    public static function all(string $name): Action
    {
        return self::action($name)
            ->label('Alle aus der Liste nehmen')
            ->visible(fn (ListProjects $livewire): bool => $livewire->activeTab === 'verschwunden')
            ->modalHeading('Alle verschwundenen aus der Liste nehmen?')
            ->action(function (ListProjects $livewire): void {
                $missing = Project::whereNotNull('missing_since')->get();
                $missing->each(fn (Project $project) => $project->forget());

                Notification::make()
                    ->title($missing->count() === 1 ? 'Ein Projekt aus der Liste genommen' : $missing->count().' Projekte aus der Liste genommen')
                    ->success()
                    ->send();

                $livewire->refreshAfterForgetting();
            });
    }

    private static function action(string $name): Action
    {
        return Action::make($name)
            ->icon('heroicon-o-x-circle')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(self::EXPLANATION)
            ->modalSubmitActionLabel('Aus der Liste nehmen')
            ->extraModalWindowAttributes(['class' => 'ac-modal']);
    }
}
