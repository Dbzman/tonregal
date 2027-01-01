<?php

namespace App\Models;

use App\Support\LiveStatus;
use App\Support\LocalSetup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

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
        return $this->hasMany(Activity::class)->latest()->latest('id');
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function comments(): HasMany
    {
        return $this->activities()->written();
    }

    public function comment(string $body, User $user): void
    {
        $this->activities()->create(['user_id' => $user->id, 'kind' => 'comment', 'source' => 'app', 'body' => $body]);
    }

    /**
     * Löscht nur den Eintrag und seine Vorschaubilder. Am Projekt auf der
     * Platte ändert sich nichts.
     */
    public function forget(): void
    {
        $pictures = array_values(array_filter([$this->shot, $this->shot_small]));

        $this->delete();

        Storage::disk('public')->delete($pictures);
    }

    public function markCommentsRead(User $user): void
    {
        DB::table('comment_reads')->upsert(
            ['user_id' => $user->id, 'project_id' => $this->id, 'last_activity_id' => (int) $this->activities()->max('id')],
            ['user_id', 'project_id'],
            ['last_activity_id'],
        );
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

    /**
     * Sätze dazu, wer daran sitzt: „Offen bei Anna seit 14:20."
     *
     * @return list<string>
     */
    public function occupancy(bool $others = false): array
    {
        $status = app(LiveStatus::class);

        return array_map(function (array $occupant): string {
            $since = $occupant['since']->copy()->timezone(config('app.display_timezone'));
            $when = $since->isToday() ? $since->format('H:i') : $since->isoFormat('dd, HH:mm');

            return match (true) {
                $occupant['kind'] === 'reserved' => ($occupant['here'] ? 'Von dir' : 'Von '.$occupant['name'])." reserviert seit {$when}.",
                $occupant['here'] => "Hier offen seit {$when}.",
                $occupant['stale'] => "Zuletzt offen bei {$occupant['name']}, der Rechner meldet sich nicht mehr.",
                default => "Offen bei {$occupant['name']} seit {$when}.",
            };
        }, $others ? $status->others($this) : $status->occupants($this));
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
     * Link an die Menüleisten-App. Das eigenständige Programm öffnet selbst,
     * siehe OpenInLogicAction.
     */
    public function openUrl(): string
    {
        return 'logicarchive://open?path='.rawurlencode($this->rel_path);
    }

    /**
     * Adresse eines abgelegten Fensterbilds.
     */
    public static function previewUrl(string $path): string
    {
        return LocalSetup::active() ? route('preview', $path) : asset('storage/'.$path);
    }

    /**
     * Name der Audiodatei, wenn der des Projekts nicht eindeutig ist.
     */
    public function bounceNameWithId(): string
    {
        return $this->name.' ['.substr((string) $this->uid, 0, 6).']';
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
