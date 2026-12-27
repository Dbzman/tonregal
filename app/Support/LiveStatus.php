<?php

namespace App\Support;

use App\Models\Project;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Native\Desktop\Facades\Notification;

/**
 * Wer gerade woran sitzt, über alle Rechner hinweg.
 *
 * Jeder Rechner schreibt nur seine eigene kleine Datei in einen gemeinsamen
 * Ordner, den Syncthing abgleicht. So kann es keine Konflikte geben. Der
 * Ordner liegt außerhalb des Archivs, damit dessen Platten schlafen können.
 *
 * @phpstan-type Entry array{id: ?string, path: string, since: string}
 * @phpstan-type Machine array{machine: string, name: string, at: Carbon, open: list<Entry>, reserved: list<Entry>}
 * @phpstan-type Occupant array{name: string, here: bool, kind: string, since: Carbon, stale: bool, machine: string}
 */
class LiveStatus
{
    /** So oft meldet sich ein Rechner, solange etwas offen ist. */
    private const HEARTBEAT_MINUTES = 10;

    /** Danach gilt eine Meldung nur noch als „zuletzt". */
    private const STALE_MINUTES = 25;

    /** So lange braucht Logic höchstens, bis ein Projekt als offen erkennbar ist. */
    private const OPENING_SECONDS = 120;

    private const OPENING = 'livestatus.wird-geoeffnet';

    private const WARNED = 'livestatus.gewarnt';

    /** @var list<Machine>|null */
    private ?array $machines = null;

    public function __construct(private LocalSetup $setup) {}

    /**
     * Schreibt, was hier offen und reserviert ist. Ohne Angabe bleibt
     * stehen, was zuletzt offen war.
     *
     * @param  list<string>|null  $open  Pfade unterhalb des Archivs
     */
    public function publish(?array $open = null): void
    {
        $folder = $this->folder();

        if ($folder === null) {
            return;
        }

        $path = $folder.'/'.$this->fileName($this->setup->machine());
        $before = $this->read($path);
        $entries = $open === null ? ($before['open'] ?? []) : $this->entries($this->withOpening($open), $before['open'] ?? []);

        $state = ['name' => (string) $this->setup->name(), 'open' => $entries, 'reserved' => $this->reservedHere()];
        $same = $before !== null && $state === array_intersect_key($before, $state);

        if ($same && ($entries === [] || $before['at']->gt(now()->subMinutes(self::HEARTBEAT_MINUTES)))) {
            return;
        }

        $this->write($folder, $path, ['at' => now()->utc()->format('Y-m-d\TH:i:s\Z'), ...$state]);
        $this->machines = null;
    }

    /**
     * Logic braucht einen Moment. Damit die anderen es trotzdem gleich sehen,
     * gilt ein angeklicktes Projekt schon als offen.
     */
    public function opening(Project $project): void
    {
        Cache::put(self::OPENING, [...Cache::get(self::OPENING, []), $project->rel_path => now()->getTimestamp()], self::OPENING_SECONDS);

        $here = collect($this->machines())->firstWhere('machine', $this->setup->machine());

        $this->publish(array_column($here['open'] ?? [], 'path'));
    }

    /**
     * Wer an einem Projekt sitzt oder es reserviert hat, dieser Rechner zuerst.
     *
     * @return list<Occupant>
     */
    public function occupants(Project $project): array
    {
        $found = [];

        foreach ($this->machines() as $machine) {
            foreach (['open', 'reserved'] as $kind) {
                foreach ($machine[$kind] as $entry) {
                    if ($this->matches($entry, $project)) {
                        $found[] = [
                            'name' => $machine['name'],
                            'here' => $machine['machine'] === $this->setup->machine(),
                            'kind' => $kind,
                            'since' => Carbon::parse($entry['since']),
                            'stale' => $kind === 'open' && $machine['at']->lt(now()->subMinutes(self::STALE_MINUTES)),
                            'machine' => $machine['machine'],
                        ];

                        // Offen sagt mehr als reserviert.
                        continue 3;
                    }
                }
            }
        }

        usort($found, fn (array $a, array $b): int => $b['here'] <=> $a['here']);

        return $found;
    }

