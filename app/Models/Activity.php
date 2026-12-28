<?php

namespace App\Models;

use App\Support\ProjectState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class Activity extends Model
{
    /**
     * So beginnt, was Tonregal nach einem Bounce selbst festhält. In der
     * Projektdatei ist das ein Kommentar, damit ihn auch ältere Fassungen
     * behalten. Gezeigt wird es im Verlauf.
     */
    public const BOUNCE_NOTICE = 'Der Bounce ist unvollständig.';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Kommentare, die ein Mensch geschrieben hat.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWritten(Builder $query): void
    {
        $query->where('kind', 'comment')->where('body', 'not like', self::BOUNCE_NOTICE.'%');
    }

    /**
     * Alles andere, also was sich am Projekt geändert hat.
     *
     * @param  Builder<self>  $query
     */
    public function scopeChanges(Builder $query): void
    {
        $query->where('kind', '!=', ProjectState::REMOVED)
            ->where(fn (Builder $query): Builder => $query->where('kind', '!=', 'comment')->orWhere('body', 'like', self::BOUNCE_NOTICE.'%'));
    }

    /**
     * Von jemand anderem geschrieben und von diesem Menschen noch nicht
     * gesehen. Was älter ist als er hier, gilt als bekannt: Sonst wäre nach
     * dem ersten Einlesen alles neu.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUnreadBy(Builder $query, User $user): void
    {
        $read = fn (): \Illuminate\Database\Query\Builder => DB::table('comment_reads')
            ->where('user_id', $user->id)->whereColumn('comment_reads.project_id', 'activities.project_id');

        $query->written()
            ->where(fn (Builder $query): Builder => $query->whereNull('activities.user_id')->orWhere('activities.user_id', '!=', $user->id))
            ->where(fn (Builder $query): Builder => $query
                ->where('activities.id', '>', $read()->select('last_activity_id'))
                ->orWhere(fn (Builder $query): Builder => $query->whereNotExists($read())->where('activities.created_at', '>=', $user->created_at)));
    }

    public function actor(): string
    {
        if ($this->user) {
            return $this->user->name;
        }

        // Aus der Projektdatei gelesen, aber hier gibt es niemanden mit dem Namen.
        if ($this->meta['by'] ?? null) {
            return $this->meta['by'];
        }

        $device = $this->meta['device'] ?? null;

        return $device ? "Gerät {$device}" : 'unbekannt';
    }

    /**
     * Ein Satz für die Zeitleiste.
     */
    public function sentence(): string
    {
        $to = $this->meta['to'] ?? null;

        return match ($this->kind) {
            'comment' => str_starts_with((string) $this->body, self::BOUNCE_NOTICE) ? 'hat gebounct' : 'hat kommentiert',
            'status' => $to === null
                ? 'hat die Entscheidung zurückgenommen'
                : 'hat auf „'.(Project::STATES[$to] ?? $to).'“ gesetzt',
            'note' => $this->body === null ? 'hat die Notiz gelöscht' : 'hat die Notiz geändert',
            'file' => 'hat die Dateien geändert',
            'conflict' => 'hat es in Logic offen, obwohl '
                .($this->meta['holder'] ?? 'jemand anderes').' die Sperre hält',
            'work' => match (true) {
                ($this->meta['auto'] ?? false) === true => 'hat es '.($this->meta['hours'] ?? '?')
                    .' Stunden liegen lassen, die Sperre ist von selbst gefallen',
                $this->source === 'agent' => ($this->meta['to'] ?? null) === 'frei'
                    ? 'hat es in Logic geschlossen'
                    : 'hat es in Logic geöffnet',
                ($this->meta['to'] ?? null) === 'frei' => 'hat die Arbeit beendet',
                default => 'hat das Projekt übernommen',
            },
            default => $this->kind,
        };
    }

    public function isUncertain(): bool
    {
        return $this->source === 'syncthing';
    }
}
