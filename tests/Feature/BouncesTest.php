<?php

namespace Tests\Feature;

use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Widgets\BounceProgress;
use App\Models\Project;
use App\Models\User;
use App\Support\Bounces;
use App\Support\LocalSetup;
use App\Support\OpenInLogic;
use App\Support\Updates;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Tests\TestCase;

class BouncesTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private bool $logicRuns = false;

    private bool $helperRuns = true;

    private bool $helperStarts = true;

    private int $copies = 0;

    private string $signature = 'gleiche';

    private string $installedSignature = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/tonregal-bounce-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->base.'/Musik/Lied.logicx/Resources');
        File::ensureDirectoryExists($this->base.'/storage/framework/views');
        File::ensureDirectoryExists($this->base.'/resources/Tonregal Bounce.app/Contents/MacOS');
        $this->base = realpath($this->base);
        File::put($this->base.'/resources/Tonregal Bounce.app/Contents/MacOS/Tonregal Bounce', 'eins');

        $this->app->useStoragePath($this->base.'/storage');
        config(['nativephp-internal.running' => true, 'archive.bounce_helper' => $this->base.'/resources/Tonregal Bounce.app']);
        app(LocalSetup::class)->save('Anna', $this->base.'/Musik');

        Http::fake(['*' => Http::response(['open' => false])]);
        Process::fake(function (PendingProcess $process) {
            $command = (array) $process->command;

            if ($command[0] === '/usr/bin/ditto') {
                File::copyDirectory($command[2], $command[3]);
                $this->copies++;
                $this->installedSignature = $this->signature;
            }

            return match (true) {
                $command[0] === '/usr/bin/open' => Process::result(exitCode: $this->helperStarts ? 0 : 1),
                $command[0] === '/bin/ps' && $command[1] === '-p' => Process::result($this->helperRuns ? '/x/Tonregal Bounce.app/Contents/MacOS/Tonregal Bounce' : ''),
                $command[0] === '/bin/ps' => Process::result($this->logicRuns ? '  812 Sun Dec 27 10:00:00 2026     /Applications/Logic Pro.app/Contents/MacOS/Logic Pro' : ''),
                $command[0] === '/usr/bin/codesign' => Process::result($this->installedSignature),
                default => Process::result(),
            };
        });

        $this->actingAs(User::factory()->create(['name' => 'Anna']));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_the_helper_gets_the_project_and_the_place_for_the_file(): void
    {
        $project = $this->project();

        $this->assertNull(app(Bounces::class)->start($project));
        $this->assertTrue(app(Bounces::class)->isRunning());

        $workspace = $this->base.'/storage/app/bounce';
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [
            '/usr/bin/open', '-n', '-g', $workspace.'/Tonregal Bounce.app', '--args',
            $this->base.'/Musik/Lied.logicx', $workspace, $this->base.'/Musik/Bounces/Lied.m4a',
        ]);

        $this->assertStringContainsString('läuft schon', app(Bounces::class)->start($project));
    }

    public function test_the_helper_is_only_replaced_when_it_changed(): void
    {
        $this->bounceOnce();
        $this->bounceOnce();
        $this->assertSame(1, $this->copies);

        File::put($this->base.'/resources/Tonregal Bounce.app/Contents/MacOS/Tonregal Bounce', 'zwei');
        $this->bounceOnce();
        $this->assertSame(2, $this->copies);
        Process::assertNotRan(fn (PendingProcess $process): bool => $process->command[0] === '/usr/bin/tccutil');
    }

    public function test_the_permission_is_only_asked_for_again_when_the_signature_changed(): void
    {
        $this->bounceOnce();

        $this->signature = 'andere';
        File::put($this->base.'/resources/Tonregal Bounce.app/Contents/MacOS/Tonregal Bounce', 'zwei');
        $this->bounceOnce();

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['/usr/bin/tccutil', 'reset', 'Accessibility', 'eu.dbzman-online.tonregal.bounce']);
    }

    public function test_it_does_not_start_when_something_is_in_the_way(): void
    {
        $project = $this->project();

        $this->logicRuns = true;
        $this->assertStringContainsString('Beende zuerst Logic', app(Bounces::class)->start($project));
        $this->logicRuns = false;

        File::ensureDirectoryExists($this->base.'/Musik/Bounces');
        File::put($this->base.'/Musik/Bounces/Lied.m4a', 'von Hand');
        $this->assertStringContainsString('liegt schon eine Datei', app(Bounces::class)->start($project));
        File::delete($this->base.'/Musik/Bounces/Lied.m4a');

        $this->helperStarts = false;
        $this->assertStringContainsString('nicht starten', app(Bounces::class)->start($project));

        $project->update(['rel_path' => 'Weg.logicx']);
        $this->assertStringContainsString('nicht mehr dort', app(Bounces::class)->start($project));

        File::deleteDirectory($this->base.'/resources/Tonregal Bounce.app');
        $this->assertStringContainsString('fertigen Programm', app(Bounces::class)->start($project));

        $this->assertFalse(app(Bounces::class)->isRunning());
    }

    public function test_a_finished_bounce_is_attached_and_announced_once(): void
    {
        $project = $this->project();
        app(Bounces::class)->start($project);
        $this->report('bounct');

        Livewire::test(BounceProgress::class)->assertSee('Lied wird gebounct')->assertNotNotified();
        $this->assertNull($project->fresh()->bounce);

        $this->finish('Lied.m4a');

        Livewire::test(BounceProgress::class)->assertDontSee('gebounct')
            ->assertNotified('Der Bounce von Lied ist fertig')
            ->assertDispatched('bounce-finished');
        Livewire::test(BounceProgress::class)->assertNotNotified();

        $this->assertSame('Lied.m4a', $project->fresh()->bounce);
        $this->assertSame(0, $project->activities()->count());
        $this->assertFalse(app(Bounces::class)->isRunning());
    }

    public function test_missing_plugins_end_up_in_the_history(): void
    {
        $project = $this->project();
        app(Bounces::class)->start($project);
        $this->finish('Lied.m4a', ['Das Plug-in „Orgel" ist nicht verfügbar.', 'Das Plug-in „Orgel" ist nicht verfügbar.']);

        // Das Fenster ist zu, abgeholt wird es vom Zeitplaner.
        app(Bounces::class)->settle();

        $comment = $project->activities()->sole();
        $this->assertSame("Der Bounce ist unvollständig.\nDas Plug-in „Orgel\" ist nicht verfügbar.", $comment->body);
        $this->assertSame('Anna', $comment->actor());

        Livewire::test(BounceProgress::class)->assertNotified('Der Bounce von Lied ist unvollständig');
    }

    public function test_a_failure_says_why_and_leaves_no_copy_behind(): void
    {
        $project = $this->project();
        app(Bounces::class)->start($project);
        File::ensureDirectoryExists($this->base.'/storage/app/bounce/Tonregal-Bounce AB12.logicx/Resources');
        File::put($this->base.'/storage/app/bounce/Tonregal-Bounce AB12.aif', 'halb');
        $this->report('fehler', 'Der Bounce ist stumm.');

        app(Bounces::class)->settle();

        $this->assertSame('Der Bounce ist stumm.', app(Bounces::class)->takeResult()['text']);
        $this->assertSame([], File::glob($this->base.'/storage/app/bounce/Tonregal-Bounce *'));
        $this->assertNull($project->fresh()->bounce);
        $this->assertNull(app(Bounces::class)->start($project));
    }

    public function test_a_helper_that_vanished_does_not_block_forever(): void
    {
        $project = $this->project();
        app(Bounces::class)->start($project);

        app(Bounces::class)->settle();
        $this->assertTrue(app(Bounces::class)->isRunning(), 'Es darf einen Moment dauern, bis es sich meldet.');

        $this->travel(2)->minutes();
        app(Bounces::class)->settle();
        $this->assertFalse(app(Bounces::class)->isRunning());

        app(Bounces::class)->start($project);
        $this->report('bounct');
        $this->travel(2)->hours();
        app(Bounces::class)->settle();
        $this->assertTrue(app(Bounces::class)->isRunning(), 'Lange Projekte dürfen lange brauchen.');

        $this->helperRuns = false;
        app(Bounces::class)->settle();
        $this->assertStringContainsString('unterbrochen', app(Bounces::class)->takeResult()['text']);
    }

    public function test_the_missing_permission_is_shown(): void
    {
        app(Bounces::class)->start($this->project());
        $this->report('freigabe');

        Livewire::test(BounceProgress::class)->assertSee('Bedienungshilfen')->assertSee('ac-bounce-ask');
    }

    public function test_projects_with_the_same_name_get_their_own_file(): void
    {
        File::ensureDirectoryExists($this->base.'/Musik/Alt/Lied.logicx');
        $project = $this->project(['uid' => 'abcdef123456']);
        $other = $this->project(['uid' => '999999123456', 'name' => 'lied', 'rel_path' => 'Alt/Lied.logicx', 'folder' => 'Alt']);

        app(Bounces::class)->start($project);
        $this->finish('Lied [abcdef].m4a');
        app(Bounces::class)->settle();

        $this->assertSame('Lied [abcdef].m4a', $project->fresh()->bounce);
        $this->assertNull($other->fresh()->bounce);
    }

    public function test_the_scan_keeps_files_of_projects_with_the_same_name_apart(): void
    {
        $id = 'a1b2c3d4-0000-4000-8000-000000000001';
        File::put($this->base.'/Musik/Lied.logicx/Resources/.archive-id', $id);
        File::ensureDirectoryExists($this->base.'/Musik/Lied.logicx/Alternatives/000');
        File::put($this->base.'/Musik/Lied.logicx/Alternatives/000/ProjectData', 'x');
        File::ensureDirectoryExists($this->base.'/Musik/Bounces');
        File::put($this->base.'/Musik/Bounces/Lied.m4a', 'anderes');
        File::put($this->base.'/Musik/Bounces/Lied ['.substr($id, 0, 6).'].m4a', 'dieses');

        Artisan::call('archive:scan');

        $this->assertSame('Lied [a1b2c3].m4a', Project::where('uid', $id)->sole()->bounce);
    }

    public function test_the_button_starts_a_bounce_and_disappears_afterwards(): void
    {
        $project = $this->project(['status' => 'aktuell']);
        $details = TestAction::make('details')->table($project);

        Livewire::test(ListProjects::class)->mountAction($details)->assertMountedActionModalSee('Bounce erzeugen');
        Livewire::test(ListProjects::class)
            ->callAction([$details, TestAction::make('createBounce')->schemaComponent()])
            ->assertNotified('Der Bounce läuft')
            ->assertDispatched('bounce-started');
        $this->assertTrue(app(Bounces::class)->isRunning());

        $project->update(['bounce' => 'Lied.m4a']);
        Livewire::test(ListProjects::class)->mountAction($details)->assertMountedActionModalDontSee('Bounce erzeugen');
    }

    public function test_on_the_server_there_is_no_button(): void
    {
        $project = $this->project(['status' => 'aktuell']);
        config(['nativephp-internal.running' => false, 'app.env' => 'local']);

        Livewire::test(ListProjects::class)->mountAction(TestAction::make('details')->table($project))
            ->assertMountedActionModalSee('In Logic öffnen')
            ->assertMountedActionModalDontSee('Bounce erzeugen');
    }

    public function test_opening_and_updating_wait_for_the_bounce(): void
    {
        $project = $this->project(['status' => 'aktuell']);
        app(Bounces::class)->start($project);

        Livewire::test(ListProjects::class)->callTableAction('open_in_logic', $project)->assertNotified('Logic bounct gerade');

        $this->mock(OpenInLogic::class)->shouldReceive('projects')->andReturn([]);
        $this->app->setBasePath($this->base.'/Programme/Tonregal.app/Contents/Resources/build/app');
        File::ensureDirectoryExists($this->base.'/Programme');
        $this->assertStringContainsString('Bounce', app(Updates::class)->obstacle());
    }

    public function test_the_page_shows_the_progress_in_the_top_bar(): void
    {
        app(Bounces::class)->start($this->project());
        $this->report('oeffnet');

        $this->get('/admin/projects')->assertOk()->assertSee('Logic öffnet Lied');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function project(array $attributes = []): Project
    {
        return Project::create(['name' => 'Lied', 'rel_path' => 'Lied.logicx', 'folder' => '/', ...$attributes]);
    }

    private function bounceOnce(): void
    {
        $this->assertNull(app(Bounces::class)->start(Project::first() ?? $this->project()));
        $this->report('fehler', 'Test');
        app(Bounces::class)->settle();
    }

    /**
     * @param  list<string>  $notices
     */
    private function finish(string $file, array $notices = []): void
    {
        File::ensureDirectoryExists($this->base.'/Musik/Bounces');
        File::put($this->base.'/Musik/Bounces/'.$file, 'ton');
        $this->report('fertig', notices: $notices);
    }

    /**
     * @param  list<string>  $notices
     */
    private function report(string $state, ?string $text = null, array $notices = []): void
    {
        File::put($this->base.'/storage/app/bounce/stand.json', json_encode(['stand' => $state, 'text' => $text, 'pid' => 4711, 'hinweise' => $notices]));
    }
}
