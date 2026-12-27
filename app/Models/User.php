<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\LocalSetup;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'shared' => 'boolean',
        ];
    }

    /**
     * Im eigenständigen Programm sitzt nur einer davor. Auf dem Server bleibt
     * es wie bisher: Außerhalb der lokalen Umgebung kommt niemand hinein.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return LocalSetup::active() || config('app.env') === 'local';
    }

    /**
     * Der Mensch zu einem Namen, ohne Passwort. Nur für das eigenständige
     * Programm, in dem sich niemand anmeldet.
     */
    public static function named(string $name): self
    {
        return self::firstWhere('name', $name) ?? self::create([
            'name' => $name,
            'email' => Str::uuid().'@tonregal.invalid',
            'password' => Str::random(40),
        ]);
    }

    /**
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }
}
