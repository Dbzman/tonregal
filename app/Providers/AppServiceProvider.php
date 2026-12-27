<?php

namespace App\Providers;

use App\Models\Activity;
use App\Models\Project;
use App\Observers\ActivityObserver;
use App\Observers\ProjectObserver;
use Carbon\CarbonImmutable;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Carbon;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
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
