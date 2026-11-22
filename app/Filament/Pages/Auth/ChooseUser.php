<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\SimplePage;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Anmeldung ohne Passwort, nur eine Auswahl aus den angelegten Benutzern.
 * Trägt sich ausschließlich, weil die App nicht am Netz hängt — siehe
 * config/archive.php, Schlüssel simple_login.
 */
class ChooseUser extends SimplePage
{
    protected string $view = 'filament.pages.auth.choose-user';

    public function getTitle(): string|Htmlable
    {
        return 'Anmelden';
    }

    public function getHeading(): string|Htmlable
    {
        return 'Wer bist du?';
    }

    public function getSubHeading(): string|Htmlable|null
    {
        return 'Damit Entscheidungen und Notizen einen Namen bekommen.';
    }

    public function signIn(int $user): void
    {
        abort_unless((bool) config('archive.simple_login'), 403);

        $account = User::findOrFail($user);

        // An einem geteilten Rechner merkt sich die App niemanden, damit die
        // Auswahl beim nächsten Mal wieder kommt.
        Filament::auth()->login($account, remember: ! $account->shared);

        session()->regenerate();

        $this->redirect(Filament::getUrl(), navigate: false);
    }

    /**
     * @return array{users: Collection<int, User>}
     */
    protected function getViewData(): array
    {
        return ['users' => User::query()->orderBy('name')->get()];
    }
}
