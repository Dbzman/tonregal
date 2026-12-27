<?php

namespace App\Providers;

use App\Support\MainWindow;
use App\Support\StatusMenu;
use Native\Desktop\Contracts\ProvidesPhpIni;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    public function boot(): void
    {
        app(MainWindow::class)->open();
        app(StatusMenu::class)->start();
    }

    /**
     * Das erste Einlesen eines großen Ordners dauert länger als üblich.
     *
     * @return array<string, string>
     */
    public function phpIni(): array
    {
        return ['max_execution_time' => '0'];
    }
}
