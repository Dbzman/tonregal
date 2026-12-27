<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\ChooseUser;
use App\Filament\Pages\PairDevice;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Widgets\ArchiveStatus;
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Auth\Pages\Login;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('Logic-Archiv')
            ->login(config('archive.simple_login') ? ChooseUser::class : Login::class)
            ->colors([
                'primary' => Color::hex(Project::STATE_COLORS['fertig']),
                ...collect(Project::STATE_COLORS)
                    ->mapWithKeys(fn (string $hex, string $state): array => ["state-{$state}" => Color::hex($hex)])
                    ->all(),
            ])
            // Dunkel wie Logic, damit die Fensterbilder nicht aus einer weißen
            // Seite herausstechen.
            ->darkMode(isForced: true)
            ->userMenuItems([
                Action::make('devices')
                    ->label('Rechner')
                    ->icon('heroicon-o-computer-desktop')
                    ->url(fn (): string => DeviceResource::getUrl()),
                Action::make('pair')
                    ->label('Rechner verbinden')
                    ->icon('heroicon-o-link')
                    ->url(fn (): string => PairDevice::getUrl()),
            ])
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                fn (): string => Blade::render("@livewire('".ArchiveStatus::class."')"),
            )
            ->maxContentWidth(Width::Full)
            ->topNavigation()
            ->breadcrumbs(false)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
