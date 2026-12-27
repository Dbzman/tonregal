<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * Wer an diesem Rechner sitzt und wo die Logic-Projekte liegen.
 *
 * Steht bewusst in einer Datei und nicht in der Datenbank: Die ist nur ein
 * Abbild der Projekte und darf jederzeit gelöscht werden.
 */
class LocalSetup
{
    /**
     * Ob die Web-App als eigenständiges Programm läuft statt auf dem Server.
     */
    public static function active(): bool
    {
        return (bool) config('nativephp-internal.running');
    }

    public function name(): ?string
    {
        return $this->read()['name'] ?? null;
    }

    public function root(): ?string
    {
        return $this->read()['root'] ?? null;
    }

    /**
     * Der gemeinsame Ordner, in dem steht, wer gerade woran sitzt.
     */
    public function live(): ?string
    {
        return $this->read()['live'] ?? null;
    }

    /**
     * Kennung dieses Rechners, unabhängig vom Namen des Menschen davor.
     */
    public function machine(): string
    {
        $data = $this->read();

        if (! isset($data['machine'])) {
            $data['machine'] = bin2hex(random_bytes(6));
            $this->write($data);
        }

        return $data['machine'];
    }

    public function complete(): bool
    {
        return $this->name() !== null && $this->root() !== null && is_dir($this->root());
    }

    public function save(string $name, string $root, ?string $live = null): void
    {
        $this->write(array_filter([
            'name' => trim($name),
            'root' => rtrim($root, '/'),
            'live' => rtrim((string) $live, '/'),
            'machine' => $this->machine(),
        ]));

        $this->apply();
    }

    /**
     * Stellt das Archiv auf den gewählten Ordner ein.
     */
    public function apply(): void
    {
        config([
            'archive.root' => $this->root() ?? '',
            'archive.write_ids' => true,
            'archive.simple_login' => true,
        ]);
    }

    /**
     * @param  array<string, string>  $data
     */
    private function write(array $data): void
    {
        File::ensureDirectoryExists(dirname($this->path()));

        File::put($this->path(), json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ), lock: true);
    }

    /**
     * @return array{name?: string, root?: string, live?: string, machine?: string}
     */
    private function read(): array
    {
        $data = is_file($this->path()) ? json_decode((string) file_get_contents($this->path()), true) : null;

        return is_array($data) ? array_filter($data, fn (mixed $value): bool => is_string($value) && $value !== '') : [];
    }

    private function path(): string
    {
        return storage_path('app/einrichtung.json');
    }
}
