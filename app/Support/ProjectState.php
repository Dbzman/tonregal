<?php

namespace App\Support;

use App\Models\Project;

/**
 * Status, Notiz und Verlauf eines Projekts zu einem Zeitpunkt.
 *
 * Zwei Rechner können dasselbe Projekt gleichzeitig ändern. Beim
 * Zusammenführen gilt für Status und Notiz jeweils die jüngste Entscheidung,
 * und der Verlauf behält alles, was niemand gelöscht hat. Beide Rechner müssen dabei unabhängig
 * voneinander zu derselben Datei kommen, sonst erzeugt das Zusammenführen
 * selbst den nächsten Konflikt.
 */
final readonly class ProjectState
{
    /** Was in den Verlauf der Datei gehört. Sperren sind nur für den Moment. */
    public const KINDS = ['status', 'note', 'comment', self::REMOVED];

    /**
     * Der Vermerk, dass es einen Kommentar nicht mehr gibt. Ohne ihn brächte
     * der andere Rechner ihn beim Zusammenführen zurück.
     */
    public const REMOVED = 'removed';

    private const FIELDS = ['at', 'by', 'kind', 'from', 'to', 'text', 'edited', 'ref'];

    /**
     * @param  list<array<string, string>>  $history
     */
    public function __construct(
        public string $id,
        public ?string $updatedAt = null,
        public ?string $status = null,
        public ?string $note = null,
        public array $history = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $status = $data['status'] ?? null;
        $history = [];

        foreach (is_array($data['history'] ?? null) ? $data['history'] : [] as $entry) {
            if (is_array($entry) && in_array($entry['kind'] ?? null, self::KINDS, true) && is_string($entry['at'] ?? null) && strtotime($entry['at']) !== false) {
                $history[] = self::entry($entry);
            }
        }

        return new self(
            $data['id'],
            is_string($data['updated_at'] ?? null) ? $data['updated_at'] : null,
            is_string($status) && array_key_exists($status, Project::STATES) ? $status : null,
            is_string($data['note'] ?? null) ? $data['note'] : null,
            $history,
        );
    }

    /**
     * Ein Verlaufseintrag in fester Form, damit gleiche auch gleich aussehen.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, string>
     */
    public static function entry(array $entry): array
    {
        $clean = [];

        foreach (self::FIELDS as $field) {
            if (is_string($entry[$field] ?? null)) {
                $clean[$field] = $entry[$field];
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, string>  $entry
     */
    public static function key(array $entry): string
    {
        return json_encode($entry, JSON_THROW_ON_ERROR);
    }

    /**
     * Woran ein Vermerk den Kommentar erkennt, ohne dessen Text zu behalten.
     *
     * @param  array<string, string>  $entry
     */
    public static function fingerprint(array $entry): string
    {
        return hash('sha256', self::key($entry));
    }

    /**
     * Die eigene ID bleibt, alles andere wird zusammengeführt.
     */
    public function merge(self $other): self
    {
        return new self(
            $this->id,
            max($this->updatedAt, $other->updatedAt),
            $this->newer($other, 'status')->status,
            $this->newer($other, 'note')->note,
            $this->mergedHistory($other),
        );
    }

    public function equals(self $other): bool
    {
        return $this->id === $other->id
            && $this->updatedAt === $other->updatedAt
            && $this->status === $other->status
            && $this->note === $other->note
            && $this->counted() == $other->counted();
    }

    public function encode(): string
    {
        if ($this->updatedAt === null) {
            return $this->id;
        }

        return json_encode([
            'id' => $this->id,
            'updated_at' => $this->updatedAt,
            'status' => $this->status,
            'note' => $this->note,
            'history' => $this->history,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    private function newer(self $other, string $kind): self
    {
        // Bei Gleichstand entscheidet notfalls der Inhalt, Hauptsache überall gleich.
        $order = strcmp($this->decidedAt($kind), $other->decidedAt($kind))
            ?: strcmp((string) $this->updatedAt, (string) $other->updatedAt)
            ?: strcmp((string) $this->{$kind}, (string) $other->{$kind});

        return $order >= 0 ? $this : $other;
    }

    /**
     * Wann über Status oder Notiz entschieden wurde. Nicht der Stempel der
     * Datei, denn den rückt auch ein bloßer Kommentar vor.
     */
    private function decidedAt(string $kind): string
    {
        $entries = array_filter($this->history, fn (array $entry): bool => $entry['kind'] === $kind);

        if ($entries === []) {
            // Aus der Zeit vor dem Verlauf: besser als nichts, aber älter als alles.
            return $this->{$kind} === null ? '' : '0';
        }

        $last = max(array_column($entries, 'at'));

        foreach ($entries as $entry) {
            if ($entry['at'] === $last && ($entry[$kind === 'status' ? 'to' : 'text'] ?? null) === $this->{$kind}) {
                return $last;
            }
        }

        // Von Hand geändert, der Verlauf weiß nichts davon.
        return (string) $this->updatedAt;
    }

    /**
     * @return list<array<string, string>>
     */
    private function mergedHistory(self $other): array
    {
        $removed = array_flip(array_column([...$this->history, ...$other->history], 'ref'));
        $ours = self::without($removed, $this->history);
        $others = self::without($removed, $other->history);

        if ($ours === $others) {
            return $ours;
        }

        $mine = self::count($ours);
        $theirs = self::count($others);
        $all = [];

        foreach ($mine + $theirs as $key => $ignored) {
            $all[$key] = max($mine[$key] ?? 0, $theirs[$key] ?? 0);
        }

        // Enthält eine Seite schon alles, bleibt ihre Reihenfolge stehen.
        if ($mine != $theirs) {
            if ($all == $mine) {
                return $ours;
            }

            if ($all == $theirs) {
                return $others;
            }
        }

        $merged = [];

        foreach ($all as $key => $count) {
            array_push($merged, ...array_fill(0, $count, json_decode($key, true, flags: JSON_THROW_ON_ERROR)));
        }

        usort($merged, fn (array $a, array $b): int => [$a['at'], self::key($a)] <=> [$b['at'], self::key($b)]);

        return $merged;
    }

    /**
     * @param  array<string, int>  $removed
     * @param  list<array<string, string>>  $history
     * @return list<array<string, string>>
     */
    private static function without(array $removed, array $history): array
    {
        return array_values(array_filter($history, fn (array $entry): bool => $entry['kind'] !== 'comment' || ! isset($removed[self::fingerprint($entry)])));
    }

    /**
     * @return array<string, int>
     */
    private function counted(): array
    {
        return self::count($this->history);
    }

    /**
     * Gleiche Einträge zählen, damit zwei in derselben Sekunde nicht zu einem werden.
     *
     * @param  list<array<string, string>>  $history
     * @return array<string, int>
     */
    private static function count(array $history): array
    {
        return array_count_values(array_map(self::key(...), $history));
    }
}
