<?php

namespace App\Support;

use App\Models\Project;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Native\Desktop\Facades\ChildProcess;
use Native\Desktop\Facades\Notification;

/**
 * Bounct viele Projekte nacheinander.
 *
 * Der Stand liegt in einer Datei neben dem Auftrag des Hilfsprogramms. Den
 * Takt gibt der Befehl bounces:work vor, der neben Tonregal läuft. Nach einem
 * Neustart geht es erst auf Knopfdruck weiter, damit Logic nicht ungefragt
 * aufgeht.
 *
 * @phpstan-type Entry array{project: int, name: string, text: string}
 * @phpstan-type State array{session: string, active: bool, reason: string|null, waiting: string|null, user: int|null, ids: list<int>, retried: list<int>, current: int|null, since: int, total: int, done: int, seconds: int, failures: int, failed: list<Entry>, incomplete: list<Entry>}
 */
class BounceQueue
{
    /** So oft darf es hintereinander schiefgehen, bevor die Warteschlange anhält. */
    private const FAILURES_IN_A_ROW = 3;

    public function __construct(private Bounces $bounces, private OpenInLogic $logic) {}

    /**
     * Projekte, die noch keinen Bounce haben und sich öffnen lassen.
     *
     * @return Builder<Project>
     */
    public function candidates(): Builder
    {
        return Project::query()->whereNull('missing_since')->whereNull('bounce')->where('incomplete', false);
    }

    /**
     * @param  list<string>  $states  Zustände wie in Project::STATE_COLORS
     * @return string|null warum es nicht losgeht
     */
    public function start(array $states): ?string
    {
        return $this->bounces->exclusively(function () use ($states): ?string {
            if ($this->isActive()) {
                return 'Die Warteschlange läuft schon.';
            }

            if (! $this->bounces->isAvailable()) {
                return 'Bounces gibt es nur im fertigen Programm.';
            }

            // Was bouncen heißen soll, zuerst. Danach das Neueste, daran
            // erinnert man sich am besten.
            $ids = $this->candidates()
                ->where(fn (Builder $query): Builder => $query->whereIn('status', $states)
                    ->when(in_array('offen', $states, true), fn (Builder $query): Builder => $query->orWhereNull('status')))
                ->orderByRaw("case status when 'bounce' then 0 when 'aktuell' then 1 else 2 end")
                ->orderByDesc('saved_at')->orderBy('id')->pluck('id')->all();

            if ($ids === []) {
                return 'In der Auswahl ist kein Projekt ohne Bounce.';
            }

            $this->write([
                'session' => $this->session(), 'active' => true, 'reason' => null, 'waiting' => null, 'user' => auth()->id(),
                'ids' => $ids, 'retried' => [], 'current' => null, 'since' => 0, 'total' => count($ids), 'done' => 0,
                'seconds' => 0, 'failures' => 0, 'failed' => [], 'incomplete' => [],
            ]);
            $this->wake();

            return null;
        });
    }

    /**
     * Was gerade läuft, wird noch fertig.
     */
    public function pause(?string $reason = null): void
    {
        $this->change(fn (array $state): array => [...$state, 'active' => false, 'waiting' => null, 'reason' => $reason]);
    }

    public function resume(): void
    {
        $this->change(fn (array $state): array => [
            ...$state, 'session' => $this->session(), 'active' => $state['ids'] !== [], 'reason' => null, 'waiting' => null, 'failures' => 0,
        ]);
        $this->wake();
    }

    /**
     * Vergisst den Rest und die Ergebnisse. Fertige Bounces bleiben.
     */
    public function clear(): void
    {
        $this->bounces->exclusively(fn () => File::delete($this->path()));
    }

    public function isActive(): bool
    {
        $state = $this->state();

        return $state !== null && $state['active'] && $state['session'] === $this->session();
    }

    /**
     * @return State|null
     */
    public function state(): ?array
    {
        $state = is_file($this->path()) ? json_decode((string) @file_get_contents($this->path()), true) : null;

        return is_array($state) ? $state : null;
    }

    /**
     * Sekunden bis zum Ende, gerechnet nach den bisherigen Projekten.
     */
    public function remainingSeconds(): ?int
    {
        $state = $this->state();

        return $state === null || $state['done'] < 3 ? null : (int) round($state['seconds'] / $state['done'] * ($state['total'] - $state['done']));
    }

    /**
     * Startet den Prozess, der die Warteschlange abarbeitet. Läuft er schon,
     * beendet sich der zweite von selbst.
     */
    public function wake(): void
    {
        if ($this->isActive()) {
            ChildProcess::artisan('bounces:work', 'bounces');
        }
    }

