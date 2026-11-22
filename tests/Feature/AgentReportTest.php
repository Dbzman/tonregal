<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Device;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AgentReportTest extends TestCase
{
    use RefreshDatabase;

    private User $timo;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('archive.root', '/Users/jemand/Music/Logic');

        $this->timo = User::factory()->create(['name' => 'Timo']);

        Device::create([
            'user_id' => $this->timo->id,
            'name' => 'MacBook',
            'token_hash' => Device::hashToken('geheim-timo'),
        ]);
    }

    private function project(string $relPath, array $attributes = []): Project
    {
        return Project::create(array_merge([
            'name' => basename($relPath, '.logicx'),
            'rel_path' => $relPath,
            'folder' => dirname($relPath),
        ], $attributes));
    }

    private function report(array $open, string $token = 'geheim-timo'): TestResponse
    {
        return $this->withToken($token)->postJson(route('agent.report'), ['open' => $open]);
    }

    public function test_ohne_gueltigen_token_geht_nichts(): void
    {
        $this->postJson(route('agent.report'), ['open' => []])->assertStatus(401);
        $this->report([], 'falsch')->assertStatus(401);
    }

    public function test_ein_offenes_projekt_wird_gesperrt(): void
    {
        $projekt = $this->project('6_Aktuell/Sommerwind.logicx');

        $this->report(['6_Aktuell/Sommerwind.logicx'])
            ->assertOk()
            ->assertJson(['erkannt' => 1, 'übernommen' => 1, 'freigegeben' => 0]);

        $projekt->refresh();

        $this->assertSame($this->timo->id, $projekt->working_user_id);
        $this->assertSame('agent', $projekt->working_source);
        $this->assertNotNull(Device::sole()->last_seen_at);
    }

    public function test_absolute_pfade_werden_auch_verstanden(): void
    {
        $this->project('6_Aktuell/Nachtzug.logicx');

        $this->report(['/Users/jemand/Music/Logic/6_Aktuell/Nachtzug.logicx'])
            ->assertJson(['erkannt' => 1, 'übernommen' => 1]);
    }

    public function test_wird_das_projekt_geschlossen_faellt_die_sperre(): void
    {
        $projekt = $this->project('6_Aktuell/Nachtzug.logicx');

        $this->report(['6_Aktuell/Nachtzug.logicx']);
        $this->report([])->assertJson(['freigegeben' => 1]);

        $this->assertNull($projekt->fresh()->working_user_id);
        $this->assertNull($projekt->fresh()->working_source);
    }

    public function test_eine_handgesetzte_sperre_raeumt_der_agent_nicht_weg(): void
    {
        $projekt = $this->project('6_Aktuell/Brücken.logicx', [
            'working_user_id' => $this->timo->id,
            'working_since' => now()->subHour(),
            'working_source' => 'manual',
        ]);

        $this->report([])->assertJson(['freigegeben' => 0]);

        $this->assertSame($this->timo->id, $projekt->fresh()->working_user_id);
        $this->assertSame('manual', $projekt->fresh()->working_source);
    }

    public function test_fremde_sperren_werden_nicht_uebernommen_sondern_gemeldet(): void
    {
        $kumpel = User::factory()->create(['name' => 'Kumpel']);

        $projekt = $this->project('6_Aktuell/Morgenrot.logicx', [
            'working_user_id' => $kumpel->id,
            'working_since' => now()->subHour(),
            'working_source' => 'manual',
        ]);

        $this->report(['6_Aktuell/Morgenrot.logicx'])->assertJson(['übernommen' => 0]);

        $this->assertSame($kumpel->id, $projekt->fresh()->working_user_id);

        $hinweis = Activity::where('kind', 'conflict')->sole();

        $this->assertSame('Timo', $hinweis->actor());
        $this->assertStringContainsString('Kumpel', $hinweis->sentence());
    }

    public function test_derselbe_konflikt_wird_nicht_im_minutentakt_wiederholt(): void
    {
        $kumpel = User::factory()->create(['name' => 'Kumpel']);

        $this->project('6_Aktuell/Morgenrot.logicx', [
            'working_user_id' => $kumpel->id,
            'working_since' => now()->subHour(),
            'working_source' => 'manual',
        ]);

        $this->report(['6_Aktuell/Morgenrot.logicx']);
        $this->report(['6_Aktuell/Morgenrot.logicx']);
        $this->report(['6_Aktuell/Morgenrot.logicx']);

        $this->assertSame(1, Activity::where('kind', 'conflict')->count());
    }

    public function test_der_verlauf_nennt_den_richtigen_namen(): void
    {
        $projekt = $this->project('6_Aktuell/Winterlied.logicx');

        $this->report(['6_Aktuell/Winterlied.logicx']);

        $auf = Activity::where('project_id', $projekt->id)->latest('id')->first();

        $this->assertSame('Timo', $auf->actor());
        $this->assertSame('agent', $auf->source);
        $this->assertSame('hat es in Logic geöffnet', $auf->sentence());

        $this->report([]);

        $zu = Activity::where('project_id', $projekt->id)->latest('id')->first();

        $this->assertSame('Timo', $zu->actor());
        $this->assertSame('hat es in Logic geschlossen', $zu->sentence());
    }

    public function test_unbekannte_pfade_stoeren_nicht(): void
    {
        $this->report(['Gibtsnicht/Weg.logicx'])
            ->assertOk()
            ->assertJson([
                'erkannt' => 0,
                'übernommen' => 0,
                'gemeldet' => 1,
                'unbekannt' => ['Gibtsnicht/Weg.logicx'],
            ]);
    }

    public function test_die_antwort_taugt_als_diagnose_fuer_die_menueleiste(): void
    {
        $this->project('6_Aktuell/Sommerwind.logicx');

        $this->withToken('geheim-timo')->postJson(route('agent.report'), [
            'open' => ['6_Aktuell/Sommerwind.logicx', 'Quatsch/Nix.logicx'],
            'syncthing_device' => 'BPDFDTU',
            'archive_root' => '/Users/jemand/Music/Logic',
        ])->assertOk()->assertJson([
            'gemeldet' => 2,
            'erkannt' => 1,
            'offen' => ['6_Aktuell/Sommerwind.logicx'],
            'unbekannt' => ['Quatsch/Nix.logicx'],
            'gerät' => 'MacBook',
            'benutzer' => 'Timo',
            'syncthing_bekannt' => true,
            'wurzel_passt' => true,
        ]);

        $this->assertSame('BPDFDTU', Device::sole()->syncthing_device);
    }

    public function test_ein_anderer_archivordner_wird_gemeldet(): void
    {
        $this->withToken('geheim-timo')->postJson(route('agent.report'), [
            'open' => [],
            'archive_root' => '/Volumes/Platte/Ganz andere Musik',
        ])->assertOk()->assertJson(['wurzel_passt' => false]);
    }

    public function test_ohne_syncthing_bleibt_die_id_leer(): void
    {
        $this->report([])->assertOk()->assertJson(['syncthing_bekannt' => false]);

        $this->assertNull(Device::sole()->syncthing_device);
    }
}
