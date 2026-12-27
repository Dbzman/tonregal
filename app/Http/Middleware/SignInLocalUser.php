<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\LocalSetup;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Als eigenständiges Programm gibt es nur einen Menschen vor dem Rechner.
 * Er gilt als angemeldet, sobald er Name und Ordner festgelegt hat.
 */
class SignInLocalUser
{
    public function __construct(private LocalSetup $setup) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! LocalSetup::active()) {
            return $next($request);
        }

        if (! $this->setup->complete()) {
            return $request->routeIs('filament.admin.setup')
                ? $next($request)
                : redirect()->route('filament.admin.setup');
        }

        if (Auth::user()?->name !== $this->setup->name()) {
            Auth::login(User::named((string) $this->setup->name()));
        }

        return $next($request);
    }
}
