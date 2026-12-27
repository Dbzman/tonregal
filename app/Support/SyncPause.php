<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Hält den Ordner mit den Logic-Projekten in Syncthing an, solange daraus
 * eines offen ist. Sonst könnte eine fremde Änderung in ein Paket geschrieben
 * werden, das Logic gerade im Speicher hat.
 *
 * Was wir anhalten, steht in einer Liste auf der Platte. Eine Pause, die dort
 * fehlt, hat jemand von Hand gesetzt, und die bleibt unangetastet.
 */
class SyncPause
{
    private const PATHS = 'syncthing.ordner';

    private const GUARDED = 'syncthing.wache';

    public function __construct(private Syncthing $syncthing, private LocalSetup $setup) {}

    /**
     * Gleicht den Zustand mit dem ab, was offen ist. Läuft jede Minute und
     * räumt so auch nach einem Absturz auf.
     *
     * @param  list<string>  $open  Pfade unterhalb des Archivs
     */
    public function apply(array $open): void
    {
        $open = $this->setup->pausesSync() ? $open : [];

        if ($open === [] && $this->ours() === []) {
            return;
        }

        try {
            Cache::lock('syncthing.pause', 60)->block(5, fn () => $this->settle($open));
        } catch (LockTimeoutException) {
            // Der andere Lauf ist schon dabei, der nächste kommt in einer Minute.
        }
    }

    /**
     * Was im Menü dazu steht, oder null, wenn Syncthing das Archiv hier nicht
     * abgleicht.
     *
     * @return 'laeuft'|'von-uns'|'von-hand'|null
     */
    public function state(): ?string
    {
        $program = $this->syncthing->program();
        $folder = $program === null ? null : array_key_first($this->containing($this->folders($program) ?? [], $this->root()));

        if ($folder === null) {
            return null;
        }

        return match ($this->syncthing->isPaused($program, (string) $folder)) {
            true => in_array((string) $folder, $this->ours(), true) ? 'von-uns' : 'von-hand',
            false => 'laeuft',
            null => null,
        };
    }

    /**
     * @param  list<string>  $open
     */
    private function settle(array $open): void
    {
        $program = $this->syncthing->program();
        $folders = $program === null ? null : $this->folders($program);

        if ($folders === null) {
            return;
        }

        $needed = [];

        foreach ($open as $path) {
            $needed += $this->containing($folders, $this->root().'/'.$path);
        }

        foreach (array_unique([...array_map(strval(...), array_keys($needed)), ...$this->ours()]) as $folder) {
            if (! isset($folders[$folder])) {
                $this->forget($folder);

                continue;
            }

            $paused = $this->syncthing->isPaused($program, $folder);

            if ($paused === null) {
                continue;
            }

            isset($needed[$folder])
                ? $this->hold($program, $folder, $paused)
                : $this->release($program, $folder, $paused);
        }
    }

    /**
     * Steht der Ordner auf unserer Liste und läuft trotzdem, hat ihn jemand
     * von Hand fortgesetzt. Das gilt, bis nichts mehr offen ist.
     */
    private function hold(string $program, string $folder, bool $paused): void
    {
        $ours = in_array($folder, $this->ours(), true);

        if ($paused !== $ours) {
            return;
        }

        $app = $this->appProcess();

        // Nach einem Absturz läuft unser Zeitplaner allein weiter. Ohne das
        // Programm gäbe niemand den Ordner verlässlich wieder frei.
        if ($app === null) {
            return;
        }

        if ($ours) {
            // Noch angehalten vom letzten Mal, etwa nach einem Neustart.
            if (Cache::get(self::GUARDED) !== $app) {
                $this->postGuard($program, $app);
            }

            return;
        }

        // Erst merken, dann anhalten: Umgekehrt bliebe der Ordner nach einem
        // Absturz dazwischen für immer stehen.
        $this->remember($folder);

        if ($this->syncthing->setPaused($program, $folder, true)) {
            $this->postGuard($program, $app);
        } elseif ($this->syncthing->isPaused($program, $folder) === false) {
            $this->forget($folder);
        }
    }

    private function release(string $program, string $folder, bool $paused): void
    {
        if (! $paused || $this->syncthing->setPaused($program, $folder, false)) {
            $this->forget($folder);
        }
    }

    /**
     * Beim Beenden schaltet NativePHP zuerst das PHP ab. Deshalb wartet ein
     * eigener kleiner Prozess, bis Tonregal weg ist, und gibt dann frei.
     */
    private function postGuard(string $program, int $app): void
    {
        Process::timeout(10)->run(['/bin/sh', '-c', 'nohup /bin/sh "$@" </dev/null >/dev/null 2>&1 &', 'tonregal', resource_path('sync-fortsetzen.sh'), (string) $app, $program, $this->listPath()]);
        Cache::forever(self::GUARDED, $app);
    }

    /**
     * Das Programm, in dem dieses PHP läuft.
     */
    private function appProcess(): ?int
    {
        preg_match_all('~^\s*(\d+)\s+(\d+)\s+(.+?)\s*$~m', Process::timeout(10)->run(['/bin/ps', '-axo', 'pid=,ppid=,comm='])->output(), $rows, PREG_SET_ORDER);
        $processes = array_column($rows, null, 1);

        for ($pid = (string) getmypid(); isset($processes[$pid]); $pid = $processes[$pid][2]) {
            if (preg_match('~\.app/Contents/MacOS/[^/]+$~', $processes[$pid][3]) === 1) {
                return (int) $pid;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>|null
     */
    private function folders(string $program): ?array
    {
        $folders = Cache::get(self::PATHS) ?? $this->syncthing->folders($program);

        if ($folders !== null && ! Cache::has(self::PATHS)) {
            Cache::put(self::PATHS, $folders, 600);
        }

        return $folders;
    }

    /**
     * @param  array<string, string>  $folders
     * @return array<string, string>
     */
    private function containing(array $folders, string $path): array
    {
        return array_filter($folders, fn (string $folder): bool => str_starts_with($path.'/', $folder.'/'));
    }

    private function root(): string
    {
        $root = rtrim((string) config('archive.root'), '/');

        return realpath($root) ?: $root;
    }

    /**
     * @return list<string>
     */
    private function ours(): array
    {
        return is_file($this->listPath()) ? array_values(array_filter(explode("\n", (string) file_get_contents($this->listPath())))) : [];
    }

    private function remember(string $folder): void
    {
        $this->write([...$this->ours(), $folder]);
    }

    private function forget(string $folder): void
    {
        $this->write(array_diff($this->ours(), [$folder]));
    }

    /**
     * @param  array<int, string>  $folders
     */
    private function write(array $folders): void
    {
        if ($folders === []) {
            File::delete($this->listPath());

            return;
        }

        File::ensureDirectoryExists(dirname($this->listPath()));
        File::put($this->listPath(), implode("\n", array_unique($folders))."\n");
    }

    private function listPath(): string
    {
        return storage_path('app/syncthing-angehalten');
    }
}
