<?php

namespace App\Filament\Resources\Projects\Schemas;

use App\Filament\Actions\CreateBounceAction;
use App\Filament\Actions\OpenInLogicAction;
use App\Filament\Actions\ShowInFinderAction;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Activity;
use App\Models\Project;
use App\Support\LocalSetup;
use App\Support\ProjectFile;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class ProjectInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components(self::components());
    }

    /**
     * Entscheidung und Notiz speichern sofort, ohne eigenen Knopf.
     *
     * @return array<int, Component>
     */
    public static function components(): array
    {
        return [
            ViewEntry::make('kopf')
                ->hiddenLabel()
                ->view('filament.infolists.project-head')
                ->columnSpanFull(),

            TextEntry::make('working')
                ->label('Gerade geöffnet')
                ->visible(fn (Project $record): bool => LocalSetup::active() ? $record->occupancy() !== [] : $record->isBeingWorkedOn())
                ->state(fn (Project $record): string => LocalSetup::active() ? implode(' ', $record->occupancy()) : $record->workingUser?->name
                    .($record->working_source === 'agent' ? ' — in Logic offen' : ' — hat sich eingetragen')
                    .', seit '.$record->working_since?->diffForHumans())
                ->badge()
                ->color('success')
                ->columnSpanFull(),

            Actions::make([
                OpenInLogicAction::make('open'),
                CreateBounceAction::make('createBounce'),
                ShowInFinderAction::make('showInFinder'),
            ])->columnSpanFull(),

            ToggleButtons::make('status')
                ->label('Entscheidung')
                ->options(['offen' => 'offen', ...Project::STATES])
                ->inline()
                ->extraAttributes(fn (Project $record): array => ['class' => 'ac-choice', 'style' => '--ac-state:'.$record->stateColor()])
                ->live()
                ->afterStateUpdated(function (string $state, Project $record, ListProjects $livewire): void {
                    $record->update(['status' => array_key_exists($state, Project::STATES) ? $state : null]);
                    $livewire->refreshAfterDecision();
                })
                ->columnSpanFull(),

            Textarea::make('note')
                ->label('Notiz')
                ->rows(3)
                ->placeholder('Was ist das, was fehlt, was wolltest du damit?')
                ->live(debounce: 600)
                ->afterStateUpdated(fn (?string $state, Project $record): bool => $record->update(['note' => $state ?: null]))
                ->columnSpanFull(),

            ViewEntry::make('kommentare')
                ->hiddenLabel()
                ->view('filament.infolists.comments')
                ->registerActions([self::editComment(), self::removeComment()])
                ->columnSpanFull(),

            Textarea::make('comment')
                ->label('Neuer Kommentar')
                ->hiddenLabel()
                ->rows(2)
                ->maxLength(5000)
                ->placeholder('Was fällt dir dazu ein?')
                ->columnSpanFull(),

            Actions::make([
                Action::make('addComment')
                    ->label('Kommentieren')
                    ->icon('heroicon-m-chat-bubble-left')
                    ->color('gray')
                    ->action(function (Get $schemaGet, Set $schemaSet, Project $record, ListProjects $livewire): void {
                        $body = trim((string) $schemaGet('comment'));

                        if ($body === '') {
                            return;
                        }

                        $record->comment(Str::limit($body, 5000, ''), auth()->user());
                        $schemaSet('comment', null);
                        $livewire->showNews();
                    }),
            ])->columnSpanFull(),

            TextEntry::make('rel_path')
                ->label('Pfad')
                ->copyable()
                ->copyMessage('Pfad kopiert')
                ->columnSpanFull(),

            Grid::make(['default' => 2, 'md' => 4])->extraAttributes(['class' => 'ac-facts'])->schema([
                TextEntry::make('started_at')->label('angefangen')->date('d.m.Y')->placeholder('–'),
                TextEntry::make('saved_at')->label('zuletzt gespeichert')->dateTime('d.m.Y H:i')->placeholder('–'),
                TextEntry::make('tracks')->label('Spuren')->placeholder('–'),
                TextEntry::make('audio_count')->label('Takes')
                    ->formatStateUsing(fn (int $state, Project $record): string => $record->unused_count
                        ? "{$state} ({$record->unused_count} unbenutzt)"
                        : (string) $state),
                TextEntry::make('bpm')->label('Tempo')->suffix(' bpm')->placeholder('–'),
                TextEntry::make('song_key')->label('Tonart')->placeholder('–'),
                TextEntry::make('signature')->label('Takt')->placeholder('–'),
                TextEntry::make('size_bytes')->label('Größe')
                    ->formatStateUsing(fn (Project $record): string => $record->sizeForHumans()),
                TextEntry::make('logic_version')->label('Logic')->placeholder('–'),
                TextEntry::make('alternatives')->label('Alternatives'),
                TextEntry::make('backups')->label('Backups'),
                TextEntry::make('family_bytes')->label('Gruppe')
                    ->formatStateUsing(fn (Project $record): string => $record->family
                        ? number_format(($record->family_bytes ?? 0) / 1_000_000_000, 1, ',', '.').' GB'
                        : '–'),
                TextEntry::make('missing_since')->label('verschwunden')
                    ->dateTime('d.m.Y')
                    ->visible(fn (Project $record): bool => $record->isMissing()),
            ]),

            TextEntry::make('alternatives_list')
                ->label('Alternatives')
                ->visible(fn (Project $record): bool => count($record->alternative_names ?? []) > 1)
                ->state(fn (Project $record): string => implode(' · ', $record->alternative_names ?? []))
                ->columnSpanFull(),

            ViewEntry::make('bounce')
                ->hiddenLabel()
                ->view('filament.infolists.bounce-player')
                ->visible(fn (Project $record): bool => $record->bounce !== null)
                ->columnSpanFull(),

            ViewEntry::make('verlauf')
                ->hiddenLabel()
                ->view('filament.infolists.timeline')
                ->columnSpanFull(),
        ];
    }

    private static function editComment(): Action
    {
        return Action::make('editComment')
            ->label('Bearbeiten')
            ->link()
            ->size('xs')
            ->color('gray')
            ->modalHeading('Kommentar bearbeiten')
            ->modalWidth('lg')
            ->extraModalWindowAttributes(['class' => 'ac-modal'])
            ->modalSubmitActionLabel('Speichern')
            ->fillForm(fn (Project $record, array $arguments): array => ['body' => self::ownComment($record, $arguments)?->body])
            ->schema([
                Textarea::make('body')->label('Kommentar')->hiddenLabel()->required()->maxLength(5000)->rows(4),
            ])
            ->action(function (Project $record, array $arguments, array $data, ListProjects $livewire): void {
                $comment = self::ownComment($record, $arguments);
                $body = trim($data['body']);

                if ($comment !== null && $body !== '' && $body !== $comment->body) {
                    app(ProjectFile::class)->editComment($comment, $body);
                    $livewire->showNews();
                }
            });
    }

    private static function removeComment(): Action
    {
        return Action::make('removeComment')
            ->label('Löschen')
            ->link()
            ->size('xs')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Kommentar löschen?')
            ->modalDescription(fn (Project $record, array $arguments): string => '„'.Str::limit((string) self::ownComment($record, $arguments)?->body, 120).'“ verschwindet auch beim anderen.')
            ->modalSubmitActionLabel('Löschen')
            ->extraModalWindowAttributes(['class' => 'ac-modal'])
            ->action(function (Project $record, array $arguments, ListProjects $livewire): void {
                $comment = self::ownComment($record, $arguments);

                if ($comment !== null) {
                    app(ProjectFile::class)->removeComment($comment);
                    $livewire->showNews();
                }
            });
    }

    /**
     * Die Nummer kommt aus dem Browser, deshalb zählt nur, was in diesem
     * Projekt steht und dem Angemeldeten gehört.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function ownComment(Project $project, array $arguments): ?Activity
    {
        return $project->comments()->where('user_id', auth()->id())->whereKey($arguments['comment'] ?? null)->first();
    }
}
