<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_eine_entscheidung_landet_im_verlauf(): void
    {
        $user = User::factory()->create(['name' => 'Timo']);
        $project = Project::create(['name' => 'Sommerwind', 'rel_path' => 'Sommerwind.logicx', 'folder' => '/']);

        $this->actingAs($user);
        $project->update(['status' => 'bounce']);

        $activity = Activity::sole();

        $this->assertSame('status', $activity->kind);
        $this->assertSame('app', $activity->source);
        $this->assertSame($user->id, $activity->user_id);
        $this->assertNull($activity->meta['from']);
        $this->assertSame('bounce', $activity->meta['to']);
        $this->assertSame('Timo', $activity->actor());
        $this->assertSame('hat auf „bouncen“ gesetzt', $activity->sentence());
    }

    public function test_das_zuruecknehmen_wird_als_solches_festgehalten(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Nachtzug', 'rel_path' => 'Nachtzug.logicx', 'folder' => '/', 'status' => 'weg']);

        $this->actingAs($user);
        $project->update(['status' => null]);

        $this->assertSame('hat die Entscheidung zurückgenommen', Activity::sole()->sentence());
    }

    public function test_notizen_werden_mit_text_protokolliert(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Brücken', 'rel_path' => 'Brücken.logicx', 'folder' => '/']);

        $this->actingAs($user);
        $project->update(['note' => 'Bass neu einspielen']);

        $activity = Activity::sole();

        $this->assertSame('note', $activity->kind);
        $this->assertSame('Bass neu einspielen', $activity->body);
    }

    public function test_ein_scan_schreibt_nichts_in_den_verlauf(): void
    {
        $project = Project::create(['name' => 'Funke', 'rel_path' => 'Funke.logicx', 'folder' => '/']);

        // So fasst der Scanner ein Projekt an: viele Felder, aber nie Status
        // oder Notiz.
        $project->update([
            'tracks' => 10,
            'size_bytes' => 12345,
            'scanned_at' => now(),
            'missing_since' => now(),
        ]);

        $this->assertSame(0, Activity::count());
    }

    public function test_eine_aenderung_ohne_angemeldeten_benutzer_bleibt_ohne_namen(): void
    {
        $project = Project::create(['name' => 'Orchester', 'rel_path' => 'Orchester.logicx', 'folder' => '/']);

        $project->update(['status' => 'archiv']);

        $activity = Activity::sole();

        $this->assertNull($activity->user_id);
        $this->assertSame('unbekannt', $activity->actor());
    }

    public function test_eine_dateiaenderung_von_syncthing_wird_als_unsicher_gekennzeichnet(): void
    {
        $project = Project::create(['name' => 'Morgenrot', 'rel_path' => 'Morgenrot.logicx', 'folder' => '/']);

        $activity = $project->activities()->create([
            'kind' => 'file',
            'source' => 'syncthing',
            'meta' => ['device' => 'BPDFDTU', 'files' => 23],
        ]);

        $this->assertTrue($activity->isUncertain());
        $this->assertSame('Gerät BPDFDTU', $activity->actor());
        $this->assertSame('hat die Dateien geändert', $activity->sentence());
    }

    public function test_der_verlauf_eines_projekts_kommt_neueste_zuerst(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Erster Schnee', 'rel_path' => 'Erster Schnee.logicx', 'folder' => '/']);

        $this->actingAs($user);
        $project->update(['status' => 'material']);
        $this->travel(1)->minutes();
        $project->update(['note' => 'doch nicht']);

        $this->assertSame(['note', 'status'], $project->activities()->pluck('kind')->all());
    }

    public function test_ein_geteilter_rechner_wird_nicht_dauerhaft_angemeldet(): void
    {
        $studio = User::factory()->create(['name' => 'Studio', 'shared' => true]);

        $this->assertTrue($studio->shared);
        $this->assertFalse(User::factory()->create()->shared);
    }
}
