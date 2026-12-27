<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Support\ProjectFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ScanArchiveTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/logic-archive-test-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->root);

        config()->set('archive.root', $this->root);
        config()->set('archive.bounces', 'Bounces');
        config()->set('archive.write_ids', false);

        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_es_liest_projekte_mit_ihren_werten_ein(): void
    {
        $this->makeProject('2_Schnipsel/Kleine Melodie.logicx', [
            'NumberOfTracks' => 8,
            'BeatsPerMinute' => 90.0,
            'SongKey' => 'G',
            'SongGenderKey' => 'minor',
            'AudioFiles' => ['Audio Files/Gitarre#01.aif', 'Audio Files/Bass#01.aif'],
            'UnusedAudioFiles' => ['Audio Files/Gitarre#02.aif'],
        ]);

        $this->artisan('archive:scan')->assertSuccessful();

        $project = Project::sole();

        $this->assertSame('Kleine Melodie', $project->name);
        $this->assertSame('2_Schnipsel', $project->folder);
        $this->assertSame(8, $project->tracks);
        $this->assertSame(90.0, $project->bpm);
        $this->assertSame('G-Moll', $project->song_key);
        $this->assertSame(2, $project->audio_count);
        $this->assertSame(1, $project->unused_count);
        $this->assertNotNull($project->shot);
        $this->assertFalse($project->incomplete);
        Storage::disk('public')->assertExists($project->shot);
    }

    public function test_der_reifegrad_wird_aus_spuren_und_takes_abgeleitet(): void
    {
        $this->makeProject('Skizze.logicx', ['NumberOfTracks' => 4, 'AudioFiles' => []]);
        $this->makeProject('Schnipsel.logicx', [
            'NumberOfTracks' => 6,
            'AudioFiles' => ['Audio Files/a#01.aif', 'Audio Files/b#01.aif'],
        ]);
        $this->makeProject('Ausgebaut.logicx', [
            'NumberOfTracks' => 40,
            'AudioFiles' => $this->audioFiles('gross', 25),
        ]);

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame('skizze', Project::where('name', 'Skizze')->value('category'));
        $this->assertSame('schnipsel', Project::where('name', 'Schnipsel')->value('category'));
        $this->assertSame('ausgebaut', Project::where('name', 'Ausgebaut')->value('category'));
    }

    public function test_die_einstufung_folgt_der_konfiguration(): void
    {
        config()->set('archive.categories', [
            ['name' => 'ausgebaut', 'tracks_min' => 3],
        ]);
        config()->set('archive.category_default', 'skizze');

        $this->makeProject('Klein.logicx', ['NumberOfTracks' => 2]);
        $this->makeProject('Gross.logicx', ['NumberOfTracks' => 3]);

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame('skizze', Project::where('name', 'Klein')->value('category'));
        $this->assertSame('ausgebaut', Project::where('name', 'Gross')->value('category'));
    }

    public function test_eine_entscheidung_bleibt_am_verschobenen_projekt(): void
    {
        $this->makeProject('0_Eingang/Erste Idee.logicx', [
            'NumberOfTracks' => 12,
            'AudioFiles' => $this->audioFiles('idee', 6),
        ]);

        $this->artisan('archive:scan')->assertSuccessful();

        $before = Project::sole();
        $before->update(['status' => 'bounce', 'note' => 'daran weiterarbeiten']);

        File::ensureDirectoryExists($this->root.'/5_Songs/2026');
        File::moveDirectory(
            $this->root.'/0_Eingang/Erste Idee.logicx',
            $this->root.'/5_Songs/2026/Zweiter Name.logicx'
        );

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(1, Project::count(), 'Das verschobene Projekt darf nicht doppelt angelegt werden.');

        $after = Project::sole();

        $this->assertSame($before->id, $after->id);
        $this->assertSame('Zweiter Name', $after->name);
        $this->assertSame('5_Songs/2026', $after->folder);
        $this->assertSame('bounce', $after->status);
        $this->assertSame('daran weiterarbeiten', $after->note);
        $this->assertNull($after->missing_since);
    }

    public function test_ein_umzug_der_ganzen_wurzel_laesst_alles_zusammen(): void
    {
        // Genau der Fall beim Wechsel von Nextcloud auf Syncthing: Die
        // Projekte liegen unter einem anderen Oberordner, die Struktur
        // darunter bleibt gleich. Sie sind relativ zur Wurzel abgelegt und
        // müssen deshalb über den Pfad treffen.
        $this->makeProject('6_Aktuell/Sommerwind.logicx', [
            'NumberOfTracks' => 34,
            'AudioFiles' => $this->audioFiles('sommerwind', 8),
        ]);
        $this->makeProject('2_Schnipsel/Funke.logicx', ['NumberOfTracks' => 10]);

        $this->artisan('archive:scan')->assertSuccessful();

        $vorher = Project::orderBy('rel_path')->get();
        $vorher->first()->update(['status' => 'material', 'note' => 'bleibt dran']);

        $neueWurzel = sys_get_temp_dir().'/logic-umzug-'.bin2hex(random_bytes(4));
        File::moveDirectory($this->root, $neueWurzel);
        config()->set('archive.root', $neueWurzel);

        $this->artisan('archive:scan')->assertSuccessful();

        $nachher = Project::orderBy('rel_path')->get();

        $this->assertSame(2, $nachher->count(), 'Keine Dubletten durch den Umzug.');
        $this->assertSame($vorher->pluck('id')->all(), $nachher->pluck('id')->all());
        $this->assertSame($vorher->pluck('rel_path')->all(), $nachher->pluck('rel_path')->all());
        $this->assertSame(0, Project::whereNotNull('missing_since')->count());
        $this->assertSame('material', $nachher->first()->status);
        $this->assertSame('bleibt dran', $nachher->first()->note);

        File::deleteDirectory($neueWurzel);
    }

    public function test_auch_projekte_ohne_eigene_audionamen_werden_wiedergefunden(): void
    {
        // Ein Viertel des echten Archivs hat nur Logic-Standardnamen als Takes;
        // diese Projekte hängen allein an Zeitstempel, Größe und Spurzahl.
        $this->makeProject('Namenlos.logicx', [
            'NumberOfTracks' => 9,
            'AudioFiles' => ['Audio Files/Ohne Namen_1#01.aif', 'Audio Files/Ohne Namen_2#01.aif'],
        ]);

        $this->artisan('archive:scan')->assertSuccessful();

        $before = Project::sole();
        $this->assertNull($before->fingerprint, 'Standardnamen dürfen keinen Fingerabdruck ergeben.');
        $this->assertNotNull($before->shape);

        $before->update(['status' => 'material']);

        File::moveDirectory($this->root.'/Namenlos.logicx', $this->root.'/Woanders.logicx');

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(1, Project::count());
        $this->assertSame($before->id, Project::sole()->id);
        $this->assertSame('material', Project::sole()->status);
    }

    public function test_geloeschte_projekte_werden_markiert_und_kehren_zurueck(): void
    {
        $this->makeProject('Weg Damit.logicx', [
            'NumberOfTracks' => 5,
            'AudioFiles' => $this->audileFilesForDeletion(),
        ]);

        $this->artisan('archive:scan')->assertSuccessful();
        $id = Project::sole()->id;

        File::deleteDirectory($this->root.'/Weg Damit.logicx');
        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(1, Project::count(), 'Ein verschwundenes Projekt wird markiert, nicht gelöscht.');
        $this->assertNotNull(Project::sole()->missing_since);

        $this->makeProject('Weg Damit.logicx', [
            'NumberOfTracks' => 5,
            'AudioFiles' => $this->audileFilesForDeletion(),
        ]);
        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(1, Project::count());
        $this->assertSame($id, Project::sole()->id);
        $this->assertNull(Project::sole()->missing_since);
    }

    public function test_der_scan_bricht_ab_wenn_fast_alles_fehlen_wuerde(): void
    {
        // Der gefährliche Fall beim Umzug: Die Wurzel zeigt auf einen Ordner,
        // der erst teilweise synchronisiert ist. Dann ist "fast alles weg"
        // kein Befund, sondern ein Messfehler.
        $this->makeProject('bleibt/Eines.logicx', ['NumberOfTracks' => 5]);
        $this->artisan('archive:scan')->assertSuccessful();

        // 24 weitere Projekte, die es nur in der Datenbank gibt.
        for ($i = 1; $i <= 24; $i++) {
            Project::create([
                'name' => "Alt {$i}",
                'rel_path' => "alt/Alt {$i}.logicx",
                'folder' => 'alt',
                'status' => 'material',
            ]);
        }

        $this->artisan('archive:scan')->assertFailed();

        $this->assertSame(0, Project::whereNotNull('missing_since')->count(),
            'Beim Abbruch darf nichts markiert werden.');
    }

    public function test_mit_force_wird_trotzdem_markiert(): void
    {
        $this->makeProject('bleibt/Eines.logicx', ['NumberOfTracks' => 5]);
        $this->artisan('archive:scan')->assertSuccessful();

        for ($i = 1; $i <= 24; $i++) {
            Project::create([
                'name' => "Alt {$i}",
                'rel_path' => "alt/Alt {$i}.logicx",
                'folder' => 'alt',
            ]);
        }

        $this->artisan('archive:scan', ['--force' => true])->assertSuccessful();

        $this->assertSame(24, Project::whereNotNull('missing_since')->count());
    }

    public function test_ein_kleines_archiv_wird_nicht_ausgebremst(): void
    {
        // Unterhalb der Mindestzahl greift die Bremse nicht, sonst käme man
        // bei einem frischen Archiv nie durch.
        $this->makeProject('Eines.logicx', ['NumberOfTracks' => 5]);
        $this->makeProject('Zweites.logicx', ['NumberOfTracks' => 5]);
        $this->artisan('archive:scan')->assertSuccessful();

        File::deleteDirectory($this->root.'/Zweites.logicx');

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(1, Project::whereNotNull('missing_since')->count());
    }

    public function test_einzelne_geloeschte_projekte_bremsen_nicht(): void
    {
        $this->makeProject('bleibt/Eines.logicx', ['NumberOfTracks' => 5]);
        $this->artisan('archive:scan')->assertSuccessful();

        // 24 bekannte, davon verschwinden nur 5 — unter der Hälfte.
        for ($i = 1; $i <= 24; $i++) {
            $this->makeProject("alt/Alt {$i}.logicx", ['NumberOfTracks' => 5]);
        }
        $this->artisan('archive:scan')->assertSuccessful();

        for ($i = 1; $i <= 5; $i++) {
            File::deleteDirectory($this->root."/alt/Alt {$i}.logicx");
        }

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(5, Project::whereNotNull('missing_since')->count());
    }

    public function test_ein_projekt_ohne_projektdatei_gilt_als_unvollstaendig(): void
    {
        File::ensureDirectoryExists($this->root.'/Halb.logicx/Alternatives/000');

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertTrue(Project::sole()->incomplete);
        $this->assertNull(Project::sole()->saved_at);
    }

    public function test_bounces_werden_ueber_den_dateinamen_zugeordnet(): void
    {
        $this->makeProject('Winterlied.logicx', ['NumberOfTracks' => 20]);
        $this->makeProject('Ohne Bounce.logicx', ['NumberOfTracks' => 20]);

        File::ensureDirectoryExists($this->root.'/Bounces');
        File::put($this->root.'/Bounces/Winterlied.mp3', 'nicht wirklich audio');

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame('Winterlied.mp3', Project::where('name', 'Winterlied')->value('bounce'));
        $this->assertNull(Project::where('name', 'Ohne Bounce')->value('bounce'));
    }

    public function test_projekte_mit_denselben_takes_werden_gruppiert(): void
    {
        $geteilt = $this->audioFiles('session', 6);

        $this->makeProject('Fassung A.logicx', ['NumberOfTracks' => 20, 'AudioFiles' => $geteilt]);
        $this->makeProject('Fassung B.logicx', ['NumberOfTracks' => 22, 'AudioFiles' => $geteilt]);
        $this->makeProject('Ganz anderes.logicx', [
            'NumberOfTracks' => 20,
            'AudioFiles' => $this->audioFiles('solo', 6),
        ]);

        $this->artisan('archive:scan')->assertSuccessful();

        $a = Project::where('name', 'Fassung A')->sole();
        $b = Project::where('name', 'Fassung B')->sole();

        $this->assertNotNull($a->family);
        $this->assertSame($a->family, $b->family);
        $this->assertNull(Project::where('name', 'Ganz anderes')->value('family'));
    }

    public function test_die_id_datei_wird_nur_auf_wunsch_geschrieben(): void
    {
        $this->makeProject('Mit ID.logicx', ['NumberOfTracks' => 3]);

        $this->artisan('archive:scan')->assertSuccessful();
        $this->assertFileDoesNotExist($this->root.'/Mit ID.logicx/Resources/.archive-id');
        $this->assertNull(Project::sole()->uid);

        config()->set('archive.write_ids', true);
        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertFileExists($this->root.'/Mit ID.logicx/Resources/.archive-id');
        $this->assertNotNull(Project::sole()->uid);
    }

    public function test_eine_kopie_mit_derselben_id_wird_ein_eigenes_projekt(): void
    {
        $original = $this->scannedProjectWithId('2_Schnipsel/Original.logicx');

        // Die Kopie steht im Alphabet vor dem Original und wird zuerst gelesen.
        File::copyDirectory($this->root.'/'.$original->rel_path, $this->root.'/2_Schnipsel/Kopie.logicx');

        $this->artisan('archive:scan')->assertSuccessful();
        $this->assertSame(2, Project::count());

        $kopie = Project::where('name', 'Kopie')->sole();
        $nachher = $original->fresh();

        $this->assertSame('2_Schnipsel/Original.logicx', $nachher->rel_path);
        $this->assertSame('bounce', $nachher->status);
        $this->assertSame($original->uid, $nachher->uid);
        $this->assertSame($original->uid, $this->idOf('2_Schnipsel/Original.logicx'));

        $this->assertNull($kopie->status);
        $this->assertNotNull($kopie->uid);
        $this->assertNotSame($original->uid, $kopie->uid);
        $this->assertSame($kopie->uid, $this->idOf('2_Schnipsel/Kopie.logicx'));

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(2, Project::count(), 'Ein weiterer Scan darf nichts verschieben.');
        $this->assertSame($kopie->uid, $kopie->fresh()->uid);
        $this->assertSame('bounce', $original->fresh()->status);
    }

    public function test_ohne_schreibrecht_bleibt_die_id_der_kopie_unangetastet(): void
    {
        $original = $this->scannedProjectWithId('Original.logicx');
        File::copyDirectory($this->root.'/'.$original->rel_path, $this->root.'/Kopie.logicx');
        config()->set('archive.write_ids', false);

        $this->artisan('archive:scan')->assertSuccessful();
        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(2, Project::count());
        $this->assertSame('Original', $original->fresh()->name);
        $this->assertNull(Project::where('name', 'Kopie')->sole()->uid);
        $this->assertSame($original->uid, $this->idOf('Kopie.logicx'));
    }

    public function test_ein_verschobenes_und_kopiertes_projekt_behaelt_genau_einen_eintrag(): void
    {
        $original = $this->scannedProjectWithId('0_Eingang/Lied.logicx');

        File::copyDirectory($this->root.'/'.$original->rel_path, $this->root.'/2014/Lied Kopie.logicx');
        File::moveDirectory($this->root.'/'.$original->rel_path, $this->root.'/2014/Lied.logicx');

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(2, Project::count());
        $this->assertSame(0, Project::whereNotNull('missing_since')->count());
        $this->assertSame(1, Project::where('status', 'bounce')->count());
        $this->assertSame(2, Project::distinct()->count('uid'));
    }

    public function test_ein_neues_projekt_am_alten_pfad_uebernimmt_nichts(): void
    {
        $original = $this->scannedProjectWithId('0_Eingang/Lied.logicx');

        File::ensureDirectoryExists($this->root.'/2014');
        File::moveDirectory($this->root.'/'.$original->rel_path, $this->root.'/2014/Lied.logicx');
        $this->makeProject('0_Eingang/Lied.logicx', ['NumberOfTracks' => 2]);

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(2, Project::count());
        $this->assertSame('2014/Lied.logicx', $original->fresh()->rel_path);
        $this->assertSame('bounce', $original->fresh()->status);
        $this->assertNull(Project::where('rel_path', '0_Eingang/Lied.logicx')->sole()->status);
    }

    public function test_eine_vorhandene_id_wird_bei_leerer_datenbank_uebernommen(): void
    {
        $uid = $this->scannedProjectWithId('Lied.logicx')->uid;
        Project::query()->delete();

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame($uid, Project::sole()->uid);
        $this->assertSame($uid, $this->idOf('Lied.logicx'));
    }

    private function scannedProjectWithId(string $relPath): Project
    {
        config()->set('archive.write_ids', true);
        $this->makeProject($relPath, [
            'NumberOfTracks' => 12,
            'AudioFiles' => $this->audioFiles('lied', 6),
        ]);
        $this->artisan('archive:scan')->assertSuccessful();

        return tap(Project::sole())->update(['status' => 'bounce']);
    }

    private function idOf(string $relPath): string
    {
        return (string) app(ProjectFile::class)->readId($this->root.'/'.$relPath);
    }

    /**
     * @return array<int, string>
     */
    private function audileFilesForDeletion(): array
    {
        return $this->audioFiles('weg', 5);
    }

    /**
     * @return array<int, string>
     */
    private function audioFiles(string $prefix, int $count): array
    {
        return array_map(
            fn (int $i): string => "Audio Files/{$prefix}-{$i}#01.aif",
            range(1, $count)
        );
    }

    /**
     * Legt ein Logic-Paket an: Projektdatei, Metadaten und Fensterbild.
     *
     * @param  array<string, mixed>  $meta
     */
    private function makeProject(string $relPath, array $meta = []): void
    {
        $dir = $this->root.'/'.$relPath;
        File::ensureDirectoryExists($dir.'/Alternatives/000');
        File::ensureDirectoryExists($dir.'/Resources');

        File::put($dir.'/Alternatives/000/ProjectData', str_repeat('x', random_int(500, 2000)));

        File::put($dir.'/Alternatives/000/MetaData.plist', $this->plist(array_merge([
            'NumberOfTracks' => 1,
            'BeatsPerMinute' => 120.0,
            'SongKey' => 'C',
            'SongGenderKey' => 'major',
            'SongSignatureNumerator' => 4,
            'SongSignatureDenominator' => 4,
            'AudioFiles' => [],
            'UnusedAudioFiles' => [],
        ], $meta)));

        File::put($dir.'/Resources/ProjectInformation.plist', $this->plist([
            'LastSavedFrom' => 'Logic Pro X 10.4.8 (5182)',
            'VariantNames' => [basename($relPath, '.logicx')],
        ]));

        $image = imagecreatetruecolor(1200, 500);
        imagejpeg($image, $dir.'/Alternatives/000/WindowImage.jpg', 60);
        imagedestroy($image);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function plist(array $data): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<plist version="1.0">'.$this->plistValue($data).'</plist>';
    }

    private function plistValue(mixed $value): string
    {
        if (is_array($value) && array_is_list($value)) {
            return '<array>'.implode('', array_map($this->plistValue(...), $value)).'</array>';
        }

        if (is_array($value)) {
            $out = '<dict>';

            foreach ($value as $key => $item) {
                $out .= '<key>'.htmlspecialchars((string) $key).'</key>'.$this->plistValue($item);
            }

            return $out.'</dict>';
        }

        if (is_float($value)) {
            return '<real>'.$value.'</real>';
        }

        if (is_int($value)) {
            return '<integer>'.$value.'</integer>';
        }

        return '<string>'.htmlspecialchars((string) $value).'</string>';
    }
}
