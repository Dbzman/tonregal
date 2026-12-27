<?php

namespace App\Providers;

use App\Models\Activity;
use App\Models\Project;
use App\Observers\ActivityObserver;
use App\Observers\ProjectObserver;
use App\Support\LiveStatus;
use App\Support\LocalSetup;
use App\Support\MainWindow;
use App\Support\StatusMenu;
use Carbon\CarbonImmutable;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Native\Desktop\Events\Menu\MenuItemClicked;
use Native\Desktop\Events\Windows\WindowClosed;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Je Aufruf einmal lesen, sonst liest jede Karte die Dateien neu.
        $this->app->scoped(LiveStatus::class);
    }

    public function boot(): void
    {
        if (LocalSetup::active()) {
            app(LocalSetup::class)->apply();
        }

        Event::listen(fn (MenuItemClicked $event) => app(StatusMenu::class)->clicked($event));
        Event::listen(fn (WindowClosed $event) => app(MainWindow::class)->closed($event->id));

        Project::observe(ProjectObserver::class);
        Activity::observe(ActivityObserver::class);

        Carbon::setLocale('de');
        CarbonImmutable::setLocale('de');

        FilamentTimezone::set(config('app.display_timezone'));

        FilamentAsset::register([
            Css::make('archive', asset('css/archive.css').'?v='.filemtime(public_path('css/archive.css'))),
        ]);
    }
}
