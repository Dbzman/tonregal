<?php

namespace App\Console\Commands;

use App\Models\Project;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class ApplySorting extends Command
{
    protected $signature = 'archive:sort
        {plan? : Plan aus archive:plan}
        {--apply : Wirklich verschieben, sonst wird nur geprüft}
        {--undo= : Protokoll eines Laufs, der rückgängig gemacht werden soll}
        {--log= : Protokolldatei, sonst neben dem Plan}';

    protected $description = 'Verschiebt Projekte nach Plan und führt Protokoll, damit es rückgängig zu machen ist';

    private string $root;

    public function handle(): int
    {
        $this->root = rtrim((string) config('archive.root'), '/');

        if ($this->root === '' || ! is_dir($this->root)) {
            $this->error('ARCHIVE_ROOT zeigt auf kein Verzeichnis: '.$this->root);

            return self::FAILURE;
        }

        if ($this->option('undo') === null && $this->argument('plan') === null) {
            $this->error('Es fehlt ein Plan oder --undo mit einem Protokoll.');

            return self::FAILURE;
        }

        $undo = $this->option('undo');
        $moves = $undo !== null ? $this->undoMoves($undo) : $this->readPlan((string) $this->argument('plan'));
        $problems = $this->problems($moves);

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems !== []) {
            $this->line('Nichts wurde verschoben.');

            return self::FAILURE;
        }

        $this->line(count($moves).' Umzüge geprüft, alle möglich.');

        if (! $this->option('apply')) {
            $this->info('Nur geprüft. Mit --apply wird verschoben.');

            return self::SUCCESS;
        }

        $log = $this->option('log') ?? dirname($undo ?? (string) $this->argument('plan')).'/protokoll-'.now()->format('Y-m-d-His').'.jsonl';

        if (file_exists($log)) {
            $this->error('Das Protokoll gibt es schon: '.$log);

            return self::FAILURE;
        }

        $this->line('Protokoll: '.$log);

        foreach ($moves as $move) {
            $this->move($move, $log);
        }

        $this->removeEmptyFolders(array_column($moves, 'von'));
        $this->info(count($moves).' Umzüge erledigt.');

        return self::SUCCESS;
    }

    /**
     * @return array<int, array{von: string, nach: string, status: array<string, string|null>}>
     */
    private function readPlan(string $file): array
    {
        $handle = fopen($file, 'r');
        $head = fgetcsv($handle, separator: ';', escape: '') ?: [];
        $head = array_map(fn (?string $name): string => trim((string) $name, "\u{FEFF}\" "), $head);

        if (array_diff(['von', 'nach', 'status'], $head) !== []) {
            throw new RuntimeException('Das ist kein Plan aus archive:plan: '.$file);
        }

        $moves = [];

        while (($line = fgetcsv($handle, separator: ';', escape: '')) !== false) {
            if ($line === [null]) {
                continue;
            }

            $row = array_combine($head, $line);
            $moves[] = [
                'von' => $row['von'],
                'nach' => $row['nach'],
                // Eine schon getroffene Entscheidung wiegt mehr als der Ordner.
                'status' => $row['status'] === '' ? [] : Project::where('rel_path', $row['von'])
                    ->whereNull('status')->pluck('id')
                    ->mapWithKeys(fn (int $id): array => [$id => $row['status']])->all(),
            ];
        }

        fclose($handle);

        return $moves;
    }

    /**
     * Das Protokoll rückwärts. Zeilen, deren Umzug nie stattfand, weil der
     * Lauf dort abbrach, fallen heraus.
     *
     * @return array<int, array{von: string, nach: string, status: array<string, string|null>}>
     */
    private function undoMoves(string $file): array
    {
        return collect(File::lines($file))
            ->filter()
            ->map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR))
            ->reject(fn (array $move): bool => $this->exists($move['von']) && ! $this->exists($move['nach']))
            ->reverse()
            ->map(fn (array $move): array => [
                'von' => $move['nach'],
                'nach' => $move['von'],
                // Nur zurücknehmen, was seither niemand geändert hat.
                'status' => Project::whereIn('id', array_keys($move['status']))->get()
                    ->filter(fn (Project $project): bool => $project->status === $move['status'][$project->id])
                    ->mapWithKeys(fn (Project $project): array => [$project->id => null])->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{von: string, nach: string, status: array<string, string|null>}>  $moves
     * @return array<int, string>
     */
    private function problems(array $moves): array
    {
        $problems = [];
        $targets = [];

        if (Process::run(['pgrep', '-x', 'Logic Pro'])->successful()) {
            $problems[] = 'Logic Pro läuft. Erst beenden, sonst schreibt es an den alten Ort.';
        }

        foreach (Project::whereNotNull('working_user_id')->pluck('name') as $name) {
            $problems[] = 'Gerade in Arbeit: '.$name;
        }

        foreach ($moves as $move) {
            foreach (['von', 'nach'] as $side) {
                if ($move[$side] === '' || str_starts_with($move[$side], '/') || in_array('..', explode('/', $move[$side]), true)) {
                    $problems[] = 'Unzulässiger Pfad: '.$move[$side];
                }
            }

            if (! $this->exists($move['von'])) {
                $problems[] = 'Nicht gefunden: '.$move['von'];
            }

            $target = mb_strtolower($move['nach']);

            if ($this->exists($move['nach']) || isset($targets[$target])) {
                $problems[] = 'Ziel belegt: '.$move['nach'];
            }

            if (array_diff($move['status'], [...array_keys(Project::STATES), null]) !== []) {
                $problems[] = 'Unbekannter Status bei: '.$move['von'];
            }

            $targets[$target] = true;
        }

        return $problems;
    }

    /**
     * Erst das Protokoll, dann der Umzug: Bricht der Lauf ab, steht höchstens
     * eine Zeile zu viel darin, nie eine zu wenig.
     *
     * @param  array{von: string, nach: string, status: array<string, string|null>}  $move
     */
    private function move(array $move, string $log): void
    {
        File::append($log, json_encode($move, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        File::ensureDirectoryExists(dirname($this->root.'/'.$move['nach']));

        if (! rename($this->root.'/'.$move['von'], $this->root.'/'.$move['nach'])) {
            throw new RuntimeException('Verschieben gescheitert: '.$move['von']);
        }

        foreach (Project::where('rel_path', $move['von'])->orWhereLike('rel_path', $move['von'].'/%')->get() as $project) {
            // Unterstriche im Ordnernamen gelten bei LIKE als Platzhalter.
            if ($project->rel_path !== $move['von'] && ! str_starts_with($project->rel_path, $move['von'].'/')) {
                continue;
            }

            $path = $move['nach'].substr($project->rel_path, strlen($move['von']));
            $project->update([
                'rel_path' => $path,
                'name' => basename($path, '.logicx'),
                'folder' => dirname($path) === '.' ? '/' : dirname($path),
                ...(array_key_exists($project->id, $move['status']) ? ['status' => $move['status'][$project->id]] : []),
            ]);
        }
    }

    /**
     * Räumt nur Ordner weg, die der Umzug geleert hat. Alles mit Inhalt bleibt.
     *
     * @param  array<int, string>  $sources
     */
    private function removeEmptyFolders(array $sources): void
    {
        foreach (array_unique(array_map(dirname(...), $sources)) as $folder) {
            while ($folder !== '.' && is_dir($this->root.'/'.$folder)) {
                $path = $this->root.'/'.$folder;

                if (array_diff(scandir($path) ?: ['?'], ['.', '..', '.DS_Store']) !== []) {
                    break;
                }

                @unlink($path.'/.DS_Store');

                if (! @rmdir($path)) {
                    break;
                }

                $folder = dirname($folder);
            }
        }
    }

    private function exists(string $path): bool
    {
        return file_exists($this->root.'/'.$path);
    }
}
