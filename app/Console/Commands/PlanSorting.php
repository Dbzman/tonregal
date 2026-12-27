<?php

namespace App\Console\Commands;

use App\Models\Project;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Normalizer;

class PlanSorting extends Command
{
    protected $signature = 'archive:plan
        {--out= : Zieldatei für den Plan als CSV}
        {--years= : JSON-Datei mit Vorgaben (Pfad => Jahr oder "Jahr/Neuer Name.logicx")}';

    protected $description = 'Schreibt einen Plan für die Sortierung nach Jahren, ohne etwas zu verschieben';

    private const TARGET = 'Projekte';

    /** Ordner, die bereits nach Jahr und Monat sortiert sind. */
    private const DATED = '5_Songs';

    /**
     * Ordner, deren Projekte auf die Jahre verteilt werden, mit dem Status,
     * der die Bedeutung des Ordners bewahrt.
     */
    private const SPREAD = [
        '0_Eingang' => 'eingang',
        '2_Schnipsel' => 'material',
        '6_Aktuell' => 'aktuell',
        '7_Fertig' => 'fertig',
        'Spielereien' => '',
    ];

    /** Ordner, die nur ihren Namen ändern. */
    private const RENAME = [
        '3_Loops' => 'Loops',
        '4_Vorlagen' => 'Vorlagen',
    ];

    private string $root;

    /** @var array<int, array{von: string, nach: string, projekte: int, status: string, hinweis: string}> */
    private array $moves = [];

    /** @var array<int, string> */
    private array $leftovers = [];

    /** @var array<string, int> */
    private array $years = [];

    /** @var array<string, string> */
    private array $names = [];

    /** @var Collection<string, Project> */
    private Collection $known;

