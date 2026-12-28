<?php

namespace App\Support;

use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Welche Projekte Logic auf diesem Rechner gerade offen hat.
 *
 * Es gibt zwei Spuren, und keine reicht allein: Audiodateien hält Logic
 * offen, aber nicht jedes Projekt hat welche. Und beim Öffnen legt es einen
 * Autosave-Ordner an, oft leer, der nach dem Sichern erst einmal fehlt.
 * Deshalb gilt das zuletzt Gesehene weiter, bis Logic endet oder ein anderes
 * Projekt auftaucht. Lieber zu lange „offen" als zu kurz.
 */
class OpenInLogic
{
    private const SEEN = 'logic.zuletzt-gesehen';

    /**
     * @return list<string> Pfade unterhalb des Archivs
     */
    public function projects(): array
    {
        $logic = $this->process();

        if ($logic === null) {
            Cache::forget(self::SEEN);

            return [];
        }

        $open = array_values(array_unique([...$this->withOpenFiles($logic['pid']), ...$this->withAutosave($logic['since'])]));
        sort($open);

        if ($open !== []) {
            Cache::forever(self::SEEN, ['pid' => $logic['pid'], 'projects' => $open]);

            return $open;
        }

        $seen = Cache::get(self::SEEN);

        return ($seen['pid'] ?? null) === $logic['pid'] ? $seen['projects'] : [];
    }

    public function isRunning(): bool
    {
        return $this->process() !== null;
    }

    /**
     * @return array{pid: int, since: int}|null
     */
    private function process(): ?array
    {
        $list = Process::timeout(10)->env(['LC_ALL' => 'C', 'TZ' => 'UTC'])->run(['/bin/ps', '-axo', 'pid=,lstart=,comm='])->output();

        if (preg_match('~^\s*(\d+)\s+(\w{3} \w{3}\s+\d+ [\d:]{8} \d{4})\s+.*/MacOS/Logic Pro\s*$~m', $list, $match) !== 1) {
            return null;
        }

        return ['pid' => (int) $match[1], 'since' => CarbonImmutable::parse($match[2].' UTC')->getTimestamp()];
    }

    /**
     * @return list<string>
     */
    private function withOpenFiles(int $pid): array
    {
        // Ohne UTF-8 schreibt lsof Umlaute als \xc3\xa4.
        $files = Process::timeout(15)->env(['LC_ALL' => 'en_US.UTF-8'])->run(['/usr/sbin/lsof', '-nP', '-p', (string) $pid, '-Fn'])->output();
        $prefix = 'n'.$this->root().'/';
        $open = [];

        foreach (explode("\n", $files) as $line) {
            $end = strpos($line, '.logicx/');

            if ($end !== false && str_starts_with($line, $prefix)) {
                $open[] = substr($line, strlen($prefix), $end + strlen('.logicx') - strlen($prefix));
            }
        }

        return $open;
    }

    /**
     * Autosave-Ordner von vor dem Start von Logic sind Reste eines Absturzes.
     * Öffnet man so ein Projekt wieder, nutzt Logic den alten Ordner weiter,
     * ohne ihn anzufassen. Dann verrät es nur das Paket selbst.
     *
     * @return list<string>
     */
    private function withAutosave(int $since): array
    {
        return Project::query()
            ->whereNull('missing_since')
            ->pluck('rel_path')
            ->filter(function (string $path) use ($since): bool {
                $folders = glob($this->escape($this->root().'/'.$path).'/Alternatives/*/Autosave', GLOB_ONLYDIR) ?: [];

                foreach ($folders as $folder) {
                    if (File::isDirectory($folder) && File::lastModified($folder) >= $since) {
                        return true;
                    }
                }

                return $folders !== [] && $this->lastOpened($path) >= $since;
            })
            ->values()
            ->all();
    }

    /**
     * Wann macOS das Paket zuletzt geöffnet hat: Sekunden und Nanosekunden,
     * je acht Byte.
     */
    private function lastOpened(string $path): int
    {
        $hex = Process::timeout(5)->run(['/usr/bin/xattr', '-px', 'com.apple.lastuseddate#PS', $this->root().'/'.$path])->output();
        $bytes = @hex2bin((string) preg_replace('/\s+/', '', $hex));

        return $bytes !== false && strlen($bytes) >= 8 ? unpack('P', $bytes)[1] : 0;
    }

    private function root(): string
    {
        return rtrim((string) config('archive.root'), '/');
    }

    private function escape(string $path): string
    {
        return addcslashes($path, '*?[]{}\\');
    }
}
