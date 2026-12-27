<?php

namespace App\Support;

use Native\Desktop\Facades\Dock;
use Native\Desktop\Facades\Window;

/**
 * Das eine Fenster von Tonregal. Ist es zu, läuft das Programm in der
 * Menüleiste weiter und verschwindet aus dem Dock.
 */
class MainWindow
{
    public const ID = 'main';

    public function open(): void
    {
        Dock::show();

        Window::open(self::ID)
            ->title('Tonregal')
            ->url(url('/admin'))
            ->width(1400)
            ->height(900)
            ->minWidth(900)
            ->minHeight(600)
            ->backgroundColor('#1c1d1f')
            // Die Knöpfe sitzen in der eigenen Leiste, siehe .ac-native in archive.css.
            ->titleBarHidden()
            ->trafficLightPosition(20, 25)
            ->showDevTools(false)
            ->rememberState();
    }

    public function closed(string $id): void
    {
        if ($id === self::ID) {
            Dock::hide();
        }
    }
}