    /**
     * @return list<Occupant>
     */
    public function others(Project $project): array
    {
        return array_values(array_filter($this->occupants($project), fn (array $occupant): bool => ! $occupant['here']));
    }

    /**
     * Alle Projekte, an denen irgendwo jemand sitzt.
     *
     * @return list<int>
     */
    public function occupiedIds(): array
    {
        $entries = array_merge(...array_map(fn (array $machine): array => [...$machine['open'], ...$machine['reserved']], $this->machines()));

        return $entries === [] ? [] : Project::query()
            ->whereIn('uid', array_filter(array_column($entries, 'id')))
            ->orWhereIn('rel_path', array_column(array_filter($entries, fn (array $entry): bool => $entry['id'] === null), 'path'))
            ->pluck('id')->all();
    }

    /**
     * Was auf den anderen Rechnern offen ist, je Rechner mit Projektnamen.
     *
     * @return list<array{name: string, stale: bool, projects: list<string>}>
     */
    public function elsewhere(): array
    {
        $found = [];

        foreach ($this->machines() as $machine) {
            if ($machine['machine'] !== $this->setup->machine() && $machine['open'] !== []) {
                $found[] = [
                    'name' => $machine['name'],
                    'stale' => $machine['at']->lt(now()->subMinutes(self::STALE_MINUTES)),
                    'projects' => array_map(fn (array $entry): string => basename($entry['path'], '.logicx'), $machine['open']),
                ];
            }
        }

        return $found;
    }

