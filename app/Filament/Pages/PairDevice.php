<?php

namespace App\Filament\Pages;

use App\Models\Device;
use App\Models\DevicePairing;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

class PairDevice extends Page
{
    protected string $view = 'filament.pages.pair-device';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static ?string $navigationLabel = 'Rechner verbinden';

    protected static ?int $navigationSort = 95;

    protected static ?string $slug = 'pair';

    public string $code = '';

    public function mount(): void
    {
        $this->code = strtoupper(trim((string) request('code')));
    }

    public function getTitle(): string|Htmlable
    {
        return 'Rechner verbinden';
    }

    public function confirm(): void
    {
        $pairing = DevicePairing::where('code', strtoupper(trim($this->code)))->first();

        if ($pairing === null || ! $pairing->isOpen()) {
            Notification::make()
                ->title('Der Code passt nicht')
                ->body($pairing?->isExpired()
                    ? 'Der Code ist abgelaufen. Starte die Verbindung auf dem Rechner neu.'
                    : 'Kein offener Code mit dieser Nummer.')
                ->danger()
                ->send();

            return;
        }

        $token = Device::newToken();

        $device = Device::create([
            'user_id' => auth()->id(),
            'name' => $pairing->name,
            'platform' => $pairing->platform,
            'token_hash' => Device::hashToken($token),
        ]);

        $pairing->forceFill([
            'user_id' => auth()->id(),
            'device_id' => $device->id,
            'token' => $token,
            'approved_at' => now(),
        ])->save();

        Notification::make()
            ->title($device->name.' ist verbunden')
            ->body('Der Rechner meldet ab jetzt als '.auth()->user()->name.'.')
            ->success()
            ->send();

        $this->code = '';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'offen' => DevicePairing::whereNull('approved_at')
                ->where('expires_at', '>', now())
                ->latest('id')
                ->get(),
        ];
    }
}
