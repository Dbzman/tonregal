<?php

namespace App\Support;

use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Native\Desktop\Facades\Notification;

/**
 * Erzeugt die Audiodatei zu einem Projekt.
 *
 * Die Arbeit macht das Hilfsprogramm „Tonregal Bounce", siehe
 * mac/Bounce/main.swift. Es läuft für sich weiter und schreibt seinen Stand in
 * eine Datei. Hier wird es gestartet und das Ergebnis abgeholt.
 *
 * @phpstan-type Order array{project: int, name: string, file: string, user: int|null, at: int, queued: bool}
 * @phpstan-type Result array{ok: bool, name: string, text: string|null, notices: list<string>}
 */
class Bounces
{
    private const RESULT = 'bounce.ergebnis';

    private const HELPER = 'Tonregal Bounce.app';

    private const HELPER_ID = 'eu.dbzman-online.tonregal.bounce';

    /** So lange darf das Hilfsprogramm brauchen, bis es sich zum ersten Mal meldet. */
    private const START_SECONDS = 60;

    public function __construct(private OpenInLogic $logic) {}

    /**
     * Was einem Bounce gerade im Weg steht.
     */
    public function obstacle(Project $project, bool $isQueued = false): ?string
    {
        return match (true) {
            ! $this->isAvailable() => 'Bounces gibt es nur im fertigen Programm.',
            ! $isQueued && app(BounceQueue::class)->isActive() => 'Es werden gerade viele Projekte gebounct. Halte das zuerst an.',
            $this->isRunning() => 'Es läuft schon ein Bounce.',
            $this->logic->isRunning() => 'Beende zuerst Logic. Tonregal öffnet es für den Bounce selbst.',
            ! is_dir($this->root().'/'.$project->rel_path) => 'Das Projekt liegt nicht mehr dort.',
            is_file($this->folder().'/'.$this->fileName($project)) => 'Im Ordner „Bounces" liegt schon eine Datei mit diesem Namen.',
            default => null,
        };
    }

    public function isAvailable(): bool
    {
        return is_dir($this->helperSource());
    }

    /**
     * Zeitplaner, Fenster und Warteschlange greifen auf dieselben Dateien zu,
     * aber nie gleichzeitig.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function exclusively(Closure $work): mixed
    {
        return FileLock::wait($this->workspace().'/zugriff.lock', $work);
    }

    /**
     * @return string|null warum es nicht losgeht
     */
    public function start(Project $project, ?int $user = null, bool $isQueued = false): ?string
    {
        return $this->exclusively(fn (): ?string => $this->startNow($project, $user ?? auth()->id(), $isQueued));
    }

    private function startNow(Project $project, ?int $user, bool $isQueued): ?string
    {
        $obstacle = $this->obstacle($project, $isQueued);

        if ($obstacle !== null) {
            return $obstacle;
        }

        $file = $this->fileName($project);

        File::ensureDirectoryExists($this->workspace());
        File::delete($this->statePath());
        Cache::forget(self::RESULT);

        File::put($this->orderPath(), json_encode([
            'project' => $project->id,
            'name' => $project->name,
            'file' => $file,
            'user' => $user,
            'at' => now()->getTimestamp(),
            'queued' => $isQueued,
        ], JSON_THROW_ON_ERROR));

        $started = $this->installHelper() && Process::timeout(20)->run([
            '/usr/bin/open', '-n', '-g', $this->helperPath(), '--args',
            $this->root().'/'.$project->rel_path,
            $this->workspace(),
            $this->folder().'/'.$file,
        ])->successful();

        if (! $started) {
            File::delete($this->orderPath());

            return 'Das Hilfsprogramm „Tonregal Bounce" ließ sich nicht starten.';
        }

        return null;
    }

    public function isRunning(): bool
    {
        return $this->order() !== null;
    }

