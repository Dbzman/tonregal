<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    /**
     * Mögliche Entscheidungen zu einem Projekt, mit Beschriftung.
     *
     * @var array<string, string>
     */
    public const STATES = [
        'eingang' => 'Eingang',
        'aktuell' => 'aktuell',
        'bounce' => 'bouncen',
        'fertig' => 'fertig',
        'material' => 'Material',
        'archiv' => 'Archiv',
        'weg' => 'weg',
    ];

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'alternative_names' => 'array',
            'audio_names' => 'array',
            'saved_at' => 'datetime',
            'missing_since' => 'datetime',
            'scanned_at' => 'datetime',
            'incomplete' => 'boolean',
            'started_at' => 'datetime',
            'working_since' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class)->latest('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function workingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'working_user_id');
    }

    public function isBeingWorkedOn(): bool
    {
        return $this->working_user_id !== null;
    }

    public function isMissing(): bool
    {
        return $this->missing_since !== null;
    }

    public function sizeForHumans(): string
    {
        $gb = $this->size_bytes / 1_000_000_000;

        return $gb >= 1
            ? number_format($gb, 1, ',', '.').' GB'
            : round($this->size_bytes / 1_000_000).' MB';
    }
}
