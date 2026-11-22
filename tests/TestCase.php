<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Sicherung gegen einen teuren Fehler: Ist die Konfiguration
     * zwischengespeichert, greifen die Werte aus der phpunit.xml nicht mehr,
     * und RefreshDatabase räumt die echte Datenbank leer.
     *
     * Der Haken sitzt bewusst hier und nicht in setUp(): setUpTraits() läuft,
     * nachdem die Anwendung steht, aber bevor RefreshDatabase die Datenbank
     * anfasst.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits(): array
    {
        $connection = config('database.default');
        $database = config("database.connections.{$connection}.database");

        if ($database !== ':memory:') {
            $this->fail(
                'Die Tests zeigen auf '.$database.' statt auf :memory:. '
                .'Vermutlich ist die Konfiguration zwischengespeichert — erst '
                .'"php artisan config:clear" ausführen.'
            );
        }

        return parent::setUpTraits();
    }
}
