<?php

use App\Support\ArchiveWatch;
use App\Support\BounceQueue;
use App\Support\Bounces;
use App\Support\LiveStatus;
use App\Support\LocalSetup;
use App\Support\OpenInLogic;
use App\Support\StatusMenu;
use App\Support\SyncPause;
use App\Support\Updates;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Vor dem Menü, damit es den neuen Stand zeigt.
Schedule::call(function (): void {
    $open = app(OpenInLogic::class)->projects();
    $live = app(LiveStatus::class);

    app(SyncPause::class)->apply($live->withOpening($open));
    $live->publish($open);
    $live->warnAboutCollisions();
})
    ->name('livestatus')
    ->everyMinute()
    ->when(fn (): bool => LocalSetup::active() && app(LocalSetup::class)->complete());

// Holt das Ergebnis auch ab, wenn das Fenster zu ist.
Schedule::call(function (): void {
    app(Bounces::class)->settle();
    app(Bounces::class)->recover();
    app(BounceQueue::class)->wake();
})
    ->name('bounces')
    ->everyMinute()
    ->when(fn (): bool => LocalSetup::active());

Schedule::call(fn () => app(Updates::class)->checkIfDue())
    ->name('updates')
    ->everyMinute()
    ->when(fn (): bool => LocalSetup::active());

Schedule::call(fn () => app(StatusMenu::class)->refresh())
    ->name('menueleiste')
    ->everyMinute()
    ->when(fn (): bool => LocalSetup::active());

Schedule::call(fn () => app(ArchiveWatch::class)->run())
    ->name('waechter')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->when(fn (): bool => LocalSetup::active());
