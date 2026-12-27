<?php

namespace App\Filament\Widgets;

use App\Support\Updates;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * Der Knopf oben in der Leiste, sobald es eine neue Version gibt.
 */
class AppUpdate extends Widget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    protected string $view = 'filament.widgets.app-update';

    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    #[On('projects-check')]
    #[On('update-checked')]
    public function refreshUpdate(): void {}

    public function installAction(): Action
    {
        $updates = app(Updates::class);

        return Action::make('install')
            ->label(fn (): string => $updates->isLoading() ? 'Update wird geladen …' : 'Update auf '.($updates->available()['version'] ?? ''))
            ->icon('heroicon-m-arrow-down-tray')
            ->size('sm')
            ->visible(fn (): bool => $updates->available() !== null)
            ->disabled(fn (): bool => $updates->isLoading())
            ->requiresConfirmation()
            ->extraModalWindowAttributes(['class' => 'ac-modal'])
            ->modalIcon('heroicon-o-arrow-down-tray')
            ->modalHeading(fn (): string => 'Tonregal '.($updates->available()['version'] ?? '').' ist da')
            ->modalDescription(fn (): HtmlString => new HtmlString(
                '<div class="ac-notes">'.Str::markdown($updates->available()['notes'] ?? '', ['html_input' => 'escape', 'allow_unsafe_links' => false])
                .'</div><p>'.e($updates->obstacle() ?? 'Das Laden dauert einen Moment. Danach startet Tonregal von selbst neu.').'</p>',
            ))
            ->modalSubmitActionLabel('Installieren')
            ->modalSubmitAction(fn (Action $action): Action => $action->disabled($updates->obstacle() !== null))
            ->action(fn () => $updates->install());
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $updates = app(Updates::class);
        $failure = $updates->takeFailure();

        if ($failure !== null) {
            Notification::make()->title('Das Update hat nicht geklappt')->body($failure)->danger()->persistent()->send();
        }

        return ['loading' => $updates->isLoading()];
    }
}
