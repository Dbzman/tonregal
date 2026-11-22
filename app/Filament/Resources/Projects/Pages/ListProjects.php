<?php

namespace App\Filament\Resources\Projects\Pages;

use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Widgets\ArchiveStatus;
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Support\Facades\Artisan;

class ListProjects extends ListRecords
{
    protected static string $resource = ProjectResource::class;

    public function getTitle(): string
    {
        return 'Logic-Archiv';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('scan')
                ->label('Jetzt scannen')
                ->icon('heroicon-o-arrow-path')
                ->action(function (): void {
                    Artisan::call('archive:scan');

                    Notification::make()
                        ->title('Scan durch')
                        ->body('Der Ordner wurde eingelesen.')
                        ->success()
                        ->send();
                }),
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $inArbeit = Project::whereNotNull('working_user_id')->count();
        $verschwunden = Project::whereNotNull('missing_since')->count();

        return [
            'alle' => Tab::make('Alle'),

            'arbeit' => Tab::make('In Arbeit')
                ->badge($inArbeit ?: null)
                ->badgeColor('success')
                ->modifyQueryUsing(fn ($query) => $query->whereNotNull('working_user_id')),

            'offen' => Tab::make('Noch offen')
                ->badge(Project::whereNull('status')->whereNull('missing_since')->count() ?: null)
                ->modifyQueryUsing(fn ($query) => $query->whereNull('status')->whereNull('missing_since')),

            'entschieden' => Tab::make('Entschieden')
                ->modifyQueryUsing(fn ($query) => $query->whereNotNull('status')),

            'verschwunden' => Tab::make('Verschwunden')
                ->badge($verschwunden ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn ($query) => $query->whereNotNull('missing_since')),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            ArchiveStatus::class,
        ];
    }
}