    /**
     * Was hier und zugleich auf einem anderen Rechner offen ist.
     *
     * @return array<string, array{project: string, name: string}> je Zusammentreffen
     */
    public function collisions(): array
    {
        $here = collect($this->machines())->firstWhere('machine', $this->setup->machine());
        $found = [];

        foreach ($here['open'] ?? [] as $entry) {
            $project = $this->project($entry);

            foreach ($project === null ? [] : $this->others($project) as $other) {
                if ($other['kind'] === 'open' && ! $other['stale']) {
                    $found[$entry['path'].'|'.$other['machine'].'|'.$other['since']->getTimestamp()] = [
                        'project' => $project->name,
                        'name' => $other['name'],
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * Meldet jedes Zusammentreffen einmal. Ohne Entwickler-Signatur zeigt
     * macOS solche Mitteilungen womöglich nicht an, deshalb steht es auch in
     * der Menüleiste.
     */
    public function warnAboutCollisions(): void
    {
        $collisions = $this->collisions();
        $warned = Cache::get(self::WARNED, []);

        foreach (array_diff_key($collisions, array_flip($warned)) as $collision) {
            Notification::title($collision['project'].' ist auch bei '.$collision['name'].' offen')
                ->message('Sprecht euch ab, bevor ihr sichert. Sonst entstehen zwei Fassungen.')
                ->show();
        }

        if (array_keys($collisions) !== $warned) {
            Cache::forever(self::WARNED, array_keys($collisions));
        }
    }

    /**
     * Ob ein gemeinsamer Ordner eingestellt ist, der gerade fehlt.
     */
    public function folderIsMissing(): bool
    {
        return $this->setup->live() !== null && ! is_dir($this->setup->live());
    }

    /**
     * Ohne gemeinsamen Ordner bleibt der Stand auf diesem Rechner.
     */
    private function folder(): ?string
    {
        if ($this->setup->live() !== null) {
            return $this->folderIsMissing() ? null : $this->setup->live();
        }

        File::ensureDirectoryExists(storage_path('app/live'));

        return storage_path('app/live');
    }

    private function fileName(string $machine): string
    {
        return 'rechner-'.$machine.'.json';
    }

    /**
     * @return list<Machine>
     */
    private function machines(): array
    {
        if ($this->machines !== null) {
            return $this->machines;
        }

        $folder = $this->folder();
        $found = [];

        // Nur echte Statusdateien, keine Zwischenstände oder Konfliktkopien.
        foreach ($folder === null ? [] : (@scandir($folder) ?: []) as $name) {
            if (preg_match('/^rechner-[0-9a-f]{12}\.json$/', $name) === 1 && $machine = $this->read($folder.'/'.$name)) {
                $found[] = $this->withoutForgotten($machine);
            }
        }

        return $this->machines = $found;
    }

    /**
     * @return Machine|null
     */
    private function read(string $path): ?array
    {
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        $at = is_array($data) ? $this->time($data['at'] ?? null) : null;

        if ($at === null || ! is_string($data['name'] ?? null) || $data['name'] === '') {
            return null;
        }

        return [
            'machine' => substr(basename($path, '.json'), strlen('rechner-')),
            'name' => Str::limit($data['name'], 60),
            'at' => $at,
            'open' => $this->validEntries($data['open'] ?? null),
            'reserved' => $this->validEntries($data['reserved'] ?? null),
        ];
    }

    /**
     * @return list<Entry>
     */
    private function validEntries(mixed $entries): array
    {
        $valid = [];

        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (is_array($entry) && is_string($entry['path'] ?? null) && $this->time($entry['since'] ?? null) !== null) {
                $valid[] = [
                    'id' => is_string($entry['id'] ?? null) ? $entry['id'] : null,
                    'path' => $entry['path'],
                    'since' => $entry['since'],
                ];
            }
        }

        return $valid;
    }

    private function time(mixed $value): ?Carbon
    {
        return is_string($value) ? rescue(fn (): Carbon => Carbon::parse($value), null, false) : null;
    }

    /**
     * Ein zugeklappter Rechner meldet sich nicht mehr ab. Nach derselben Frist
     * wie bei vergessenen Reservierungen zählt seine Meldung nicht mehr.
     *
     * @param  Machine  $machine
     * @return Machine
     */
    private function withoutForgotten(array $machine): array
    {
        $hours = (int) config('archive.work_lock_hours');

        if ($hours > 0) {
            $limit = now()->subHours($hours);
            $machine['open'] = $machine['at']->lt($limit) ? [] : $machine['open'];
            $machine['reserved'] = array_values(array_filter($machine['reserved'], fn (array $entry): bool => Carbon::parse($entry['since'])->gte($limit)));
        }

        return $machine;
    }

    /**
     * Was offen ist, samt dem, was Logic gerade erst öffnet.
     *
     * @param  list<string>  $open
     * @return list<string>
     */
    public function withOpening(array $open): array
    {
        $opening = array_filter(Cache::get(self::OPENING, []), fn (int $at): bool => $at > now()->getTimestamp() - self::OPENING_SECONDS);
        $all = array_values(array_unique([...$open, ...array_keys($opening)]));
        sort($all);

        return $all;
    }

    /**
     * @param  list<string>  $paths
     * @param  list<Entry>  $before
     * @return list<Entry>
     */
    private function entries(array $paths, array $before): array
    {
        $ids = Project::whereIn('rel_path', $paths)->pluck('uid', 'rel_path');
        $since = array_column($before, 'since', 'path');

        return array_map(fn (string $path): array => [
            'id' => $ids->get($path),
            'path' => $path,
            'since' => $since[$path] ?? now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $paths);
    }

    /**
     * @return list<Entry>
     */
    private function reservedHere(): array
    {
        return Project::whereNotNull('working_user_id')->whereNotNull('working_since')->orderBy('id')->get()
            ->map(fn (Project $project): array => [
                'id' => $project->uid,
                'path' => $project->rel_path,
                'since' => $project->working_since->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ])->all();
    }

    /**
     * @param  Entry  $entry
     */
    private function matches(array $entry, Project $project): bool
    {
        return $entry['id'] === null ? $entry['path'] === $project->rel_path : $entry['id'] === $project->uid;
    }

    /**
     * @param  Entry  $entry
     */
    private function project(array $entry): ?Project
    {
        return Project::where($entry['id'] === null ? 'rel_path' : 'uid', $entry['id'] ?? $entry['path'])->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function write(string $folder, string $path, array $data): void
    {
        $temporary = $folder.'/.syncthing.'.basename($path).'.tmp';
        $content = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

        if (@file_put_contents($temporary, $content) !== strlen($content) || ! @rename($temporary, $path)) {
            @unlink($temporary);
        }
    }
}
