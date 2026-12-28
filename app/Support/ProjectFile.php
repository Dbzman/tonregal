<?php

namespace App\Support;

use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Die Datei im Projektpaket. Sie ist die Wahrheit über ID, Status, Notiz und
 * Verlauf, die Datenbank nur ein Abbild davon.
 *
 * Ohne Angaben steht dort nur die nackte ID, sonst JSON. Der Name bleibt
 * „.archive-id", weil für genau diese Datei geprüft ist, dass Logic sie beim
 * Sichern und Aufräumen stehen lässt.
 *
 * Datei und Datenbank werden bei jeder Änderung und jedem Scan zusammengeführt,
 * siehe ProjectState. Eine Änderung, die nicht geschrieben werden konnte, holt
 * deshalb der nächste Scan nach, und was von einem anderen Rechner kommt, geht
 * nicht verloren.
 */
class ProjectFile
{
    public const PATH = 'Resources/.archive-id';

    /**
     * @return array{id: string, updated_at?: string, status?: ?string, note?: ?string, history?: array<int, array<string, mixed>>}|null
     */
    public function read(string $dir): ?array
    {
        $file = $dir.'/'.self::PATH;

        return is_file($file) ? $this->parse((string) @file_get_contents($file)) : null;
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
        $this->stamp($project, $this->nextStamp($project));

        $dir = $this->directory($project);

        // Liegt dort inzwischen ein anderes Paket, klärt das erst der Scan.
        if ($dir !== null && $project->uid !== null) {
            $this->sync($dir, $project);
        }
    }

    /**
     * Ersetzt den Text eines Kommentars. Datum und Platz bleiben.
     */
    public function editComment(Activity $comment, string $body): void
    {
        DB::transaction(function () use ($comment, $body): void {
            $this->markRemoved($comment);
            $comment->update(['body' => $body, 'meta' => [...$comment->meta ?? [], 'edited' => $this->format(now())]]);
        });

        $this->changed($comment->project);
    }

    public function removeComment(Activity $comment): void
    {
        DB::transaction(function () use ($comment): void {
            $this->markRemoved($comment);
            $comment->delete();
        });

        $this->changed($comment->project);
    }

    private function markRemoved(Activity $comment): void
    {
        $comment->project->activities()->create([
            'user_id' => $comment->user_id,
            'kind' => ProjectState::REMOVED,
            'source' => 'app',
            'meta' => ['ref' => ProjectState::fingerprint($this->entry($comment))],
        ]);
    }

    /**
     * Führt Eintrag, Paket und Konfliktdateien zusammen. Setzt voraus, dass
     * die ID im Paket zu diesem Projekt gehört.
     */
    public function sync(string $dir, Project $project): void
    {
        $data = $this->read($dir);

        if ($data === null || $data['id'] !== $project->uid) {
            return;
        }

        $this->stampEarlierDecisions($project);

        $inFile = ProjectState::fromArray($data);
        $known = $this->state($project);
        $merged = $inFile->merge($known);
        $conflicts = $this->conflicts($dir);

        foreach ($conflicts as $conflict) {
            if ($this->belongsTo($conflict, $project)) {
                $merged = $merged->merge($conflict);
            }
        }

        if (! $merged->equals($known)) {
            $this->import($project, $merged);
        }

        // Erst wenn alles in der Projektdatei steht, darf die Kopie weg.
        if (config('archive.write_ids') && ($merged->equals($inFile) || $this->put($dir, $merged->encode()))) {
            foreach (array_keys($conflicts) as $path) {
                @unlink($path);
            }
        }
    }

    /**
     * Was Syncthing beiseitegelegt hat, weil zwei Rechner dieselbe Datei
     * geändert haben. Unlesbares bleibt liegen.
     *
     * @return array<string, ProjectState>
     */
    public function conflicts(string $dir): array
    {
        $found = [];

        foreach (@scandir($dir.'/Resources') ?: [] as $name) {
            if (preg_match('/^(\.archive-id)?\.sync-conflict-\d{8}-\d{6}-[A-Z0-9]{7}(\.archive-id)?$/', $name) !== 1 || ! str_contains($name, '.archive-id')) {
                continue;
            }

            $data = $this->parse((string) @file_get_contents($dir.'/Resources/'.$name));

            if ($data !== null) {
                $found[$dir.'/Resources/'.$name] = ProjectState::fromArray($data);
            }
        }

        return $found;
    }

    /**
     * Schreibt den Eintrag ins Paket, ohne auf das zu achten, was dort steht.
     */
    public function write(string $dir, Project $project): bool
    {
        return config('archive.write_ids') && $project->uid !== null
            && $this->put($dir, $this->state($project)->encode());
    }