    public function handle(): int
    {
        $this->moves = [];
        $this->leftovers = [];
        $this->root = rtrim((string) config('archive.root'), '/');

        if ($this->root === '' || ! is_dir($this->root)) {
            $this->error('ARCHIVE_ROOT zeigt auf kein Verzeichnis: '.$this->root);

            return self::FAILURE;
        }

        $years = $this->option('years') ? File::json($this->option('years')) : [];
        $this->years = collect($years)->mapWithKeys(fn (int|string $value, string $path): array => [$this->key($path) => (int) $value])->all();
        $this->names = collect($years)->filter(fn (int|string $value): bool => str_contains((string) $value, '/'))
            ->mapWithKeys(fn (string $value, string $path): array => [$this->key($path) => Str::after($value, '/')])->all();
        $this->known = Project::all()->keyBy(fn (Project $project): string => $this->key($project->rel_path));

        $this->planDated();
        $this->planSpread();
        $this->planRenames();

        $collisions = $this->collisions();

        foreach ($collisions as $target) {
            $this->error('Doppeltes Ziel: '.$target);
        }

        foreach ($this->leftovers as $path) {
            $this->line('Bleibt liegen: '.$path);
        }

        if ($out = $this->option('out')) {
            $this->writeCsv($out);
            $this->line('Plan geschrieben: '.$out);
        }

        $this->table(['', 'Anzahl'], [
            ['Umzüge', count($this->moves)],
            ['Projekte darin', array_sum(array_column($this->moves, 'projekte'))],
            ['zu prüfen', count(array_filter(array_column($this->moves, 'hinweis')))],
            ['doppelte Ziele', count($collisions)],
            ['bleibt liegen', count($this->leftovers)],
        ]);

        $this->info('Es wurde nichts verschoben.');

        return $collisions === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Jahr/Monat/X wird Jahr/X. Unterordner ziehen als Ganzes um, damit
     * Aufnahmen und alte Projekte neben den Paketen bei ihnen bleiben.
     */
    private function planDated(): void
    {
        foreach ($this->entries(self::DATED) as $year) {
            if (! preg_match('/^\d{4}$/', basename($year))) {
                $this->leftovers[] = $year;

                continue;
            }

            foreach ($this->entries($year) as $month) {
                if (! preg_match('/^\d{2}$/', basename($month))) {
                    $this->addMove($month, basename($year));

                    continue;
                }

                foreach ($this->entries($month) as $entry) {
                    $this->addMove($entry, basename($year));
                }
            }
        }
    }

    private function planSpread(): void
    {
        foreach (self::SPREAD as $folder => $status) {
            foreach ($this->entries($folder) as $entry) {
                if (! str_ends_with($entry, '.logicx')) {
                    $this->leftovers[] = $entry;

                    continue;
                }

                [$year, $note] = $this->yearOf($entry);

                if ($year === null) {
                    $this->leftovers[] = $entry.' ('.$note.')';

                    continue;
                }

                $this->addMove($entry, (string) $year, $status, $note);
            }
        }
    }

    private function planRenames(): void
    {
        foreach (self::RENAME as $from => $to) {
            if (is_dir($this->root.'/'.$from)) {
                $this->moves[] = [
                    'von' => $from,
                    'nach' => $to,
                    'projekte' => $this->countPackages($from),
                    'status' => '',
                    'hinweis' => '',
                ];
            }
        }
    }

    /**
     * Das Jahr des Beginns. Liegen Beginn und letzter Stand weit auseinander,
     * stammt der Beginn oft von einem importierten Sample.
     *
     * @return array{0: int|null, 1: string}
     */
    private function yearOf(string $path): array
    {
        $project = $this->known->get($this->key($path));
        $started = $project?->started_at?->year;
        $saved = $project?->saved_at?->year;

        if (isset($this->years[$this->key($path)])) {
            return [$this->years[$this->key($path)], 'Jahr von Hand: Beginn '.($started ?? '?').', zuletzt '.($saved ?? '?')];
        }

        if ($started === null || $saved === null) {
            return [$started ?? $saved, 'Jahr unklar: Beginn '.($started ?? '?').', zuletzt '.($saved ?? '?')];
        }

        return [$started, $saved - $started > 1 ? "Jahr unklar: Beginn {$started}, zuletzt {$saved}" : ''];
    }

    private function addMove(string $from, string $year, string $status = '', string $note = ''): void
    {
        $this->moves[] = [
            'von' => $from,
            'nach' => self::TARGET.'/'.$year.'/'.($this->names[$this->key($from)] ?? basename($from)),
            'projekte' => $this->countPackages($from),
            'status' => $status,
            'hinweis' => $note,
        ];
    }

    /**
     * Ziele, die zweimal vorkommen oder schon belegt sind. Groß- und
     * Kleinschreibung zählt nicht, weil das Dateisystem sie nicht trennt.
     *
     * @return array<int, string>
     */
    private function collisions(): array
    {
        $targets = array_column($this->moves, 'nach');
        $counts = array_count_values(array_map($this->key(...), $targets));

        return array_values(array_unique(array_filter(
            $targets,
            fn (string $target): bool => $counts[$this->key($target)] > 1 || file_exists($this->root.'/'.$target)
        )));
    }

    /**
     * @return array<int, string>
     */
    private function entries(string $folder): array
    {
        $names = array_filter(
            @scandir($this->root.'/'.$folder) ?: [],
            fn (string $name): bool => ! str_starts_with($name, '.')
        );

        return array_values(array_map(fn (string $name): string => $folder.'/'.$name, $names));
    }

    private function countPackages(string $path): int
    {
        if (str_ends_with($path, '.logicx')) {
            return 1;
        }

        return array_sum(array_map($this->countPackages(...), is_dir($this->root.'/'.$path) ? $this->entries($path) : []));
    }

    private function key(string $path): string
    {
        return Str::lower(Normalizer::normalize($path, Normalizer::FORM_C) ?: $path);
    }

    private function writeCsv(string $file): void
    {
        $handle = fopen($file, 'w');
        fwrite($handle, "\u{FEFF}");
        fputcsv($handle, ['von', 'nach', 'projekte', 'status', 'hinweis'], ';', escape: '');

        foreach ($this->moves as $move) {
            fputcsv($handle, $move, ';', escape: '');
        }

        fclose($handle);
    }
}
