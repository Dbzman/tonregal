<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    /**
     * Farben der Zustände, angelehnt an die Regionen in Logic. „offen" steht
     * für „noch nichts entschieden", in der Datenbank ist das null.
     */
    public const STATE_COLORS = [
        'offen' => '#8b9097',
        'aktuell' => '#5fc26b',
        'bounce' => '#e3bd45',
        'fertig' => '#5b9fe6',
        'material' => '#ab87e0',
        'archiv' => '#a08d78',
        'weg' => '#de7467',
    ];

    /**
     * Mögliche Entscheidungen zu einem Projekt, mit Beschriftung.
     *
     * @var array<string, string>
     */
    public const STATES = [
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

    public function stateColor(): string
    {
        return self::STATE_COLORS[$this->status ?? 'offen'] ?? self::STATE_COLORS['offen'];
    }

    public function stateLabel(): string
    {
        return $this->status === null ? 'offen' : (self::STATES[$this->status] ?? $this->status);
    }

    /**
     * Öffnet das Projekt über die Menüleisten-App in Logic.
     */
    public function openUrl(): string
    {
        return 'logicarchive://open?path='.rawurlencode($this->rel_path);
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
