<?php

namespace App\Filament\Resources\Projects\Schemas;

use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;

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
                ->visible(fn (Project $record): bool => $record->isBeingWorkedOn())
                ->state(fn (Project $record): string => $record->workingUser?->name
                    .($record->working_source === 'agent' ? ' — in Logic offen' : ' — hat sich eingetragen')
                    .', seit '.$record->working_since?->diffForHumans())
                ->badge()
                ->color('success')
                ->columnSpanFull(),

            Actions::make([
                Action::make('open')
                    ->label('In Logic öffnen')
                    ->icon('heroicon-m-play')
                    ->color('gray')
                    ->extraAttributes(['class' => 'ac-play'])
                    ->visible(fn (Project $record): bool => ! $record->isMissing())
                    ->url(fn (Project $record): string => $record->openUrl()),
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
}
