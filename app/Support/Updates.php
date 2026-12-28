<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Neue Versionen von Tonregal, veröffentlicht als Release auf GitHub.
 *
 * Der Updater von NativePHP verlangt eine Entwickler-ID von Apple. Deshalb
 * tauscht ein eigenes kleines Skript das Programm aus.
 *
 * @phpstan-type Release array{version: string, notes: string, url: string, sha256: string}
 */
class Updates
{
    private const FOUND = 'update.gefunden';

    private const CHECKED = 'update.geprueft';

    /** So lange darf das Laden dauern, bis es als hängengeblieben gilt. */
    private const DOWNLOAD_MINUTES = 60;

    public function __construct(private AppProcess $app, private OpenInLogic $logic, private Bounces $bounces, private BounceQueue $queue) {}

    public function current(): string
    {
        return (string) config('nativephp.version');
    }

    public function checkIfDue(): void
    {
        if (! Cache::has(self::CHECKED)) {
            $this->check();
        }
    }

    /**
     * Fragt GitHub nach der neuesten Version. Es geht nichts über den Rechner
     * oder das Archiv mit.
     *
     * @return bool ob GitHub geantwortet hat
     */
    public function check(): bool
    {
        try {
            $answer = Http::timeout(8)->withUserAgent('Tonregal')->acceptJson()->get((string) config('archive.updates'));
        } catch (ConnectionException) {
            $answer = null;
        }

        $reached = $answer?->successful() ?? false;
        Cache::put(self::CHECKED, true, $reached ? now()->addHours(6) : now()->addHour());

        if ($reached) {
            Cache::forever(self::FOUND, $this->release((array) $answer->json()));
        }

        return $reached;
    }

    /**
     * @return Release|null nur, wenn sie neuer ist als die laufende
     */
    public function available(): ?array
    {
        $release = Cache::get(self::FOUND);

        return is_array($release) && version_compare($release['version'], $this->current(), '>') ? $release : null;
    }

    /**
     * Was dem Einspielen gerade im Weg steht.
     */
    public function obstacle(): ?string
    {
        $path = $this->app->path();

        return match (true) {
            $path === null => 'Updates gibt es nur im fertigen Programm.',
            str_starts_with($path, '/Volumes/') || str_contains($path, '/AppTranslocation/') || ! is_writable(dirname($path)) => 'Zieh Tonregal zuerst in den Ordner „Programme" und öffne es dort.',
            $this->queue->isActive() => 'Es werden gerade viele Projekte gebounct. Warte, bis sie fertig sind, oder halte sie an.',
            $this->bounces->isRunning() => 'Es läuft noch ein Bounce. Warte, bis er fertig ist.',
            $this->logic->projects() !== [] => 'Schließ zuerst dein Projekt und beende Logic. Tonregal startet beim Update kurz neu.',
            default => null,
        };
    }

    /**
     * Lädt im Hintergrund. Danach beendet sich Tonregal und startet neu.
     */
    public function install(): void
    {
        $release = $this->available();
        $app = $this->app->id();

        if ($release === null || $app === null || $this->obstacle() !== null || $this->isLoading()) {
            return;
        }

        File::ensureDirectoryExists(dirname($this->statePath()));
        File::put($this->statePath(), 'laedt');

        $this->app->detach(
            'update-einspielen.sh',
            (string) $app,
            (string) $this->app->path(),
            $release['url'],
            $release['sha256'],
            $release['version'],
            (string) config('nativephp.app_id'),
            $this->statePath(),
        );
    }

    public function isLoading(): bool
    {
        return $this->state() === 'laedt' && File::lastModified($this->statePath()) > now()->subMinutes(self::DOWNLOAD_MINUTES)->getTimestamp();
    }

    /**
     * Warum das letzte Update nicht geklappt hat, jeweils nur einmal.
     */
    public function takeFailure(): ?string
    {
        $state = $this->state();

        if (! str_starts_with($state, 'fehler: ')) {
            return null;
        }

        File::delete($this->statePath());

        return substr($state, strlen('fehler: '));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Release|null
     */
    private function release(array $data): ?array
    {
        $file = 'Tonregal-'.(php_uname('m') === 'arm64' ? 'arm64' : 'x64').'.zip';
        $asset = collect($data['assets'] ?? [])->firstWhere('name', $file);
        $version = ltrim((string) ($data['tag_name'] ?? ''), 'v');

        // Ohne Prüfsumme lieber kein Update als ein ungeprüftes.
        if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1
            || preg_match('/^sha256:([0-9a-f]{64})$/', (string) ($asset['digest'] ?? ''), $digest) !== 1
            || ! is_string($asset['browser_download_url'] ?? null)) {
            return null;
        }

        return [
            'version' => $version,
            'notes' => trim((string) ($data['body'] ?? '')),
            'url' => $asset['browser_download_url'],
            'sha256' => $digest[1],
        ];
    }

    private function state(): string
    {
        return is_file($this->statePath()) ? trim((string) @file_get_contents($this->statePath())) : '';
    }

    private function statePath(): string
    {
        return storage_path('app/update-stand');
    }
}