    /**
     * Ein Schritt: Ergebnis abholen und, wenn nichts im Weg ist, das nächste
     * Projekt anfangen.
     */
    public function step(): void
    {
        $this->bounces->settle();

        $this->bounces->exclusively(function (): void {
            if (! $this->isActive() || $this->bounces->isRunning()) {
                return;
            }

            $state = $this->state();

            if ($state['ids'] === []) {
                $this->finish();

                return;
            }

            $waiting = match (true) {
                $this->logic->isRunning() => 'Wartet, bis du Logic beendest',
                $this->isScreenLocked() => 'Wartet, bis der Bildschirm entsperrt ist',
                default => null,
            };

            if ($waiting !== null) {
                $this->write([...$state, 'waiting' => $waiting]);

                return;
            }

            $this->startNext($state);
        });
    }

    /**
     * Trägt ein, wie ein Bounce aus der Warteschlange ausging.
     *
     * @param  list<string>  $notices
     */
    public function record(int $project, string $name, ?string $failure, array $notices, ?string $general): void
    {
        $this->change(function (array $state) use ($project, $name, $failure, $notices, $general): array {
            $state['current'] = null;

            // Bei gesperrtem Bildschirm lässt sich Logic nicht bedienen, und
            // wer Logic selbst nimmt, geht vor. Beides liegt nicht am Projekt.
            $isInterrupted = $failure !== null && ! in_array($project, $state['retried'], true) && ($this->isScreenLocked() || $this->logic->isRunning());

            if ($general !== null || $isInterrupted) {
                $state['ids'] = [$project, ...$state['ids']];
                $state['retried'][] = $project;

                return $general === null ? $state : [...$state, 'active' => false, 'reason' => $failure];
            }

            $entry = ['project' => $project, 'name' => $name, 'text' => $failure ?? implode(' ', $notices)];
            $state['done']++;
            $state['seconds'] += max(0, now()->getTimestamp() - $state['since']);
            $state['failures'] = $failure === null ? 0 : $state['failures'] + 1;

            if ($failure !== null) {
                $state['failed'][] = $entry;
            } elseif ($notices !== []) {
                $state['incomplete'][] = $entry;
            }

            if ($state['failures'] >= self::FAILURES_IN_A_ROW && $state['ids'] !== []) {
                $state = [...$state, 'active' => false, 'reason' => 'Es hat dreimal hintereinander nicht geklappt, zuletzt: '.$failure];
            }

            return $state;
        });

        if ($this->state()['reason'] ?? null) {
            $this->notify('Die Bounces sind angehalten', (string) $this->state()['reason']);
        }
    }

    /**
     * @param  State  $state
     */
    private function startNext(array $state): void
    {
        $id = array_shift($state['ids']);
        $state = [...$state, 'waiting' => null, 'current' => $id, 'since' => now()->getTimestamp()];
        $project = $this->candidates()->find($id);

        // Inzwischen von Hand gebounct, gelöscht oder verschwunden.
        if ($project === null) {
            $this->write([...$state, 'current' => null, 'total' => $state['total'] - 1]);

            return;
        }

        $this->write($state);
        $obstacle = $this->bounces->start($project, $state['user'], isQueued: true);

        if ($obstacle !== null) {
            $this->record($project->id, $project->name, $obstacle, [], null);
        }
    }

    private function finish(): void
    {
        $this->change(fn (array $state): array => [...$state, 'active' => false, 'waiting' => null]);
        $state = $this->state();
        $failed = count($state['failed']);

        $this->notify('Alle Bounces sind durch', ($state['done'] - $failed).' von '.$state['total'].' haben geklappt.');
    }

    private function notify(string $title, string $message): void
    {
        Notification::title($title)->message($message)->show();
    }

    private function isScreenLocked(): bool
    {
        return preg_match('/"(IOConsoleLocked|CGSSessionScreenIsLocked)"\s*=\s*Yes/', Process::timeout(5)->run(['/usr/sbin/ioreg', '-n', 'Root', '-d1'])->output()) === 1;
    }

    /**
     * @param  Closure(State): State  $change
     */
    private function change(Closure $change): void
    {
        $this->bounces->exclusively(function () use ($change): void {
            $state = $this->state();

            if ($state !== null) {
                $this->write($change($state));
            }
        });
    }

    /**
     * @param  State  $state
     */
    private function write(array $state): void
    {
        File::replace($this->path(), json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Steht für diesen einen Lauf von Tonregal.
     */
    private function session(): string
    {
        return hash('sha256', (string) config('nativephp-internal.secret'));
    }

    private function path(): string
    {
        return storage_path('app/bounce/warteschlange.json');
    }
}
