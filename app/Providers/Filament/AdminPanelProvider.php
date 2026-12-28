<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\ChooseUser;
use App\Filament\Pages\Auth\SetUp;
use App\Filament\Pages\PairDevice;
use App\Filament\Resources\Devices\DeviceResource;
use App\Filament\Widgets\AppUpdate;
use App\Filament\Widgets\ArchiveStatus;
use App\Filament\Widgets\BounceProgress;
use App\Http\Middleware\SignInLocalUser;
use App\Models\Project;
use App\Support\LocalSetup;
use App\Support\Updates;
use Filament\Actions\Action;
use Filament\Auth\Pages\Login;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Component;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('Tonregal')
            ->brandLogo(fn (): View => view('filament.brand'))
            ->brandLogoHeight('2rem')
            ->favicon(asset('logo.svg'))
            ->login(config('archive.simple_login') ? ChooseUser::class : Login::class)
            ->routes(fn () => Route::get('/einrichten', SetUp::class)->name('setup'))
            ->colors([
                'primary' => Color::hex(Project::STATE_COLORS['fertig']),
            ])
            // Dunkel wie Logic, damit die Fensterbilder nicht aus einer weißen
            // Seite herausstechen.
            ->darkMode(isForced: true)
            ->userMenuItems([
                Action::make('setup')
                    ->label('Name und Ordner')
                    ->icon('heroicon-o-folder-open')
                    ->visible(fn (): bool => LocalSetup::active())
                    ->url(fn (): string => route('filament.admin.setup')),
                Action::make('updates')
                    ->label('Nach Updates suchen')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (): bool => LocalSetup::active())
                    ->action(function (Component $livewire): void {
                        $updates = app(Updates::class);

                        if (! $updates->check()) {
                            Notification::make()->title('Updates sind gerade nicht erreichbar')->warning()->send();
                        } elseif ($updates->available() === null) {
                            Notification::make()->title('Tonregal ist aktuell')->body('Du hast Version '.$updates->current().'.')->success()->send();
                        }

                        $livewire->dispatch('update-checked');
                    }),
                Action::make('devices')
                    ->label('Rechner')
                    ->icon('heroicon-o-computer-desktop')
                    ->hidden(fn (): bool => LocalSetup::active())
                    ->url(fn (): string => DeviceResource::getUrl()),
                Action::make('pair')
                    ->label('Rechner verbinden')
                    ->icon('heroicon-o-link')
                    ->hidden(fn (): bool => LocalSetup::active())
                    ->url(fn (): string => PairDevice::getUrl()),
            ])
            // Im eigenständigen Programm gibt es keine Titelleiste, siehe archive.css.
            ->renderHook(
                PanelsRenderHook::HEAD_START,
                fn (): string => LocalSetup::active() ? '<script>document.documentElement.classList.add("ac-native")</script>' : '',
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                fn (): string => Blade::render("@livewire('".ArchiveStatus::class."')"),
            )
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => LocalSetup::active() ? Blade::render("@livewire('".BounceProgress::class."') @livewire('".AppUpdate::class."')") : '',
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
                SignInLocalUser::class,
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
