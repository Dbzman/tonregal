<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Native\Desktop\Events\Menu\MenuItemClicked;
use Native\Desktop\Facades\App;
use Native\Desktop\Facades\Menu;
use Native\Desktop\Facades\MenuBar;
use Native\Desktop\Menu\Menu as NativeMenu;

/**
 * Das Symbol oben in der Menüleiste samt seinem Menü.
 */
class StatusMenu
{
    private const START = 'menueleiste.start';

    private const SHOWN = 'menueleiste.gezeigt';

    private const LABEL = 'menueleiste.warnung';

    private const SYNCTHING_KNOWN = 'syncthing.bekannt';

    public function __construct(private OpenInLogic $logic, private LiveStatus $live, private MainWindow $window, private SyncPause $pause, private LocalSetup $setup, private Updates $updates) {}

    /**
     * NativePHP meldet den Start auch, wenn jemand die laufende App erneut
     * öffnet. Ein zweites Symbol gäbe es dann, wenn wir es nochmal anlegten.
     */
    public function start(): void
    {
        $start = hash('sha256', (string) config('nativephp-internal.secret'));

        if (Cache::get(self::START) === $start) {
            $this->refresh();

            return;
        }

        $menu = $this->menu();

        MenuBar::create()
            ->tooltip('Tonregal')
            ->label($this->warning())
            ->showDockIcon()
            ->onlyShowContextMenu()
            ->withContextMenu($menu);

        Cache::forever(self::START, $start);
        Cache::forever(self::SHOWN, $this->fingerprint($menu));
        Cache::forever(self::LABEL, $this->warning());
    }

    /**
     * Tauscht das Menü nur bei Änderungen, damit es nicht unter der Maus wechselt.
     */
    public function refresh(bool $force = false): void
    {
        $menu = $this->menu();

        if ($force || Cache::get(self::SHOWN) !== $this->fingerprint($menu)) {
            MenuBar::contextMenu($menu);
            Cache::forever(self::SHOWN, $this->fingerprint($menu));
        }

        $warning = $this->warning();

        if (Cache::get(self::LABEL, '') !== $warning) {
            MenuBar::label($warning);
            Cache::forever(self::LABEL, $warning);
        }
    }

    /**
     * Steht neben dem Symbol, solange zwei dasselbe Projekt offen haben.
     */
    private function warning(): string
    {
        $collision = collect($this->live->collisions())->first();

        return $collision === null ? '' : ' Auch bei '.$collision['name'].' offen';
    }

    public function clicked(MenuItemClicked $event): void
    {
        match ($event->item['id'] ?? null) {
            'oeffnen', 'update' => $this->window->open(),
            'autostart' => $this->setAutostart((bool) ($event->item['checked'] ?? false)),
            'abgleich' => $this->setPausesSync((bool) ($event->item['checked'] ?? false)),
            default => null,
        };
    }

    private function setPausesSync(bool $on): void
    {
        $this->setup->setPausesSync($on);
        $this->pause->apply($this->live->withOpening($this->logic->projects()));
        $this->refresh(force: true);
    }

    /**
     * @return bool ob macOS die Einstellung wirklich übernommen hat
     */
    public function setAutostart(bool $on): bool
    {
        App::openAtLogin($on);

        // macOS kann ablehnen, der Haken soll dann nicht stehen bleiben.
        $this->refresh(force: true);

        return App::openAtLogin() === $on;
    }

    private function menu(): NativeMenu
    {
        $menu = Menu::make(
            Menu::label('Tonregal öffnen')->id('oeffnen'),
        );

        if ($update = $this->updates->available()) {
            $menu->add(Menu::label('Update auf '.$update['version'].' verfügbar …')->id('update'));
        }

        $menu->add(Menu::separator());

        $open = $this->logic->projects();
        $menu->add(Menu::label($open === [] ? 'Kein Projekt in Logic offen' : 'In Logic offen:')->disabled());

        foreach ($open as $path) {
            $menu->add(Menu::label('   '.basename($path, '.logicx'))->disabled());
        }

        foreach ($this->live->elsewhere() as $machine) {
            $menu->add(Menu::label(($machine['stale'] ? 'Zuletzt offen bei ' : 'Offen bei ').$machine['name'].':')->disabled());

            foreach ($machine['projects'] as $name) {
                $menu->add(Menu::label('   '.$name)->disabled());
            }
        }

        if ($this->live->folderIsMissing()) {
            $menu->add(Menu::label('Ordner für den Live-Status fehlt')->disabled());
        }

        $syncthing = $this->syncthing();
        $sync = $syncthing ? $this->pause->state() : null;

        if ($syncthing !== null) {
            $menu->add(Menu::label(match (true) {
                ! $syncthing => 'Syncthing läuft nicht',
                $sync === 'von-uns' => 'Syncthing pausiert, solange das Projekt offen ist',
                $sync === 'von-hand' => 'Syncthing von Hand pausiert',
                default => 'Syncthing läuft',
            })->disabled());
        }

        $menu->add(Menu::separator());

        if ($sync !== null) {
            $menu->add(Menu::checkbox('Syncthing pausieren, wenn ein Projekt offen ist', $this->setup->pausesSync())->id('abgleich'));
        }

        return $menu
            ->add(Menu::checkbox('Beim Anmelden starten', App::openAtLogin())->id('autostart'))
            ->add(Menu::separator())
            ->add(Menu::quit('Tonregal beenden'));
    }

    /**
     * Ob Syncthing antwortet, oder null, wenn es hier nie gesehen wurde. Der
     * Endpunkt ist offen, der API-Schlüssel wird nicht gebraucht.
     */
    private function syncthing(): ?bool
    {
        try {
            $running = Http::timeout(2)->get('http://127.0.0.1:8384/rest/noauth/health')->json('status') === 'OK';
        } catch (ConnectionException) {
            $running = false;
        }

        if ($running) {
            Cache::forever(self::SYNCTHING_KNOWN, true);
        }

        return $running || Cache::get(self::SYNCTHING_KNOWN) ? $running : null;
    }

    private function fingerprint(NativeMenu $menu): string
    {
        return hash('sha256', json_encode($menu, JSON_THROW_ON_ERROR));
    }
}
