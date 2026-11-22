<?php

namespace App\Filament\Resources\Devices;

use App\Models\Device;
use Filament\Actions\DeleteAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DevicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Rechner')->searchable(),

                TextColumn::make('user.name')->label('meldet als')->searchable(),

                IconColumn::make('alive')
                    ->label('aktiv')
                    ->boolean()
                    ->state(fn (Device $record): bool => $record->isAlive()),

                TextColumn::make('last_seen_at')
                    ->label('zuletzt gemeldet')
                    ->since()
                    ->placeholder('noch nie'),

                TextColumn::make('syncthing_device')
                    ->label('Syncthing-ID')
                    ->placeholder('–')
                    ->fontFamily('mono')
                    ->toggleable(),

                TextColumn::make('created_at')->label('verbunden')->date('d.m.Y')->toggleable(),
            ])
            ->defaultSort('last_seen_at', 'desc')
            ->recordActions([
                DeleteAction::make()
                    ->label('Zugang entziehen')
                    ->modalHeading('Zugang entziehen')
                    ->modalDescription('Der Rechner kann danach nichts mehr melden, bis er neu verbunden wird.'),
            ])
            ->emptyStateHeading('Noch kein Rechner verbunden')
            ->emptyStateDescription('Auf dem Rechner "logicarchive-agent.sh pair" ausführen.');
    }
}
