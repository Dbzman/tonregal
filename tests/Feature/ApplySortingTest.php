<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class ApplySortingTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/logic-sort-test-'.bin2hex(random_bytes(4));
        $this->root = $this->base.'/archiv';
        File::ensureDirectoryExists($this->root);
        config()->set('archive.root', $this->root);
        Process::fake(['*' => Process::result(exitCode: 1)]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_ohne_apply_wird_nur_geprueft(): void
    {
        $this->project('6_Aktuell/Lied.logicx');
        $this->artisan('archive:plan', ['--out' => $this->base.'/plan.csv'])->assertSuccessful();

        $this->artisan('archive:sort', ['plan' => $this->base.'/plan.csv'])->assertSuccessful();

        $this->assertDirectoryExists($this->root.'/6_Aktuell/Lied.logicx');
        $this->assertSame('6_Aktuell/Lied.logicx', Project::sole()->rel_path);
    }

    public function test_verschieben_und_rueckgaengig_machen(): void
    {
        $lied = $this->project('6_Aktuell/Lied.logicx');
        $entschieden = $this->project('6_Aktuell/Fertiges.logicx', 'weg');
        $album = $this->project('5_Songs/2014/11/Album/Brücken.logicx');
        $vorlage = $this->project('4_Vorlagen/X32.logicx');
        $fremd = $this->project('4xVorlagen/Fremd.logicx');
        File::put($this->root.'/5_Songs/2014/11/Album/Gesang.aif', 'x');
        File::put($this->root.'/6_Aktuell/.DS_Store', 'x');
        $before = Project::orderBy('id')->get(['id', 'rel_path', 'name', 'folder', 'status'])->toArray();

        $this->sort();

        $this->assertSame('Projekte/2020/Lied.logicx', $lied->fresh()->rel_path);
        $this->assertSame('Projekte/2020', $lied->fresh()->folder);
        $this->assertSame('aktuell', $lied->fresh()->status);
        $this->assertSame('weg', $entschieden->fresh()->status, 'Eine eigene Entscheidung bleibt.');
        $this->assertSame('Projekte/2014/Album/Brücken.logicx', $album->fresh()->rel_path);
        $this->assertSame('Vorlagen/X32.logicx', $vorlage->fresh()->rel_path);
        $this->assertSame('4xVorlagen/Fremd.logicx', $fremd->fresh()->rel_path);
        $this->assertFileExists($this->root.'/Projekte/2014/Album/Gesang.aif');
        $this->assertDirectoryDoesNotExist($this->root.'/5_Songs');
        $this->assertDirectoryDoesNotExist($this->root.'/6_Aktuell');

        $this->artisan('archive:sort', ['--undo' => $this->base.'/log.jsonl', '--log' => $this->base.'/undo.jsonl', '--apply' => true])
            ->assertSuccessful();

        $this->assertSame($before, Project::orderBy('id')->get(['id', 'rel_path', 'name', 'folder', 'status'])->toArray());
        $this->assertFileExists($this->root.'/5_Songs/2014/11/Album/Gesang.aif');
        $this->assertDirectoryDoesNotExist($this->root.'/Projekte');
    }

    public function test_ein_abgebrochener_lauf_laesst_sich_zuruecknehmen(): void
    {
        $this->project('Projekte/2020/Schon da.logicx');
        $this->project('6_Aktuell/Noch nicht.logicx');
        File::put($this->base.'/log.jsonl', implode("\n", [
            json_encode(['von' => '6_Aktuell/Schon da.logicx', 'nach' => 'Projekte/2020/Schon da.logicx', 'status' => []]),
            json_encode(['von' => '6_Aktuell/Noch nicht.logicx', 'nach' => 'Projekte/2020/Noch nicht.logicx', 'status' => []]),
        ])."\n");

        $this->artisan('archive:sort', ['--undo' => $this->base.'/log.jsonl', '--log' => $this->base.'/undo.jsonl', '--apply' => true])
            ->assertSuccessful();

        $this->assertDirectoryExists($this->root.'/6_Aktuell/Schon da.logicx');
        $this->assertDirectoryExists($this->root.'/6_Aktuell/Noch nicht.logicx');
    }

    public function test_ein_belegtes_ziel_verhindert_jeden_umzug(): void
    {
        $this->project('6_Aktuell/A.logicx');
        $this->project('6_Aktuell/B.logicx');
        $this->artisan('archive:plan', ['--out' => $this->base.'/plan.csv'])->assertSuccessful();
        $this->project('Projekte/2020/B.logicx');

        $this->artisan('archive:sort', ['plan' => $this->base.'/plan.csv', '--apply' => true])
            ->expectsOutputToContain('Ziel belegt')
            ->assertFailed();

        $this->assertDirectoryExists($this->root.'/6_Aktuell/A.logicx');
    }

    public function test_bei_laufendem_logic_oder_gesperrtem_projekt_passiert_nichts(): void
    {
        $lied = $this->project('6_Aktuell/Lied.logicx');
        $lied->update(['working_user_id' => User::factory()->create()->id]);
        Process::fake(['*' => Process::result(output: '4711')]);
        $this->artisan('archive:plan', ['--out' => $this->base.'/plan.csv'])->assertSuccessful();

        $this->artisan('archive:sort', ['plan' => $this->base.'/plan.csv', '--apply' => true])
            ->expectsOutputToContain('Logic Pro läuft')
            ->expectsOutputToContain('Gerade in Arbeit: Lied')
            ->assertFailed();

        $this->assertDirectoryExists($this->root.'/6_Aktuell/Lied.logicx');
    }

    private function sort(): void
    {
        $this->artisan('archive:plan', ['--out' => $this->base.'/plan.csv'])->assertSuccessful();
        $this->artisan('archive:sort', [
            'plan' => $this->base.'/plan.csv',
            '--log' => $this->base.'/log.jsonl',
            '--apply' => true,
        ])->assertSuccessful();
    }

    private function project(string $relPath, ?string $status = null): Project
    {
        File::ensureDirectoryExists($this->root.'/'.$relPath);
        File::put($this->root.'/'.$relPath.'/ProjectData', 'x');

        return Project::create([
            'rel_path' => $relPath,
            'name' => basename($relPath, '.logicx'),
            'folder' => dirname($relPath),
            'status' => $status,
            'started_at' => '2020-03-01',
            'saved_at' => '2020-04-01',
        ]);
    }
}
