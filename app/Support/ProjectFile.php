<?php

namespace App\Support;

use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Die Datei im Projektpaket. Sie ist die Wahrheit über ID, Status, Notiz und
 * Verlauf, die Datenbank nur ein Abbild davon.
 *
 * Ohne Angaben steht dort nur die nackte ID, sonst JSON. Der Name bleibt
 * „.archive-id", weil für genau diese Datei geprüft ist, dass Logic sie beim
 * Sichern und Aufräumen stehen lässt.
 *
 * Datei und Datenbank tragen denselben Zeitstempel. Der neuere Stand gewinnt,
 * bei Gleichstand die Datei. Eine Änderung, die nicht geschrieben werden
 * konnte, holt deshalb der nächste Scan nach.
 */
class ProjectFile
{
    public const PATH = 'Resources/.archive-id';

    /** Was in den Verlauf der Datei gehört. Sperren sind nur für den Moment. */
    private const KINDS = ['status', 'note', 'comment'];

    /**
     * @return array{id: string, updated_at?: string, status?: ?string, note?: ?string, history?: array<int, array<string, mixed>>}|null
     */
    public function read(string $dir): ?array
    {
        $file = $dir.'/'.self::PATH;
        $content = is_file($file) ? trim((string) @file_get_contents($file)) : '';

        if ($content === '') {
            return null;
        }

        if (! str_starts_with($content, '{')) {
            return ['id' => $content];
        }

        $data = json_decode($content, true);

        return is_array($data) && is_string($data['id'] ?? null) && $data['id'] !== '' ? $data : null;
    }

    public function readId(string $dir): ?string
    {
        return $this->read($dir)['id'] ?? null;
    }

    /**
     * Merkt sich, dass sich etwas geändert hat, und schreibt es ins Projekt.
     */
    public function changed(Project $project): void
    {
        $this->stamp($project, now()->utc()->format('Y-m-d\TH:i:s.v\Z'));

        $dir = $this->directory($project);

        // Liegt dort inzwischen ein anderes Paket, klärt das erst der Scan.
        if ($dir !== null && $project->uid !== null && $this->readId($dir) === $project->uid) {
            $this->write($dir, $project);
        }
    }

    /**
     * Gleicht ein Projekt mit seinem Paket ab. Setzt voraus, dass die ID im
     * Paket zu diesem Projekt gehört.
     */
    public function sync(string $dir, Project $project): void
    {
        $data = $this->read($dir);

        if ($data === null || $data['id'] !== $project->uid) {
            return;
        }

        $inFile = $data['updated_at'] ?? null;

        if ($inFile !== null && $inFile >= (string) $project->annotated_at) {
            $this->import($project, $data, $inFile);

            return;
        }

        if ($project->annotated_at === null) {
            // Entschieden, bevor es Angaben in der Datei gab.
            $last = $project->activities()->whereIn('kind', self::KINDS)->first()?->created_at;

            if ($last === null && $project->status === null && $project->note === null) {
                return;
            }

            $this->stamp($project, ($last ?? now())->utc()->format('Y-m-d\TH:i:s.v\Z'));
        }

        $this->write($dir, $project);
    }

    /**
     * Schreibt über eine Zwischendatei, damit nie eine halbe Datei dasteht.
     * Namen mit „.syncthing." lässt Syncthing beim Abgleich aus.
     */
    public function write(string $dir, Project $project): bool
    {
        if (! config('archive.write_ids') || $project->uid === null) {
            return false;
        }

        $target = $dir.'/'.self::PATH;
        $content = $this->content($project);

        if (is_file($target) && @file_get_contents($target) === $content) {
            return true;
        }

        $temporary = $dir.'/Resources/.syncthing.archive-id.tmp';

        if (@file_put_contents($temporary, $content) !== strlen($content)) {
            @unlink($temporary);

            return false;
        }

        if (! @rename($temporary, $target)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    private function content(Project $project): string
    {
        if ($project->annotated_at === null) {
            return $project->uid;
        }

        return json_encode([
            'id' => $project->uid,
            'updated_at' => $project->annotated_at,
            'status' => $project->status,
            'note' => $project->note,
            'history' => $project->activities()->with('user')->whereIn('kind', self::KINDS)->get()
                ->reverse()->values()->map($this->entry(...))->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(Activity $activity): array
    {
        return array_filter([
            'at' => $activity->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'by' => $activity->user->name ?? $activity->meta['by'] ?? null,
            'kind' => $activity->kind,
            'from' => $activity->meta['from'] ?? null,
            'to' => $activity->meta['to'] ?? null,
            'text' => $activity->body,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Ohne Ereignisse, sonst stünde jeder Scan als Entscheidung im Verlauf.
     *
     * @param  array<string, mixed>  $data
     */
    private function import(Project $project, array $data, string $stamp): void
    {
        $status = $data['status'] ?? null;

        $project->updateQuietly([
            'status' => is_string($status) && array_key_exists($status, Project::STATES) ? $status : null,
            'note' => is_string($data['note'] ?? null) ? $data['note'] : null,
            'annotated_at' => $stamp,
        ]);

        $this->importHistory($project, is_array($data['history'] ?? null) ? $data['history'] : []);
    }

    /**
     * Ergänzt nur, was fehlt. Gleiche Einträge zählen, damit zwei in derselben
     * Sekunde nicht zu einem werden.
     *
     * @param  array<int, mixed>  $history
     */
    private function importHistory(Project $project, array $history): void
    {
        $known = $project->activities()->with('user')->whereIn('kind', self::KINDS)->get()
            ->countBy(fn (Activity $activity): string => $this->key($this->entry($activity)))->all();

        foreach ($history as $entry) {
            if (! is_array($entry) || ! in_array($entry['kind'] ?? null, self::KINDS, true) || ! is_string($entry['at'] ?? null)) {
                continue;
            }

            $key = $this->key($entry);

            if (($known[$key] ?? 0) > 0) {
                $known[$key]--;

                continue;
            }

            $by = $entry['by'] ?? null;
            $user = $by === null ? null : User::where('name', $by)->first();
            $at = rescue(fn (): Carbon => Carbon::parse($entry['at']), null, false);

            if ($at === null) {
                continue;
            }

            $activity = new Activity([
                'project_id' => $project->id,
                'user_id' => $user?->id,
                'kind' => $entry['kind'],
                'source' => 'app',
                'body' => $entry['text'] ?? null,
                'meta' => array_filter([
                    'from' => $entry['from'] ?? null,
                    'to' => $entry['to'] ?? null,
                    'by' => $user === null ? $by : null,
                ], fn (mixed $value): bool => $value !== null) ?: null,
            ]);
            $activity->created_at = $at;
            $activity->updated_at = $at;
            $activity->saveQuietly();
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function key(array $entry): string
    {
        ksort($entry);

        return (string) json_encode($entry);
    }

    private function stamp(Project $project, string $stamp): void
    {
        Project::whereKey($project->id)->toBase()->update(['annotated_at' => $stamp]);
        $project->setAttribute('annotated_at', $stamp)->syncOriginalAttribute('annotated_at');
    }

    private function directory(Project $project): ?string
    {
        $root = rtrim((string) config('archive.root'), '/');
        $dir = $root.'/'.$project->rel_path;

        return $root !== '' && is_dir($dir) ? $dir : null;
    }
}