    /**
     * Was gerade passiert, in einem Satz.
     */
    public function progress(): ?string
    {
        $order = $this->order();

        return $order === null ? null : match ($this->state()['stand'] ?? null) {
            'freigabe' => 'Erlaube „Tonregal Bounce" unter „Bedienungshilfen"',
            'oeffnet' => "Logic öffnet {$order['name']} …",
            'bounct' => "{$order['name']} wird gebounct …",
            'schneidet' => "{$order['name']} wird abgelegt …",
            default => 'Bounce startet …',
        };
    }

    public function needsPermission(): bool
    {
        return $this->isRunning() && ($this->state()['stand'] ?? null) === 'freigabe';
    }

    /**
     * Holt das Ergebnis ab, sobald eines da ist.
     */
    public function settle(): void
    {
        if ($this->isRunning()) {
            $this->exclusively(fn () => $this->settleNow());
        }
    }

    /**
     * Stellt Logics Bounce-Einstellungen zurück, wenn das Hilfsprogramm nicht
     * mehr dazu gekommen ist, etwa nach einem Absturz.
     */
    public function recover(): void
    {
        $this->exclusively(function (): void {
            if (! $this->isRunning() && $this->isAvailable() && is_file($this->workspace().'/logic-einstellungen.plist') && ! $this->logic->isRunning()) {
                Process::timeout(20)->run([$this->helperSource().'/Contents/MacOS/Tonregal Bounce', '--zuruecksetzen', $this->workspace()]);
            }
        });
    }

    private function settleNow(): void
    {
        $order = $this->order();

        if ($order === null) {
            return;
        }

        $state = $this->state();
        $failure = match ($state['stand'] ?? null) {
            'fertig' => is_file($this->folder().'/'.$order['file']) ? null : 'Die fertige Datei fehlt.',
            'fehler' => $state['text'] ?? 'Unbekannter Fehler.',
            default => $this->isAlive($state, $order) ? false : 'Der Bounce wurde unterbrochen.',
        };

        if ($failure === false) {
            return;
        }

        File::delete($this->orderPath());
        $this->discardCopies();
        $notices = array_values(array_unique(array_filter($state['hinweise'] ?? [], is_string(...))));

        if ($failure === null) {
            $this->attach($order, $notices);
        }

        // Bei vielen Projekten gibt es eine Meldung am Ende statt einer je Projekt.
        if ($order['queued'] ?? false) {
            app(BounceQueue::class)->record($order['project'], $order['name'], $failure, $notices, $state['grund'] ?? null);

            return;
        }

        Cache::put(self::RESULT, ['ok' => $failure === null, 'name' => $order['name'], 'text' => $failure, 'notices' => $notices], now()->addDay());

        Notification::title($failure === null ? 'Bounce fertig' : 'Der Bounce hat nicht geklappt')
            ->message($failure === null ? $order['name'].($notices === [] ? '' : ' (unvollständig)') : $order['name'].': '.$failure)
            ->show();
    }

    /**
     * Das letzte Ergebnis, jeweils nur einmal.
     *
     * @return Result|null
     */
    public function takeResult(): ?array
    {
        return Cache::pull(self::RESULT);
    }

    /**
     * Fehlt ein Plug-in, klingt der Bounce anders als gedacht. Das steht dann
     * im Verlauf und damit im Projekt, auch für den anderen Rechner.
     *
     * @param  Order  $order
     * @param  list<string>  $notices
     */
    private function attach(array $order, array $notices): void
    {
        $project = Project::find($order['project']);

        if ($project === null) {
            return;
        }

        $project->update(['bounce' => $order['file']]);

        if ($notices !== []) {
            $project->activities()->create([
                'user_id' => User::whereKey($order['user'])->value('id'),
                'kind' => 'comment',
                'source' => 'app',
                'body' => Activity::BOUNCE_NOTICE."\n".implode("\n", $notices),
            ]);
        }
    }

