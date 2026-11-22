<?php

namespace App\Filament\Resources\Projects\Schemas;

use App\Models\Project;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;

class ProjectInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                ImageEntry::make('shot')
                    ->hiddenLabel()
                    ->disk('public')
                    ->visible(fn (Project $record): bool => $record->shot !== null)
                    ->extraImgAttributes(['style' => 'width:100%;height:auto;border-radius:8px'])
                    ->columnSpanFull(),

                TextEntry::make('working')
                    ->label('In Arbeit')
                    ->visible(fn (Project $record): bool => $record->isBeingWorkedOn())
                    ->state(fn (Project $record): string => $record->workingUser?->name
                        .($record->working_source === 'agent' ? ' — in Logic offen' : ' — hat sich eingetragen')
                        .', seit '.$record->working_since?->diffForHumans())
                    ->badge()
                    ->color('success')
                    ->columnSpanFull(),

                TextEntry::make('rel_path')
                    ->label('Pfad')
                    ->copyable()
                    ->copyMessage('Pfad kopiert')
                    ->columnSpanFull(),

                Grid::make(['default' => 2, 'md' => 4])->schema([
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
                        ->dateTime('d.m.Y')->placeholder('nein'),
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

                TextEntry::make('note')
                    ->label('Notiz')
                    ->placeholder('keine')
                    ->columnSpanFull(),

                ViewEntry::make('verlauf')
                    ->hiddenLabel()
                    ->view('filament.infolists.timeline')
                    ->columnSpanFull(),
            ]);
    }
}