    /**
     * Schreibt über eine Zwischendatei, damit nie eine halbe Datei dasteht.
     * Namen mit „.syncthing." lässt Syncthing beim Abgleich aus.
     */
    private function put(string $dir, string $content): bool
    {
        $target = $dir.'/'.self::PATH;

        if (is_file($target) && @file_get_contents($target) === $content) {
            return true;
        }

        $temporary = $dir.'/Resources/.syncthing.archive-id.tmp';

        if (@file_put_contents($temporary, $content) !== strlen($content) || ! @rename($temporary, $target)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    /**
     * @return array{id: string, updated_at?: string, status?: ?string, note?: ?string, history?: array<int, array<string, mixed>>}|null
     */
    private function parse(string $content): ?array
    {
        $content = trim($content);

        if ($content === '') {
            return null;
        }

        if (! str_starts_with($content, '{')) {
            return ['id' => $content];
        }

        $data = json_decode($content, true);

        return is_array($data) && is_string($data['id'] ?? null) && $data['id'] !== '' ? $data : null;
    }

    /**
     * Haben zwei Rechner ein neues Projekt zugleich entdeckt, trägt die Kopie
     * eine andere ID. Gehört die zu einem anderen Projekt, wurde das Paket
     * samt Konfliktdatei kopiert.
     */
    private function belongsTo(ProjectState $conflict, Project $project): bool
    {
        return $conflict->id === $project->uid
            || Project::where('uid', $conflict->id)->doesntExist();
    }

    private function state(Project $project): ProjectState
    {
        if ($project->annotated_at === null) {
            return new ProjectState($project->uid);
        }

        return new ProjectState(
            $project->uid,
            $project->annotated_at,
            $project->status,
            $project->note,
            $this->activities($project)->map($this->entry(...))->all(),
        );
    }

    /**
     * @return Collection<int, Activity>
     */
    private function activities(Project $project): Collection
    {
        return $project->activities()->reorder()->with('user')
            ->whereIn('kind', ProjectState::KINDS)
            ->orderBy('created_at')->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, string>
     */
    private function entry(Activity $activity): array
    {
        return ProjectState::entry([
            'at' => $activity->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'by' => $activity->user->name ?? $activity->meta['by'] ?? null,
            'kind' => $activity->kind,
            'from' => $activity->meta['from'] ?? null,
            'to' => $activity->meta['to'] ?? null,
            'text' => $activity->body,
            'edited' => $activity->meta['edited'] ?? null,
            'ref' => $activity->meta['ref'] ?? null,
        ]);
    }

    /**
     * Ohne Ereignisse, sonst stünde jeder Scan als Entscheidung im Verlauf.
     */
    private function import(Project $project, ProjectState $state): void
    {
        $project->updateQuietly([
            'status' => $state->status,
            'note' => $state->note,
            'annotated_at' => $state->updatedAt,
        ]);

        $removed = array_flip(array_column($state->history, 'ref'));

        [$outdated, $current] = $this->activities($project)->partition(fn (Activity $activity): bool => $activity->kind === 'comment'
            && isset($removed[ProjectState::fingerprint($this->entry($activity))]));

        $known = $current->countBy(fn (Activity $activity): string => ProjectState::key($this->entry($activity)))->all();

        foreach ($state->history as $entry) {
            $key = ProjectState::key($entry);

            if (($known[$key] ?? 0) > 0) {
                $known[$key]--;

                continue;
            }

            // Bearbeitet: Wer den Kommentar schon gelesen hat, soll ihn nicht als neu sehen.
            $previous = isset($entry['edited']) ? $outdated->first(function (Activity $activity) use ($entry): bool {
                $before = $this->entry($activity);

                return $before['at'] === $entry['at'] && ($before['by'] ?? null) === ($entry['by'] ?? null);
            }) : null;

            if ($previous !== null) {
                $outdated = $outdated->reject(fn (Activity $activity): bool => $activity->is($previous));
                $previous->updateQuietly(['body' => $entry['text'] ?? null, 'meta' => [...$previous->meta ?? [], 'edited' => $entry['edited']]]);

                continue;
            }

            $by = $entry['by'] ?? null;
            $user = $by === null ? null : User::where('name', $by)->first();
            $at = Carbon::parse($entry['at']);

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
                    'edited' => $entry['edited'] ?? null,
                    'ref' => $entry['ref'] ?? null,
                ], fn (mixed $value): bool => $value !== null) ?: null,
            ]);
            $activity->created_at = $at;
            $activity->updated_at = $at;
            $activity->saveQuietly();
        }

        $outdated->each(fn (Activity $activity): ?bool => $activity->deleteQuietly());
    }

    /**
     * Entschieden, bevor es Angaben in der Datei gab.
     */
    private function stampEarlierDecisions(Project $project): void
    {
        if ($project->annotated_at !== null) {
            return;
        }

        $last = $this->activities($project)->last()?->created_at;

        if ($last !== null || $project->status !== null || $project->note !== null) {
            $this->stamp($project, $this->format($last ?? now()));
        }
    }

    /**
     * Geht die Uhr des anderen Rechners vor, liegt dessen Stand für uns in der
     * Zukunft. Was wir danach entscheiden, muss trotzdem jünger sein.
     */
    private function nextStamp(Project $project): string
    {
        $now = $this->format(now());

        return $project->annotated_at !== null && $project->annotated_at >= $now
            ? $this->format(Carbon::parse($project->annotated_at)->addMillisecond())
            : $now;
    }

    private function format(CarbonInterface $time): string
    {
        return $time->copy()->utc()->format('Y-m-d\TH:i:s.v\Z');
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
