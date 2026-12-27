<?php

namespace App\Support;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;

/**
 * Das Syncthing auf diesem Rechner, bedient über sein eigenes Programm. Das
 * kennt den API-Schlüssel selbst, Tonregal bekommt ihn nie zu sehen.
 */
class Syncthing
{
    /** Falls es ohne vollen Pfad gestartet wurde. */
    private const USUAL = ['/opt/homebrew/bin/syncthing', '/usr/local/bin/syncthing'];

    /**
     * Wo das laufende Syncthing liegt, oder null, wenn keines läuft.
     */
    public function program(): ?string
    {
        $list = Process::timeout(10)->run(['/bin/ps', '-axo', 'comm='])->output();

        if (preg_match('~^(/.*/)?syncthing\s*$~m', $list, $match) !== 1) {
            return null;
        }

        return isset($match[1]) ? trim($match[0]) : collect(self::USUAL)->first(fn (string $path): bool => is_executable($path));
    }

    /**
     * @return array<string, string>|null Pfad je Ordner-Kennung, null ohne Antwort
     */
    public function folders(string $program): ?array
    {
        $list = $this->run($program, ['list']);

        if ($list === null) {
            return null;
        }

        $folders = [];

        foreach (array_filter(explode("\n", $list)) as $id) {
            $path = $this->run($program, [$id, 'path', 'get']);

            if ($path === null) {
                return null;
            }

            $folders[$id] = $this->absolute($path);
        }

        return $folders;
    }

    public function isPaused(string $program, string $folder): ?bool
    {
        return match ($this->run($program, [$folder, 'paused', 'get'])) {
            'true' => true,
            'false' => false,
            default => null,
        };
    }

    public function setPaused(string $program, string $folder, bool $paused): bool
    {
        return $this->run($program, [$folder, 'paused', 'set', $paused ? 'true' : 'false']) !== null;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function run(string $program, array $arguments): ?string
    {
        try {
            $result = Process::timeout(5)->run([$program, 'cli', 'config', 'folders', ...$arguments]);
        } catch (ProcessTimedOutException) {
            return null;
        }

        return $result->successful() ? trim($result->output()) : null;
    }

    private function absolute(string $path): string
    {
        $path = str_starts_with($path, '~/') ? getenv('HOME').substr($path, 1) : $path;

        return rtrim(realpath($path) ?: $path, '/');
    }
}
