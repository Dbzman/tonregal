<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_ein_projekt_kann_in_arbeit_genommen_und_freigegeben_werden(): void
    {
        $user = User::factory()->create(['name' => 'Timo']);
        $project = Project::create(['name' => 'Sommerwind', 'rel_path' => 'Sommerwind.logicx', 'folder' => '/']);

        $this->actingAs($user);

        $this->assertFalse($project->isBeingWorkedOn());

        $project->update(['working_user_id' => $user->id, 'working_since' => now()]);

        $this->assertTrue($project->fresh()->isBeingWorkedOn());
        $this->assertSame('Timo', $project->fresh()->workingUser->name);
        $this->assertSame('hat das Projekt übernommen', Activity::latest('id')->first()->sentence());

        $project->update(['working_user_id' => null, 'working_since' => null]);

        $this->assertFalse($project->fresh()->isBeingWorkedOn());
        $this->assertSame('hat die Arbeit beendet', Activity::latest('id')->first()->sentence());
    }

    public function test_der_scanner_laesst_den_arbeitszustand_in_ruhe(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'name' => 'Nachtzug',
            'rel_path' => 'Nachtzug.logicx',
            'folder' => '/',
            'working_user_id' => $user->id,
            'working_since' => now(),
        ]);

        $project->update(['tracks' => 33, 'size_bytes' => 999, 'scanned_at' => now()]);

        $this->assertSame($user->id, $project->fresh()->working_user_id);
    }

    public function test_eine_vergessene_sperre_faellt_beim_scan(): void
    {
        $user = User::factory()->create(['name' => 'Kumpel']);
        $root = sys_get_temp_dir().'/logic-lock-'.bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);

        config()->set('archive.root', $root);
        config()->set('archive.work_lock_hours', 14);

        $frisch = Project::create([
            'name' => 'Frisch', 'rel_path' => 'Frisch.logicx', 'folder' => '/',
            'working_user_id' => $user->id, 'working_since' => now()->subHours(2),
        ]);

        $vergessen = Project::create([
            'name' => 'Vergessen', 'rel_path' => 'Vergessen.logicx', 'folder' => '/',
            'working_user_id' => $user->id, 'working_since' => now()->subHours(20),
        ]);

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertNotNull($frisch->fresh()->working_user_id, 'Eine frische Sperre bleibt stehen.');
        $this->assertNull($vergessen->fresh()->working_user_id);

        $eintrag = Activity::where('project_id', $vergessen->id)->latest('id')->first();

        $this->assertSame('Kumpel', $eintrag->actor());
        $this->assertStringContainsString('von selbst gefallen', $eintrag->sentence());

        exec('rm -rf '.escapeshellarg($root));
    }

    public function test_die_automatische_freigabe_laesst_sich_abschalten(): void
    {
        $user = User::factory()->create();
        $root = sys_get_temp_dir().'/logic-lock-'.bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);

        config()->set('archive.root', $root);
        config()->set('archive.work_lock_hours', 0);

        $project = Project::create([
            'name' => 'Ewig', 'rel_path' => 'Ewig.logicx', 'folder' => '/',
            'working_user_id' => $user->id, 'working_since' => now()->subDays(30),
        ]);

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertNotNull($project->fresh()->working_user_id);

        exec('rm -rf '.escapeshellarg($root));
    }

    public function test_das_angefangen_datum_kommt_aus_der_aeltesten_datei(): void
    {
        $root = sys_get_temp_dir().'/logic-start-'.bin2hex(random_bytes(4));
        $dir = $root.'/Alt.logicx';
        mkdir($dir.'/Alternatives/000', 0o777, true);
        mkdir($dir.'/Media/Audio Files', 0o777, true);
        mkdir($dir.'/Resources', 0o777, true);

        file_put_contents($dir.'/Alternatives/000/ProjectData', 'x');
        file_put_contents($dir.'/Alternatives/000/MetaData.plist',
            '<?xml version="1.0" encoding="UTF-8"?><plist version="1.0"><dict>'
            .'<key>NumberOfTracks</key><integer>4</integer></dict></plist>');
        file_put_contents($dir.'/Media/Audio Files/alt.aif', 'x');

        $damals = mktime(12, 0, 0, 6, 1, 2014);
        touch($dir.'/Media/Audio Files/alt.aif', $damals);

        config()->set('archive.root', $root);
        config()->set('archive.write_ids', false);

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(2014, Project::sole()->started_at?->year);

        exec('rm -rf '.escapeshellarg($root));
    }
}