    /**
     * Der Name des Projekts, damit der nächste Scan die Datei zuordnet. Heißen
     * mehrere gleich, kommt der Anfang der ID dazu.
     */
    private function fileName(Project $project): string
    {
        $isShared = Project::whereKeyNot($project->id)->whereNull('missing_since')->pluck('name')
            ->contains(fn (string $name): bool => Str::lower($name) === Str::lower($project->name));

        return ($isShared && $project->uid !== null ? $project->bounceNameWithId() : $project->name).'.m4a';
    }

    /**
     * Das Hilfsprogramm liegt außerhalb von Tonregal, damit seine Freigabe ein
     * Update übersteht. Ersetzt wird es nur, wenn es sich geändert hat.
     */
    private function installHelper(): bool
    {
        $source = $this->helperSource();

        if ($this->checksum($source) === $this->checksum($this->helperPath())) {
            return true;
        }

        $before = is_dir($this->helperPath()) ? $this->signature($this->helperPath()) : null;
        File::deleteDirectory($this->helperPath());

        // Wer Tonregal freigegeben hat, hat auch diesen Teil davon freigegeben.
        if (! Process::timeout(30)->run(['/usr/bin/ditto', '--noqtn', $source, $this->helperPath()])->successful()) {
            return false;
        }

        // Ist die neue Fassung anders signiert, stünde die alte Freigabe weiter
        // auf „an", gälte aber nicht mehr. Ohne sie fragt macOS noch einmal.
        if ($before !== null && $before !== $this->signature($this->helperPath())) {
            Process::timeout(10)->run(['/usr/bin/tccutil', 'reset', 'Accessibility', self::HELPER_ID]);
        }

        return true;
    }

    /**
     * Woran macOS das Hilfsprogramm wiedererkennt: am Zertifikat, oder ohne
     * eines an genau dieser Fassung.
     */
    private function signature(string $app): string
    {
        return trim(Process::timeout(10)->run(['/usr/bin/codesign', '-d', '-r-', $app])->output());
    }

    private function checksum(string $app): string
    {
        return collect(['MacOS/Tonregal Bounce', 'Info.plist'])
            ->map(fn (string $file): string => (string) @sha1_file($app.'/Contents/'.$file))
            ->join('');
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  Order  $order
     */
    private function isAlive(array $state, array $order): bool
    {
        if (! is_int($state['pid'] ?? null)) {
            return $order['at'] > now()->subSeconds(self::START_SECONDS)->getTimestamp();
        }

        return str_contains(Process::timeout(5)->run(['/bin/ps', '-p', (string) $state['pid'], '-o', 'comm='])->output(), 'Tonregal Bounce');
    }

    /**
     * Nach einem Absturz können Projektkopie und Audiodatei liegengeblieben sein.
     */
    private function discardCopies(): void
    {
        foreach (File::glob($this->workspace().'/Tonregal-Bounce *') as $copy) {
            is_dir($copy) ? File::deleteDirectory($copy) : File::delete($copy);
        }
    }

    /**
     * @return Order|null
     */
    private function order(): ?array
    {
        return $this->read($this->orderPath());
    }

    /**
     * @return array{stand?: string, text?: string, hinweise?: list<string>, pid?: int, grund?: string}
     */
    private function state(): array
    {
        return $this->read($this->statePath()) ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(string $path): ?array
    {
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return is_array($data) ? $data : null;
    }

    private function root(): string
    {
        return rtrim((string) config('archive.root'), '/');
    }

    private function folder(): string
    {
        return $this->root().'/'.trim((string) config('archive.bounces'), '/');
    }

    private function workspace(): string
    {
        return storage_path('app/bounce');
    }

    private function helperSource(): string
    {
        return config('archive.bounce_helper') ?? resource_path(self::HELPER);
    }

    private function helperPath(): string
    {
        return $this->workspace().'/'.self::HELPER;
    }

    private function orderPath(): string
    {
        return $this->workspace().'/auftrag.json';
    }

    private function statePath(): string
    {
        return $this->workspace().'/stand.json';
    }
}
