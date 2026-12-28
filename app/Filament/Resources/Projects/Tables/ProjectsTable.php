<?php

namespace App\Filament\Resources\Projects\Tables;

use App\Filament\Actions\OpenInLogicAction;
use App\Filament\Pages\BounceMany;
use App\Filament\Pages\Cleanup;
use App\Filament\Resources\Projects\Schemas\ProjectInfolist;
use App\Models\Project;
use App\Support\LiveStatus;
use App\Support\LocalSetup;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;

class ProjectsTable
{
    /**
     * Spalten, die nur für die Sortierauswahl existieren.
     *
     * @param  array<string, string>  $columns
     * @return array<int, TextColumn>
     */
    private static function sortOnly(array $columns): array
    {
        return collect($columns)
            ->map(fn (string $label, string $name): TextColumn => TextColumn::make($name)
                ->label($label)
                ->sortable()
                ->extraAttributes(['class' => 'ac-sort-only']))
            ->values()
            ->all();
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                Stack::make([
                    ViewColumn::make('card')
                        ->view('filament.tables.columns.project-card')
                        ->searchable(query: fn (Builder $query, string $search): Builder => $query
                            ->where(fn (Builder $q) => $q
                                ->where('name', 'like', "%{$search}%")
                                ->orWhere('rel_path', 'like', "%{$search}%")
                                ->orWhere('song_key', 'like', "%{$search}%")
                                ->orWhere('note', 'like', "%{$search}%"))),

                    // Nur damit sie in der Sortierauswahl auftauchen; in der
                    // Kachel stehen die Werte schon.
                    ...self::sortOnly([
                        'saved_at' => 'gespeichert',
                        'size_bytes' => 'Größe',
                        'tracks' => 'Spuren',
                        'audio_count' => 'Takes',
                        'name' => 'Name',
                    ]),
                ]),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('workingUser')->withCount([
                'activities as comments_count' => fn (Builder $q) => $q->where('kind', 'comment'),
            ]))
            ->contentGrid(['md' => 2, 'lg' => 3, 'xl' => 4, '2xl' => 5])
            ->defaultSort('saved_at', 'desc')
            ->paginated([24, 48, 96, 'all'])
            ->defaultPaginationPageOption(24)
            ->filters([
                SelectFilter::make('category')
                    ->label('Reifegrad')
                    ->multiple()
                    ->options([
                        'ausgebaut' => 'ausgebaut',
                        'angefangen' => 'angefangen',
                        'schnipsel' => 'Schnipsel',
                        'skizze' => 'Skizze',
                    ]),

                SelectFilter::make('folder')
                    ->label('Ordner')
                    ->options(fn (): array => Project::query()
                        ->distinct()->orderBy('folder')->pluck('folder', 'folder')->all())
                    ->searchable(),

                TernaryFilter::make('family')
                    ->label('in Variantengruppe')
                    ->nullable()
                    ->attribute('family'),

                TernaryFilter::make('bounce')
                    ->label('Bounce vorhanden')
                    ->nullable()
                    ->attribute('bounce'),
            ])
            ->recordActions([
                OpenInLogicAction::make('open_in_logic')
                    ->button()
                    ->size('sm'),

                ActionGroup::make([
                    Action::make('details')
                        ->label('Details und Notiz')
                        ->icon('heroicon-o-eye')
                        ->modalWidth('3xl')
                        ->extraModalWindowAttributes(['class' => 'ac-modal ac-modal-project'])
                        ->modalHeading(fn (Project $record): string => $record->name)
                        ->fillForm(fn (Project $record): array => [
                            'status' => $record->status ?? 'offen',
                            'note' => $record->note,
                        ])
                        ->schema(ProjectInfolist::components())
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Schließen'),

                    Action::make('work')
                        ->label('Für mich reservieren')
                        ->icon('heroicon-o-play-circle')
                        ->visible(fn (Project $record): bool => ! $record->isBeingWorkedOn())
                        ->requiresConfirmation()
                        ->modalHidden(fn (Project $record): bool => ! LocalSetup::active() || app(LiveStatus::class)->others($record) === [])
                        ->modalHeading('Das hat gerade jemand anderes')
                        ->modalDescription(fn (Project $record): string => implode(' ', $record->occupancy(others: true)).' Trotzdem reservieren?')
                        ->modalSubmitActionLabel('Reservieren')
                        ->action(fn (Project $record) => $record->update([
                            'working_user_id' => auth()->id(),
                            'working_since' => now(),
                            'working_source' => 'manual',
                        ])),

                    Action::make('work_done')
                        ->label('Freigeben')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        // Bei einer Agentensperre hat Freigeben keinen Sinn: Solange
                        // Logic das Projekt offen hat, kommt sie sofort zurück.
                        ->visible(fn (Project $record): bool => $record->working_user_id === auth()->id()
                            && $record->working_source !== 'agent')
                        ->action(fn (Project $record) => $record->update([
                            'working_user_id' => null,
                            'working_since' => null,
                            'working_source' => null,
                        ])),

                    Action::make('work_take')
                        ->label('Übernehmen')
                        ->icon('heroicon-o-hand-raised')
                        ->color('warning')
                        ->visible(fn (Project $record): bool => $record->isBeingWorkedOn()
                            && $record->working_user_id !== auth()->id())
                        ->requiresConfirmation()
                        ->modalHeading('Das hat gerade jemand anderes')
                        ->modalDescription(fn (Project $record): string => $record->workingUser?->name
                            .' sitzt seit '.$record->working_since?->diffForHumans().' daran. Trotzdem übernehmen?')
                        ->modalSubmitActionLabel('Übernehmen')
                        ->action(fn (Project $record) => $record->update([
                            'working_user_id' => auth()->id(),
                            'working_since' => now(),
                            'working_source' => 'manual',
                        ])),

                    Action::make('comment')
                        ->label('Kommentar')
                        ->icon('heroicon-o-chat-bubble-left-right')
                        ->modalWidth('lg')
                        ->extraModalWindowAttributes(['class' => 'ac-modal'])
                        ->modalSubmitActionLabel('Abschicken')
                        ->schema([
                            Textarea::make('body')
                                ->label('Kommentar')
                                ->required()
                                ->rows(4)
                                ->placeholder('Was fällt dir dazu ein?'),
                        ])
                        ->action(function (Project $record, array $data): void {
                            $record->activities()->create([
                                'user_id' => auth()->id(),
                                'kind' => 'comment',
                                'source' => 'app',
                                'body' => $data['body'],
                            ]);
                        }),
                ])
                    ->label('Mehr')
                    ->icon('heroicon-m-ellipsis-horizontal'),
            ])
            ->recordAction(null)
            ->toolbarActions([
                Action::make('cleanup')
                    ->label('Aufräumen')
                    ->icon('heroicon-o-sparkles')
                    ->color('gray')
                    ->url(fn (): string => Cleanup::getUrl()),
                Action::make('bounceMany')
                    ->label('Bouncen')
                    ->icon('heroicon-o-musical-note')
                    ->color('gray')
                    ->visible(fn (): bool => LocalSetup::active())
                    ->url(fn (): string => BounceMany::getUrl()),
                Action::make('scan')
                    ->label('Jetzt scannen')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->action(function (): void {
                        Artisan::call('archive:scan');

                        Notification::make()
                            ->title('Scan durch')
                            ->body('Der Ordner wurde eingelesen.')
                            ->success()
                            ->send();
                    }),
            ])
            ->emptyStateHeading('Keine Projekte')
            ->emptyStateDescription('Hier ist gerade nichts. Unter „Alle“ stehen sämtliche Projekte.');
    }
}
