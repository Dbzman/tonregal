<?php

namespace Tests\Feature;

use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PlanSortingTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();

        $base = sys_get_temp_dir().'/logic-plan-test-'.bin2hex(random_bytes(4));
        $this->root = $base.'/archiv';
        $this->out = $base.'/plan.csv';
        File::ensureDirectoryExists($this->root);
        config()->set('archive.root', $this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->root));

        parent::tearDown();
    }

    public function test_monate_fallen_weg_und_unterordner_ziehen_als_ganzes_um(): void
    {
        $this->project('5_Songs/2014/01/Lied.logicx', '2011-01-01', '2016-01-01');
        $this->project('5_Songs/2014/11/Album/A.logicx');
        $this->project('5_Songs/2014/11/Album/B.logicx');
        File::put($this->root.'/5_Songs/2014/11/Album/Gesang.aif', 'x');

        $this->artisan('archive:plan', ['--out' => $this->out])->assertSuccessful();

        $plan = $this->plan();
        $this->assertCount(2, $plan);
        $this->assertSame('Projekte/2014/Lied.logicx', $plan['5_Songs/2014/01/Lied.logicx']['nach']);
        $this->assertSame('', $plan['5_Songs/2014/01/Lied.logicx']['hinweis'], 'Das Ordnerjahr gilt.');
        $this->assertSame('Projekte/2014/Album', $plan['5_Songs/2014/11/Album']['nach']);
        $this->assertSame('2', $plan['5_Songs/2014/11/Album']['projekte']);
    }

    public function test_der_alte_ordner_wird_zum_status_und_der_beginn_zum_jahr(): void
    {
        $this->project('6_Aktuell/Laternen.logicx', '2019-12-18', '2020-02-14');
        $this->project('2_Schnipsel/Funke.logicx', '2015-06-25', '2015-06-25');

        $this->artisan('archive:plan', ['--out' => $this->out])->assertSuccessful();

        $plan = $this->plan();
        $this->assertSame('Projekte/2019/Laternen.logicx', $plan['6_Aktuell/Laternen.logicx']['nach']);
        $this->assertSame('aktuell', $plan['6_Aktuell/Laternen.logicx']['status']);
        $this->assertSame('', $plan['6_Aktuell/Laternen.logicx']['hinweis']);
        $this->assertSame('material', $plan['2_Schnipsel/Funke.logicx']['status']);
    }

    public function test_unklare_jahre_werden_markiert_und_lassen_sich_vorgeben(): void
    {
        $this->project('6_Aktuell/Brücken.logicx', '2013-05-03', '2020-07-19');
        $this->artisan('archive:plan', ['--out' => $this->out])->assertSuccessful();
        $this->assertStringContainsString('Jahr unklar', $this->plan()['6_Aktuell/Brücken.logicx']['hinweis']);

        $years = dirname($this->out).'/jahre.json';
        File::put($years, json_encode(['6_Aktuell/Brücken.logicx' => 2020]));
        $this->artisan('archive:plan', ['--out' => $this->out, '--years' => $years])->assertSuccessful();

        $this->assertSame('Projekte/2020/Brücken.logicx', $this->plan()['6_Aktuell/Brücken.logicx']['nach']);
    }

    public function test_doppelte_ziele_lassen_den_plan_scheitern(): void
    {
        $this->project('0_Eingang/Erster Schnee.logicx');
        $this->project('6_Aktuell/erster schnee.logicx');

        $this->artisan('archive:plan')
            ->expectsOutputToContain('Doppeltes Ziel')
            ->assertFailed();

        $years = dirname($this->out).'/jahre.json';
        File::put($years, json_encode(['0_Eingang/Erster Schnee.logicx' => '2020/Erster Schnee (früh).logicx']));
        $this->artisan('archive:plan', ['--out' => $this->out, '--years' => $years])->assertSuccessful();

        $this->assertSame('Projekte/2020/Erster Schnee (früh).logicx', $this->plan()['0_Eingang/Erster Schnee.logicx']['nach']);
    }

    public function test_der_plan_veraendert_weder_ordner_noch_datenbank(): void
    {
        $this->project('6_Aktuell/Lied.logicx');
        $this->project('4_Vorlagen/X32.logicx');
        File::put($this->root.'/6_Aktuell/Idee.m4a', 'x');
        $files = fn (): array => array_map(strval(...), File::allFiles($this->root));
        $before = [$files(), Project::all()->toArray()];

        $this->artisan('archive:plan', ['--out' => $this->out])
            ->expectsOutputToContain('Bleibt liegen: 6_Aktuell/Idee.m4a')
            ->assertSuccessful();

        $this->assertSame($before, [$files(), Project::all()->toArray()]);
        $this->assertSame('Vorlagen', $this->plan()['4_Vorlagen']['nach']);
    }

    private function project(string $relPath, string $started = '2020-03-01', string $saved = '2020-04-01'): void
    {
        File::ensureDirectoryExists($this->root.'/'.$relPath);
        File::put($this->root.'/'.$relPath.'/ProjectData', 'x');

        Project::create([
            'rel_path' => $relPath,
            'name' => basename($relPath, '.logicx'),
            'folder' => dirname($relPath),
            'started_at' => $started,
            'saved_at' => $saved,
        ]);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function plan(): array
    {
        $lines = array_map(
            fn (string $line): array => str_getcsv($line, ';', escape: ''),
            explode("\n", trim(str_replace("\u{FEFF}", '', File::get($this->out))))
        );
        $head = array_shift($lines);

        return collect($lines)->map(fn (array $line): array => array_combine($head, $line))->keyBy('von')->all();
    }
}
