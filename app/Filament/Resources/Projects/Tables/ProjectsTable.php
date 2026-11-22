<?php

namespace App\Filament\Resources\Projects\Tables;

use App\Models\Project;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ProjectsTable
{
    /**
     * @var array<string, string>
     */
    public const STATES = [
        'bounce' => 'bouncen',
        'material' => 'Material',
        'archiv' => 'Archiv',
        'weg' => 'weg',
    ];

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

                    SelectColumn::make('status')
                        ->label('Entscheidung')
                        ->options(self::STATES)
                        ->placeholder('offen')
                        ->selectablePlaceholder(),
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

                SelectFilter::make('status')
                    ->label('Entscheidung')
                    ->options(self::STATES)
                    ->placeholder('alle'),

                TernaryFilter::make('offen')
                    ->label('noch offen')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNull('status'),
                        false: fn (Builder $q) => $q->whereNotNull('status'),
                        blank: fn (Builder $q) => $q,
                    ),

                TernaryFilter::make('working_user_id')
                    ->label('in Arbeit')
                    ->nullable()
                    ->attribute('working_user_id'),

                TernaryFilter::make('family')
                    ->label('in Variantengruppe')
                    ->nullable()
                    ->attribute('family'),

                TernaryFilter::make('bounce')
                    ->label('Bounce vorhanden')
                    ->nullable()
                    ->attribute('bounce'),

                TernaryFilter::make('missing_since')
                    ->label('verschwunden')
                    ->nullable()
                    ->attribute('missing_since')
                    ->default(null),
            ])
            ->recordActions([
                ViewAction::make()->label('Details')->modalHeading(fn (Project $record): string => $record->name),

                Action::make('work')
                    ->label('In Arbeit nehmen')
                    ->icon('heroicon-o-play-circle')
                    ->visible(fn (Project $record): bool => ! $record->isBeingWorkedOn())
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
                    ->modalHeading('Das hat gerade jemand anderes in Arbeit')
                    ->modalDescription(fn (Project $record): string => $record->workingUser?->name
                        .' sitzt seit '.$record->working_since?->diffForHumans().' daran. Trotzdem übernehmen?')
                    ->modalSubmitActionLabel('Übernehmen')
                    ->action(fn (Project $record) => $record->update([
                        'working_user_id' => auth()->id(),
                        'working_since' => now(),
                        'working_source' => 'manual',
                    ])),

                ActionGroup::make([
                    Action::make('open_in_logic')
                        ->label('In Logic öffnen')
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->visible(fn (Project $record): bool => $record->missing_since === null)
                        ->url(fn (Project $record): string => 'logicarchive://open?path='
                            .rawurlencode($record->rel_path)),

                    Action::make('note')
                        ->label('Notiz')
                        ->icon('heroicon-o-pencil-square')
                        ->modalWidth('lg')
                        ->fillForm(fn (Project $record): array => ['note' => $record->note])
                        ->schema([
                            Textarea::make('note')
                                ->label('Notiz')
                                ->rows(5)
                                ->placeholder('Was ist das, was fehlt, was wolltest du damit?'),
                        ])
                        ->action(fn (Project $record, array $data) => $record->update(['note' => $data['note'] ?: null])),

                    Action::make('comment')
                        ->label('Kommentar')
                        ->icon('heroicon-o-chat-bubble-left-right')
                        ->modalWidth('lg')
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
            ->recordAction('view')
            ->toolbarActions([
                BulkActionGroup::make([
                    ...collect(self::STATES)->map(fn (string $label, string $key): BulkAction => BulkAction::make("set_{$key}")
                        ->label("auf „{$label}“ setzen")
                        ->icon('heroicon-o-tag')
                        ->action(fn (Collection $records) => $records->each->update(['status' => $key]))
                        ->deselectRecordsAfterCompletion())->values()->all(),

                    BulkAction::make('clear_status')
                        ->label('Entscheidung zurücknehmen')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->action(fn (Collection $records) => $records->each->update(['status' => null]))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->emptyStateHeading('Keine Projekte')
            ->emptyStateDescription('Lauf einmal archive:scan, dann steht hier das Archiv.');
    }
}
