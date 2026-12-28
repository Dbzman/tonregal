<?php

namespace App\Filament\Pages\Auth;

use App\Support\LocalSetup;
use App\Support\StatusMenu;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Artisan;
use Native\Desktop\Dialog;
use Native\Desktop\Facades\App;

/**
 * Erster Start des eigenständigen Programms, später auch zum Ändern.
 */
class SetUp extends SimplePage
{
    protected string $view = 'filament.pages.auth.set-up';

    public string $name = '';

    public string $root = '';

    public string $live = '';

    public bool $autostart = false;

    public bool $isFirstStart = true;

    public function mount(LocalSetup $setup): void
    {
        abort_unless(LocalSetup::active(), 404);

        $this->name = $setup->name() ?? '';
        $this->root = $setup->root() ?? '';
        $this->live = $setup->live() ?? '';
        $this->autostart = App::openAtLogin();
        $this->isFirstStart = ! $setup->complete();
    }

    public function getTitle(): string|Htmlable
    {
        return $this->isFirstStart ? 'Einrichten' : 'Einstellungen';
    }

    public function getHeading(): string|Htmlable
    {
        return $this->isFirstStart ? 'Wo liegt deine Musik?' : 'Einstellungen';
    }

    public function getSubHeading(): string|Htmlable|null
    {
        return 'Der Name steht später an deinen Entscheidungen und Notizen.';
    }

    public function chooseFolder(): void
    {
        $this->root = $this->choose('Ordner mit deinen Logic-Projekten') ?? $this->root;
        $this->resetErrorBag('root');
    }

    public function chooseLiveFolder(): void
    {
        $this->live = $this->choose('Gemeinsamer Ordner für den Live-Status') ?? $this->live;
        $this->resetErrorBag('live');
    }

    public function forgetLiveFolder(): void
    {
        $this->live = '';
        $this->resetErrorBag('live');
    }

    private function choose(string $title): ?string
    {
        $chosen = app(Dialog::class)
            ->title($title)
            ->button('Auswählen')
            ->properties(['openDirectory', 'createDirectory'])
            ->open();

        return is_string($chosen) && $chosen !== '' ? $chosen : null;
    }

    /**
     * Im Archiv würde jede Meldung dessen Platten wecken.
     */
    private function isInsideArchive(string $folder): bool
    {
        return str_starts_with((realpath($folder) ?: $folder).'/', (realpath($this->root) ?: $this->root).'/');
    }

    public function save(LocalSetup $setup): void
    {
        abort_unless(LocalSetup::active(), 403);

        $this->validate([
            'name' => ['required', 'string', 'max:60'],
            'root' => ['required', fn (string $attribute, mixed $value, callable $fail) => is_dir($value) ?: $fail('Diesen Ordner gibt es nicht.')],
            'live' => ['nullable', function (string $attribute, mixed $value, callable $fail): void {
                if (! is_dir($value)) {
                    $fail('Diesen Ordner gibt es nicht.');
                } elseif ($this->isInsideArchive($value)) {
                    $fail('Nimm einen Ordner außerhalb deiner Logic-Projekte. Sonst laufen bei jeder Meldung die Platten an.');
                }
            }],
        ], [
            'name.required' => 'Bitte trag deinen Namen ein.',
            'root.required' => 'Bitte wähl einen Ordner aus.',
        ]);

        $setup->save($this->name, $this->root, $this->live);

        if ($this->autostart !== App::openAtLogin() && ! app(StatusMenu::class)->setAutostart($this->autostart)) {
            Notification::make()
                ->title($this->autostart ? 'Tonregal startet noch nicht beim Anmelden' : 'Tonregal startet weiter beim Anmelden')
                ->body('macOS hat die Änderung nicht übernommen. Du findest sie in den Systemeinstellungen unter „Anmeldeobjekte“.')
                ->warning()
                ->persistent()
                ->send();
        }

        Artisan::call('archive:scan');

        $this->redirect(Filament::getUrl() ?? '/admin', navigate: false);
    }
}
