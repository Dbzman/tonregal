<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Support\ProjectFile;
use CFPropertyList\CFPropertyList;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ScanArchive extends Command
{
    protected $signature = 'archive:scan
        {--full : Größen und Fensterbilder auch für unveränderte Projekte neu einlesen}
        {--force : Auch dann markieren, wenn verdächtig viele Projekte fehlen}';

    protected $description = 'Liest das Logic-Archiv ein und gleicht es mit der Datenbank ab';

    private string $root;

    private ProjectFile $file;

    /**
     * Audiodateinamen je Projekt-Id, für die Variantenerkennung.
     *
     * @var array<int, array<int, string>>
     */
    private array $audioSets = [];

    /**
     * Projekt-Ids, die dieser Lauf bereits zugeordnet hat.
     *
     * @var array<int, int>
     */
    private array $seen = [];

    /**
     * Welches Paket eine ID führt. „Sichern unter" und Duplizieren nehmen die
     * ID-Datei mit, deshalb darf jede ID nur einem Paket gehören.
     *
     * @var array<string, string>
     */
    private array $idOwners = [];

    public function handle(ProjectFile $file): int
    {
        $this->file = $file;

        // Zwei Läufe in einem Prozess (Scheduler, Worker, Tests) dürfen sich
        // nicht gegenseitig den Zustand verderben.
        $this->seen = [];
        $this->audioSets = [];

        $this->root = rtrim((string) config('archive.root'), '/');

        if ($this->root === '' || ! is_dir($this->root)) {
            $this->error('ARCHIVE_ROOT zeigt auf kein Verzeichnis: '.$this->root);

            return self::FAILURE;
        }

        $packages = $this->findPackages($this->root);
        $this->line(count($packages).' Projekte im Ordner gefunden.');

        $this->idOwners = $this->assignIds($packages);

        $bar = $this->output->createProgressBar(count($packages));
        $bar->start();

        foreach ($packages as $dir) {
            $this->seen[] = $this->syncPackage($dir);
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        if (! $this->option('force') && ($grund = $this->zuVieleFehlen())) {
            $this->newLine();
            $this->error('Abgebrochen: '.$grund);
            $this->line('Nichts wurde als verschwunden markiert.');
            $this->line('Prüf ARCHIVE_ROOT ('.$this->root.') — zeigt es auf den');
            $this->line('richtigen Ordner, und ist der vollständig?');
            $this->line('Wenn es wirklich stimmt: nochmal mit --force.');

            return self::FAILURE;
        }

        $gone = $this->markMissing($this->seen);
        $freigegeben = $this->releaseStaleLocks();
        $bounces = $this->matchBounces();
        $families = $this->groupFamilies();

        $this->table(['', 'Anzahl'], [
            ['eingelesen', count($this->seen)],
            ['verschwunden', $gone],
            ['Bounce zugeordnet', $bounces],
            ['Variantengruppen', $families],
            ['Sperre freigegeben', $freigegeben],
        ]);

        return self::SUCCESS;
    }

    /**
     * Alle .logicx-Pakete unterhalb eines Verzeichnisses, ohne hineinzusteigen.
     *
     * @return array<int, string>
     */
    private function findPackages(string $dir): array
    {
        $out = [];

        foreach (@scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $path = $dir.'/'.$entry;

            if (! is_dir($path)) {
                continue;
            }

            if (str_ends_with($entry, '.logicx')) {
                $out[] = $path;

                continue;
            }

            $out = array_merge($out, $this->findPackages($path));
        }

        return $out;
    }

    private function syncPackage(string $dir): int
    {
        $rel = ltrim(substr($dir, strlen($this->root)), '/');
        $name = Str::beforeLast(basename($dir), '.logicx');
        $folder = dirname($rel) === '.' ? '/' : dirname($rel);

        $variant = $this->newestVariant($dir);
        $meta = $variant ? $this->plist($variant.'/MetaData.plist') : null;
        $info = $this->plist($dir.'/Resources/ProjectInformation.plist');

        $audio = $this->audioNames($meta);
        $savedAt = $variant && is_file($variant.'/ProjectData')
            ? Carbon::createFromTimestamp(filemtime($variant.'/ProjectData'))
            : null;

        $data = $variant ? $variant.'/ProjectData' : null;
        $shape = $savedAt && $data && is_file($data)
            ? sha1($savedAt->timestamp.':'.filesize($data).':'.($meta['NumberOfTracks'] ?? 0))
            : null;

        $project = $this->resolve($dir, $rel, $audio, $shape);

        $fields = [
            'rel_path' => $rel,
            'name' => $name,
            'folder' => $folder,
            'fingerprint' => $audio === [] ? null : sha1(implode('|', $audio)),
            'audio_names' => $audio,
            'shape' => $shape,
            'tracks' => $meta['NumberOfTracks'] ?? null,
            'audio_count' => count($meta['AudioFiles'] ?? []),
            'unused_count' => count($meta['UnusedAudioFiles'] ?? []),
            'bpm' => isset($meta['BeatsPerMinute']) ? round((float) $meta['BeatsPerMinute'], 1) : null,
            'song_key' => $this->songKey($meta),
            'signature' => isset($meta['SongSignatureNumerator'])
                ? $meta['SongSignatureNumerator'].'/'.($meta['SongSignatureDenominator'] ?? 4)
                : null,
            'logic_version' => $this->logicVersion($info),
            'alternatives' => $this->countVariants($dir),
            'alternative_names' => array_values($info['VariantNames'] ?? []),
            'backups' => $variant && is_dir($variant.'/Project File Backups')
                ? count(array_diff(scandir($variant.'/Project File Backups') ?: [], ['.', '..']))
                : 0,
            'saved_at' => $savedAt,
            'incomplete' => $variant === null,
            'missing_since' => null,
            'scanned_at' => now(),
        ];

        $changed = $project === null
            || $this->option('full')
            || optional($project->saved_at)->timestamp !== optional($savedAt)->timestamp
            || $project->size_bytes === 0;

        $project = $project
            ? tap($project)->update($fields)
            : Project::create($fields);

        if ($changed) {
            $project->update([
                'size_bytes' => $this->directorySize($dir),
                'shot' => $this->extractShot($project, $variant, (int) config('archive.shot_width'), 'shots'),
                'shot_small' => $this->extractShot($project, $variant, (int) config('archive.thumb_width'), 'thumbs'),
                'shot_stamp' => $this->shotStamp($variant),
                'started_at' => $this->startedAt($dir),
            ]);
        }

        $project->update(['category' => $this->category($project)]);

        $this->audioSets[$project->id] = $audio;

        $this->syncFile($project, $dir);

        return $project->id;
    }

    /**
     * Findet das Projekt wieder: über die ID-Datei, sonst über den Pfad,
     * sonst über die Audiodateien eines verschobenen Projekts.
     *
     * @param  array<int, string>  $audio
     */
    private function resolve(string $dir, string $rel, array $audio, ?string $shape): ?Project
    {
        $uid = $this->ownId($dir);

        if ($uid !== null && $found = Project::where('uid', $uid)->first()) {
            return $found;
        }

        $found = Project::where('rel_path', $rel)->first();

        if ($found && ! $this->belongsElsewhere($found, $dir)) {
            return $found;
        }

        // Verschoben oder umbenannt: erst über die Audiodateien, dann über
        // Zeitstempel, Größe und Spurzahl des Projektstands. In beiden Fällen
        // zählt nur, wessen alter Pfad nicht mehr existiert.
        if ($audio !== [] && $moved = $this->moved('fingerprint', sha1(implode('|', $audio)))) {
            return $moved;
        }

        return $shape ? $this->moved('shape', $shape) : null;
    }

    private function moved(string $column, string $value): ?Project
    {
        return Project::where($column, $value)
            ->whereNotIn('id', $this->seen)
            ->get()
            ->first(fn (Project $candidate): bool => ! is_dir($this->root.'/'.$candidate->rel_path)
                && ! isset($this->idOwners[$candidate->uid ?? '']));
    }

    /**
     * Legt je ID ein Paket fest: das am bisher bekannten Pfad, sonst das erste.
     *
     * @param  array<int, string>  $packages
     * @return array<string, string>
     */
    private function assignIds(array $packages): array
    {
        $known = Project::whereNotNull('uid')->pluck('rel_path', 'uid');
        $owners = [];

        foreach ($packages as $dir) {
            $uid = $this->file->readId($dir);

            if ($uid === null) {
                continue;
            }

            if (! isset($owners[$uid]) || $dir === $this->root.'/'.$known->get($uid)) {
                $owners[$uid] = $dir;
            }
        }

        return $owners;
    }

    /**
     * Die ID aus dem Paket, sofern sie ihm gehört und nicht nur mitkopiert ist.
     */
    private function ownId(string $dir): ?string
    {
        $uid = $this->file->readId($dir);

        return $uid !== null && $this->idOwners[$uid] === $dir ? $uid : null;
    }

    private function belongsElsewhere(Project $project, string $dir): bool
    {
        return $project->uid !== null
            && ($this->idOwners[$project->uid] ?? $dir) !== $dir;
    }

    /**
     * Bringt Projektdatei und Eintrag zusammen. Eine eigene ID im Paket gilt,
     * eine fehlende oder mitkopierte wird ersetzt, falls das erlaubt ist.
     * Danach gewinnt bei Status, Notiz und Verlauf der neuere Stand.
     */
    private function syncFile(Project $project, string $dir): void
    {
        $uid = $this->ownId($dir);

        if ($uid === null && config('archive.write_ids')) {
            $project->uid ??= (string) Str::uuid();

            if ($this->file->write($dir, $project)) {
                $project->save();
            } else {
                $project->uid = $project->getOriginal('uid');
            }
        } elseif ($uid !== null && $uid !== $project->uid) {
            $project->update(['uid' => $uid]);
        }

        $this->file->sync($dir, $project);
    }

    private function newestVariant(string $dir): ?string
    {
        $base = $dir.'/Alternatives';
        $best = null;
        $bestTime = -1;

        foreach (@scandir($base) ?: [] as $entry) {
            if (str_starts_with($entry, '.')) {
                continue;
            }

            $data = $base.'/'.$entry.'/ProjectData';

            if (is_file($data) && filemtime($data) > $bestTime) {
                $bestTime = filemtime($data);
                $best = $base.'/'.$entry;
            }
        }

        return $best;
    }

    private function countVariants(string $dir): int
    {
        $base = $dir.'/Alternatives';

        return count(array_filter(
            array_diff(@scandir($base) ?: [], ['.', '..']),
            fn (string $e): bool => ! str_starts_with($e, '.')
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function plist(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }

        try {
            $list = new CFPropertyList($file);

            return $list->toArray();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Namen der Audiodateien, ohne die nichtssagenden Logic-Vorgaben.
     *
     * @param  array<string, mixed>|null  $meta
     * @return array<int, string>
     */
    private function audioNames(?array $meta): array
    {
        $names = [];

        foreach (['AudioFiles', 'UnusedAudioFiles'] as $key) {
            foreach ($meta[$key] ?? [] as $file) {
                $base = basename((string) $file);

                if (! preg_match('/^(ohne namen|audio|aufnahme|untitled|spur|track)[ _0-9#.]*(\.aif|\.wav|$)/i', $base)) {
                    $names[$base] = true;
                }
            }
        }

        $names = array_keys($names);
        sort($names);

        return $names;
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function songKey(?array $meta): ?string
    {
        if (! isset($meta['SongKey'])) {
            return null;
        }

        $gender = ($meta['SongGenderKey'] ?? '') === 'minor' ? 'Moll' : 'Dur';

        return $meta['SongKey'].'-'.$gender;
    }

    /**
     * @param  array<string, mixed>|null  $info
     */
    private function logicVersion(?array $info): ?string
    {
        $raw = $info['LastSavedFrom'] ?? null;

        if (! $raw) {
            return null;
        }

        return trim(Str::before(preg_replace('/^Logic Pro X?\s*/', '', (string) $raw), '(')) ?: null;
    }

    private function directorySize(string $dir): int
    {
        $total = 0;

        foreach (File::allFiles($dir, true) as $file) {
            $total += $file->getSize();
        }

        return $total;
    }

    private function shotStamp(?string $variant): ?string
    {
        $shot = $variant ? $variant.'/WindowImage.jpg' : null;

        return $shot && is_file($shot) ? filemtime($shot).':'.filesize($shot) : null;
    }

    /**
     * Legt das Fensterbild verkleinert auf der öffentlichen Platte ab.
     */
    private function extractShot(Project $project, ?string $variant, int $width, string $folder): ?string
    {
        $source = $variant ? $variant.'/WindowImage.jpg' : null;

        if (! $source || ! is_file($source)) {
            return null;
        }

        try {
            $image = @imagecreatefromjpeg($source);

            if ($image === false) {
                return null;
            }

            if (imagesx($image) > $width) {
                $scaled = imagescale($image, $width);
                imagedestroy($image);

                if ($scaled === false) {
                    return null;
                }

                $image = $scaled;
            }

            ob_start();
            imagejpeg($image, null, 72);
            $binary = (string) ob_get_clean();
            imagedestroy($image);
        } catch (\Throwable) {
            return null;
        }

        $relative = $folder.'/'.$project->id.'.jpg';
        Storage::disk('public')->put($relative, $binary);

        return $relative;
    }

    /**
     * Wann an dem Projekt angefangen wurde: der älteste Zeitstempel unter den
     * Aufnahmen und früheren Projektständen. Logic schreibt kein Anlegedatum,
     * und das Dateisystem gibt es auf dem Server nicht zuverlässig her.
     */
    private function startedAt(string $dir): ?Carbon
    {
        $oldest = null;

        foreach (['Media/Audio Files', 'Alternatives'] as $sub) {
            $path = $dir.'/'.$sub;

            if (! is_dir($path)) {
                continue;
            }

            foreach (File::allFiles($path, true) as $file) {
                $time = $file->getMTime();

                if ($oldest === null || $time < $oldest) {
                    $oldest = $time;
                }
            }
        }

        return $oldest ? Carbon::createFromTimestamp($oldest) : null;
    }

    /**
     * Stuft ein Projekt nach den Regeln aus config/archive.php ein.
     */
    private function category(Project $project): string
    {
        $values = [
            'tracks' => $project->tracks ?? 0,
            'audio' => $project->audio_count,
        ];

        /** @var array<int, array<string, mixed>> $rules */
        $rules = config('archive.categories', []);

        foreach ($rules as $rule) {
            $checks = [];

            foreach (['tracks', 'audio'] as $field) {
                if (array_key_exists($field.'_min', $rule)) {
                    $checks[] = $values[$field] >= $rule[$field.'_min'];
                }

                if (array_key_exists($field.'_max', $rule)) {
                    $checks[] = $values[$field] <= $rule[$field.'_max'];
                }
            }

            if ($checks === []) {
                continue;
            }

            $hit = ($rule['any'] ?? false)
                ? in_array(true, $checks, true)
                : ! in_array(false, $checks, true);

            if ($hit) {
                return (string) $rule['name'];
            }
        }

        return (string) config('archive.category_default', 'schnipsel');
    }

    /**
     * Notbremse: Ein Lauf, der fast den ganzen Bestand für verschwunden
     * erklärt, misst in aller Regel nicht die Wirklichkeit, sondern zeigt auf
     * den falschen Ordner. Gibt die Begründung zurück, wenn abgebrochen
     * werden soll, sonst null.
     */
    private function zuVieleFehlen(): ?string
    {
        $anteil = (float) config('archive.missing_guard');

        if ($anteil <= 0) {
            return null;
        }

        $bekannt = Project::whereNull('missing_since')->count();

        if ($bekannt < (int) config('archive.missing_guard_min')) {
            return null;
        }

        $fehlen = Project::whereNull('missing_since')
            ->whereNotIn('id', $this->seen)
            ->count();

        if ($fehlen <= $bekannt * $anteil) {
            return null;
        }

        return $fehlen.' von '.$bekannt.' bekannten Projekten wären verschwunden';
    }

    /**
     * Gibt Projekte frei, die jemand in Arbeit genommen und dann vergessen
     * hat. Ohne das bleibt eine Sperre ewig stehen.
     */
    private function releaseStaleLocks(): int
    {
        $hours = (int) config('archive.work_lock_hours');

        if ($hours <= 0) {
            return 0;
        }

        $stale = Project::whereNotNull('working_user_id')
            ->where('working_since', '<', now()->subHours($hours))
            ->get();

        foreach ($stale as $project) {
            $project->activities()->create([
                'user_id' => $project->working_user_id,
                'kind' => 'work',
                'source' => 'app',
                'meta' => ['to' => 'frei', 'auto' => true, 'hours' => $hours],
            ]);

            $project->updateQuietly(['working_user_id' => null, 'working_since' => null]);
        }

        return $stale->count();
    }

    /**
     * @param  array<int, int>  $seen
     */
    private function markMissing(array $seen): int
    {
        return Project::whereNotIn('id', $seen)
            ->whereNull('missing_since')
            ->update(['missing_since' => now()]);
    }

    /**
     * Ordnet Dateien aus dem Bounce-Ordner über ihren Namen zu.
     */
    private function matchBounces(): int
    {
        $dir = $this->root.'/'.trim((string) config('archive.bounces'), '/');

        if (! is_dir($dir)) {
            return 0;
        }

        $byName = [];

        foreach (File::files($dir) as $file) {
            if (in_array(strtolower($file->getExtension()), ['mp3', 'm4a', 'wav', 'aif', 'aiff'], true)) {
                $byName[Str::lower($file->getFilenameWithoutExtension())] = $file->getFilename();
            }
        }

        $hits = 0;

        foreach (Project::all() as $project) {
            $match = $byName[Str::lower($project->name)] ?? null;

            if ($project->bounce !== $match) {
                $project->update(['bounce' => $match]);
            }

            $hits += $match ? 1 : 0;
        }

        return $hits;
    }

    /**
     * Gruppiert Projekte, die dieselben Audiodateien benutzen oder deren
     * Name der Anfang eines anderen ist.
     */
    private function groupFamilies(): int
    {
        $ids = array_keys($this->audioSets);
        $parent = array_combine($ids, $ids);

        $find = function (int $i) use (&$parent, &$find): int {
            while ($parent[$i] !== $i) {
                $parent[$i] = $parent[$parent[$i]];
                $i = $parent[$i];
            }

            return $i;
        };

        $names = Project::whereIn('id', $ids)->pluck('name', 'id')
            ->map(fn (string $n): string => Str::lower(preg_replace('/[^a-z0-9äöüß]/i', '', $n)))
            ->all();

        foreach ($ids as $a) {
            foreach ($ids as $b) {
                if ($a >= $b) {
                    continue;
                }

                if ($this->related($a, $b, $names)) {
                    $parent[$find($a)] = $find($b);
                }
            }
        }

        $groups = [];

        foreach ($ids as $id) {
            $groups[$find($id)][] = $id;
        }

        Project::query()->update(['family' => null, 'family_bytes' => null]);
        $count = 0;

        foreach ($groups as $members) {
            if (count($members) < 2) {
                continue;
            }

            $count++;
            $key = 'f'.$count;
            $bytes = Project::whereIn('id', $members)->sum('size_bytes');
            Project::whereIn('id', $members)->update(['family' => $key, 'family_bytes' => $bytes]);
        }

        return $count;
    }

    /**
     * @param  array<int, string>  $names
     */
    private function related(int $a, int $b, array $names): bool
    {
        $setA = $this->audioSets[$a];
        $setB = $this->audioSets[$b];

        if (count($setA) >= 4 && count($setB) >= 4) {
            $shared = count(array_intersect($setA, $setB));

            if ($shared >= 4 && $shared / min(count($setA), count($setB)) >= 0.6) {
                return true;
            }
        }

        $nameA = $names[$a] ?? '';
        $nameB = $names[$b] ?? '';

        return strlen($nameA) >= 5 && strlen($nameB) >= 5
            && (str_starts_with($nameA, $nameB) || str_starts_with($nameB, $nameA));
    }
}
