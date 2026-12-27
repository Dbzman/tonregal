<?php

namespace App\Support;

use App\Models\Project;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/**
 * Übernimmt von selbst, was von einem anderen Rechner kommt oder in Logic
 * entsteht. Läuft jede Minute und liest nur, was sich geändert hat.
 */
class ArchiveWatch
{
    private const FILES = 'waechter.projektdateien';

    private const SEEN = 'waechter.gesehen';

    private const SCANNED = 'waechter.eingelesen';

    public function __construct(private ProjectFile $file, private OpenInLogic $logic) {}

    public function run(): void
    {
        $root = rtrim((string) config('archive.root'), '/');

        if ($root === '' || ! is_dir($root)) {
            return;
        }

        $open = $this->logic->projects();

        $this->readDecisions($root, $open);

        // Beim Einlesen bekommen neue Pakete eine ID. Das wartet, bis niemand
        // daran arbeitet.
        if ($open === []) {
            $this->scanWhenSettled($root);
        }
    }

    /**
     * @param  list<string>  $open
     */
    private function readDecisions(string $root, array $open): void
    {
        $before = Cache::get(self::FILES, []);
        $after = [];

        foreach (Project::whereNull('missing_since')->whereNotNull('uid')->get() as $project) {
            $dir = $root.'/'.$project->rel_path;
            $known = $before[$project->id] ?? null;

            if (in_array($project->rel_path, $open, true)) {
                $after[$project->id] = $known;

                continue;
            }

            if ($this->fingerprint($dir) !== $known || $this->file->conflicts($dir) !== []) {
                $this->file->sync($dir, $project);
            }

            $after[$project->id] = $this->fingerprint($dir);
        }

        if ($after !== $before) {
            Cache::forever(self::FILES, $after);
        }
    }

    /**
     * Neue, verschobene, gelöschte und neu gesicherte Projekte. Erst wenn der
     * Ordner eine Minute lang gleich aussieht: Kommt ein Projekt gerade erst
     * an, fehlt seine Projektdatei vielleicht noch, und es bekäme hier eine
     * zweite ID.
     */
    private function scanWhenSettled(string $root): void
    {
        $now = $this->overview($root);
        $settled = Cache::get(self::SEEN) === $now;

        Cache::forever(self::SEEN, $now);

        if ($settled && Cache::get(self::SCANNED) !== $now) {
            Artisan::call('archive:scan');
            Cache::forever(self::SCANNED, $now);
        }
    }

    private function overview(string $root): string
    {
        $parts = [$root];

        foreach (Packages::in($root) as $dir) {
            $parts[] = $dir.'|'.$this->file->readId($dir);

            foreach (@scandir($dir.'/Alternatives') ?: [] as $variant) {
                $stat = @stat($dir.'/Alternatives/'.$variant.'/ProjectData');

                if ($stat !== false) {
                    $parts[] = $variant.'|'.$stat['mtime'].'|'.$stat['size'];
                }
            }
        }

        return sha1(implode("\n", $parts));
    }

    private function fingerprint(string $dir): ?string
    {
        $content = @file_get_contents($dir.'/'.ProjectFile::PATH);

        return $content === false ? null : sha1($content);
    }
}
