<?php

use App\Support\ArchiveWatch;
use App\Support\LiveStatus;
use App\Support\LocalSetup;
use App\Support\OpenInLogic;
use App\Support\StatusMenu;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Vor dem Menü, damit es den neuen Stand zeigt.
Schedule::call(function (): void {
    app(LiveStatus::class)->publish(app(OpenInLogic::class)->projects());
    app(LiveStatus::class)->warnAboutCollisions();
})
    ->name('livestatus')
    ->everyMinute()
    ->when(fn (): bool => LocalSetup::active() && app(LocalSetup::class)->complete());

Schedule::call(fn () => app(StatusMenu::class)->refresh())
    ->name('menueleiste')
    ->everyMinute()
    ->when(fn (): bool => LocalSetup::active());

Schedule::call(fn () => app(ArchiveWatch::class)->run())
    ->name('waechter')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->when(fn (): bool => LocalSetup::active());
