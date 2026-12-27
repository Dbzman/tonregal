<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Activity extends Model
{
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
            'comment' => 'hat kommentiert',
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
