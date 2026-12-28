<?php

namespace Tests\Feature;

use App\Filament\Pages\BounceMany;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Widgets\BounceProgress;
use App\Models\Project;
use App\Models\User;
use App\Support\BounceQueue;
use App\Support\Bounces;
use App\Support\LocalSetup;
use App\Support\Updates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\TestCase;

class BounceQueueTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private bool $logicRuns = false;

    private bool $isLocked = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/tonregal-schlange-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->base.'/Musik/Bounces');
        File::ensureDirectoryExists($this->base.'/storage/framework/views');
        File::ensureDirectoryExists($this->base.'/Tonregal Bounce.app/Contents/MacOS');
        $this->base = realpath($this->base);
        File::put($this->base.'/Tonregal Bounce.app/Contents/MacOS/Tonregal Bounce', 'eins');

        $this->app->useStoragePath($this->base.'/storage');
        config([
            'nativephp-internal.running' => true,
            'nativephp-internal.secret' => 'erster-start',
            'archive.bounce_helper' => $this->base.'/Tonregal Bounce.app',
        ]);
        app(LocalSetup::class)->save('Anna', $this->base.'/Musik');

        Http::fake(fn (Request $request) => Http::response(str_contains($request->url(), 'child-process/') ? ['pid' => 1, 'settings' => []] : ['open' => false]));
        Process::fake(function (PendingProcess $process) {
            $command = (array) $process->command;

            if ($command[0] === '/usr/bin/ditto') {
                File::copyDirectory($command[2], $command[3]);
            }

            return match (true) {
                $command[0] === '/usr/sbin/ioreg' => Process::result('      "IOConsoleLocked" = '.($this->isLocked ? 'Yes' : 'No')),
                $command[0] === '/bin/ps' && $command[1] === '-p' => Process::result('/x/Tonregal Bounce.app/Contents/MacOS/Tonregal Bounce'),
                $command[0] === '/bin/ps' => Process::result($this->logicRuns ? '  812 Sun Dec 27 10:00:00 2026     /Applications/Logic Pro.app/Contents/MacOS/Logic Pro' : ''),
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

    public function test_it_works_through_all_projects_one_after_the_other(): void
    {
        [$first, $second] = [$this->project('Eins', ['saved_at' => now()]), $this->project('Zwei', ['saved_at' => now()->subDay()])];
        $this->project('Fertig', ['bounce' => 'Fertig.m4a']);
        $this->project('Fort', ['missing_since' => now()]);
        $this->project('Kaputt', ['incomplete' => true]);

        $this->assertNull($this->queue()->start(['offen']));
        $this->assertSame([$first->id, $second->id], $this->queue()->state()['ids']);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'child-process/start-php') && in_array('bounces:work', $request['cmd'], true));

        $this->queue()->step();
        $this->assertStringContainsString('Bounce startet', app(Bounces::class)->progress());
        $this->queue()->step();
        $this->assertCount(1, $this->queue()->state()['ids'], 'Es läuft immer nur einer.');

        $this->succeed('Eins');
        $this->queue()->step();
        $this->assertSame('Eins.m4a', $first->fresh()->bounce);
        $this->succeed('Zwei', ['Das Plug-in „Orgel" fehlt.']);
        $this->queue()->step();

        $this->assertFalse($this->queue()->isActive());
        $this->assertSame(2, $this->queue()->state()['done']);
        $this->assertSame([['project' => $second->id, 'name' => 'Zwei', 'text' => 'Das Plug-in „Orgel" fehlt.']], $this->queue()->state()['incomplete']);
        $this->assertSame('Anna', $second->activities()->sole()->actor(), 'Der Prozess dahinter ist nicht angemeldet.');
        $this->assertSame(['Alle Bounces sind durch'], $this->notifications(), 'Eine Meldung am Ende statt einer je Projekt.');
        $this->assertNull(app(Bounces::class)->takeResult());
    }

    public function test_only_the_chosen_states_and_the_wanted_ones_first(): void
    {
        $open = $this->project('Offen', ['saved_at' => now()]);
        $current = $this->project('Aktuell', ['status' => 'aktuell', 'saved_at' => now()->subYear()]);
        $wanted = $this->project('Gewollt', ['status' => 'bounce', 'saved_at' => now()->subYears(2)]);
        $this->project('Weg', ['status' => 'weg']);

        $this->queue()->start(['offen', 'aktuell', 'bounce']);
        $this->assertSame([$wanted->id, $current->id, $open->id], $this->queue()->state()['ids']);

        $this->assertStringContainsString('läuft schon', $this->queue()->start(['weg']));
        $this->queue()->clear();
        $this->assertStringContainsString('kein Projekt', $this->queue()->start(['material']));
    }

    public function test_a_failure_does_not_hold_up_the_rest(): void
    {
        $this->project('Eins', ['saved_at' => now()]);
        $second = $this->project('Zwei');
        $this->queue()->start(['offen']);

        $this->queue()->step();
        $this->report('fehler', 'Der Bounce ist stumm.');
        $this->queue()->step();
        $this->assertSame('Der Bounce ist stumm.', $this->queue()->state()['failed'][0]['text']);

        $this->succeed('Zwei');
        $this->queue()->step();
        $this->assertSame('Zwei.m4a', $second->fresh()->bounce);
        $this->assertFalse($this->queue()->isActive());
    }

    public function test_it_stops_when_nothing_works_any_more(): void
    {
        foreach (range(1, 5) as $number) {
            $this->project('Lied '.$number);
        }

        $this->queue()->start(['offen']);

        foreach (range(1, 3) as $number) {
            $this->queue()->step();
            $this->report('fehler', 'Logic hat keine Audiodatei geschrieben.');
        }

        $this->queue()->step();

        $state = $this->queue()->state();
        $this->assertFalse($this->queue()->isActive());
        $this->assertCount(2, $state['ids']);
        $this->assertStringContainsString('dreimal hintereinander', $state['reason']);
        $this->assertFalse(app(Bounces::class)->isRunning());

        $this->queue()->resume();
        $this->queue()->step();
        $this->assertTrue(app(Bounces::class)->isRunning());
    }

    public function test_a_missing_permission_stops_it_at_once_and_keeps_the_project(): void
    {
        $project = $this->project('Eins');
        $this->project('Zwei');
        $this->queue()->start(['offen']);
        $this->queue()->step();
        $this->report('fehler', 'Die Freigabe fehlt noch.', reason: 'freigabe');
        $this->queue()->step();

        $state = $this->queue()->state();
        $this->assertFalse($this->queue()->isActive());
        $this->assertSame('Die Freigabe fehlt noch.', $state['reason']);
        $this->assertSame($project->id, $state['ids'][0]);
        $this->assertSame(0, $state['done']);
        $this->assertSame(['Die Bounces sind angehalten'], $this->notifications());
    }

    public function test_it_waits_while_logic_is_used_or_the_screen_is_locked(): void
    {
        $this->project('Eins');
        $this->queue()->start(['offen']);

        $this->logicRuns = true;
        $this->queue()->step();
        $this->assertStringContainsString('Logic beendest', $this->queue()->state()['waiting']);

        $this->logicRuns = false;
        $this->isLocked = true;
        $this->queue()->step();
        $this->assertStringContainsString('entsperrt', $this->queue()->state()['waiting']);
        $this->assertFalse(app(Bounces::class)->isRunning());

        $this->isLocked = false;
        $this->queue()->step();
        $this->assertNull($this->queue()->state()['waiting']);
        $this->assertTrue(app(Bounces::class)->isRunning());
    }

    public function test_what_a_locked_screen_interrupted_is_tried_once_more(): void
    {
        $project = $this->project('Eins');
        $this->queue()->start(['offen']);
        $this->queue()->step();

        $this->isLocked = true;
        $this->report('fehler', 'Der Bounce-Dialog ist nicht aufgegangen.');
        $this->queue()->step();
        $this->assertSame([$project->id], $this->queue()->state()['ids']);
        $this->assertSame([], $this->queue()->state()['failed']);

        $this->isLocked = false;
        $this->queue()->step();
        $this->isLocked = true;
        $this->report('fehler', 'Der Bounce-Dialog ist nicht aufgegangen.');
        $this->queue()->step();
        $this->assertCount(1, $this->queue()->state()['failed'], 'Sonst liefe es ewig im Kreis.');
    }

    public function test_pausing_lets_the_current_one_finish(): void
    {
        $first = $this->project('Eins', ['saved_at' => now()]);
        $second = $this->project('Zwei');
        $this->queue()->start(['offen']);
        $this->queue()->step();
        $this->queue()->pause();

        $this->succeed('Eins');
        $this->queue()->step();
        $this->assertSame('Eins.m4a', $first->fresh()->bounce);
        $this->assertFalse(app(Bounces::class)->isRunning());
        $this->assertSame([$second->id], $this->queue()->state()['ids']);

        $this->queue()->resume();
        $this->queue()->step();
        $this->assertTrue(app(Bounces::class)->isRunning());
    }

    public function test_after_a_restart_logic_does_not_open_on_its_own(): void
    {
        $this->project('Eins');
        $this->queue()->start(['offen']);

        config(['nativephp-internal.secret' => 'zweiter-start']);
        $this->assertFalse($this->queue()->isActive());
        $this->queue()->step();
        $this->assertFalse(app(Bounces::class)->isRunning());

        $this->queue()->resume();
        $this->assertTrue($this->queue()->isActive());
    }

    public function test_projects_that_changed_meanwhile_are_left_out(): void
    {
        $first = $this->project('Eins', ['saved_at' => now()]);
        $this->project('Zwei');
        $this->queue()->start(['offen']);
        $first->update(['bounce' => 'von Hand.m4a']);

        $this->queue()->step();
        $this->queue()->step();

        $this->assertSame(1, $this->queue()->state()['total']);
        $this->assertStringContainsString('startet', app(Bounces::class)->progress());
    }

    public function test_logic_and_updates_stay_out_of_the_way(): void
    {
        $project = $this->project('Eins', ['status' => 'aktuell']);
        $this->queue()->start(['aktuell']);

        $this->assertStringContainsString('viele Projekte', app(Bounces::class)->start($project));
        Livewire::test(ListProjects::class)->callTableAction('open_in_logic', $project)->assertNotified('Logic ist mit den Bounces beschäftigt');

        $this->app->setBasePath($this->base.'/Programme/Tonregal.app/Contents/Resources/build/app');
        File::ensureDirectoryExists($this->base.'/Programme');
        $this->assertStringContainsString('viele Projekte', app(Updates::class)->obstacle());
    }

    public function test_the_worker_runs_until_the_queue_stops_and_only_once(): void
    {
        $this->project('Eins');
        $this->queue()->start(['offen']);
        Sleep::fake();
        Sleep::whenFakingSleep(fn () => app(Bounces::class)->isRunning() ? $this->succeed('Eins') : null);

        $this->artisan('bounces:work')->assertSuccessful();

        $this->assertSame('Eins.m4a', Project::sole()->bounce);
        $this->assertFalse($this->queue()->isActive());
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['/usr/bin/caffeinate', '-d', '-i', '-w', (string) getmypid()]);
    }

    public function test_a_second_worker_gives_up(): void
    {
        $this->project('Eins');
        $this->queue()->start(['offen']);
        Sleep::fake();

        $lock = fopen($this->base.'/storage/app/bounce/arbeiter.lock', 'c');
        flock($lock, LOCK_EX);
        $this->artisan('bounces:work')->assertSuccessful();
        fclose($lock);

        Sleep::assertNeverSlept();
        $this->assertFalse(app(Bounces::class)->isRunning());
    }

    public function test_logics_settings_are_put_back_after_a_crash(): void
    {
        $workspace = $this->base.'/storage/app/bounce';
        $reset = [$this->base.'/Tonregal Bounce.app/Contents/MacOS/Tonregal Bounce', '--zuruecksetzen', $workspace];
        $wasReset = fn (PendingProcess $process): bool => $process->command === $reset;

        app(Bounces::class)->start($this->project('Eins'));
        File::put($workspace.'/logic-einstellungen.plist', 'vorher');
        app(Bounces::class)->recover();
        Process::assertNotRan($wasReset);

        $this->report('fehler', 'Test');
        app(Bounces::class)->settle();
        $this->logicRuns = true;
        app(Bounces::class)->recover();
        Process::assertNotRan($wasReset);

        $this->logicRuns = false;
        app(Bounces::class)->recover();
        Process::assertRan($wasReset);
    }

    public function test_the_page_leads_through_the_whole_thing(): void
    {
        $this->project('Eins', ['saved_at' => now()]);
        $this->project('Zwei', ['status' => 'aktuell']);
        $this->project('Drei', ['status' => 'weg']);

        $this->get('/admin/projects')->assertSee('/admin/bouncen');
        $this->get('/admin/bouncen')->assertOk()->assertSee('2 Projekte bouncen');

        $page = Livewire::test(BounceMany::class)
            ->set('states', ['offen'])->assertSee('1 Projekt bouncen')
            ->set('states', [])->assertSee('0 Projekte bouncen')
            ->set('states', ['offen', 'aktuell'])->call('start')->assertNotNotified()
            ->assertSee('0 von 2 erledigt')->assertSee('Anhalten');

        $this->queue()->step();
        $page->call('$refresh')->assertSee('Nach diesem anhalten')->call('pause')->assertSee('Danach ist Pause');

        $this->report('fehler', 'Der Bounce ist stumm.');
        $page->call('$refresh')->assertSee('Angehalten bei 1 von 2')->assertSee('Nicht geklappt')->assertSee('Der Bounce ist stumm.')
            ->call('resume')->assertSee('1 von 2 erledigt');

        $this->queue()->step();
        $this->succeed('Eins');
        $this->queue()->step();
        $page->call('$refresh')->assertSee('Fertig: 1 von 2 haben geklappt')->call('clear')->assertSee('Fehlende Bounces erzeugen');
    }

    public function test_the_top_bar_counts_along(): void
    {
        $this->project('Eins', ['saved_at' => now()]);
        $this->project('Zwei');
        $this->queue()->start(['offen']);
        $this->queue()->step();
        $this->report('bounct');

        $bar = Livewire::test(BounceProgress::class)->assertSee('0/2')->assertSee('Eins wird gebounct')->assertSee('/admin/bouncen');
        $this->succeed('Eins');
        $bar->call('refreshProgress')->assertSee('1/2')->assertDispatched('bounce-finished')->assertNotNotified();
        $this->queue()->pause();
        $bar->call('refreshProgress')->assertSee('Bounces angehalten');
    }

    public function test_on_the_server_there_is_no_page(): void
    {
        config(['nativephp-internal.running' => false, 'app.env' => 'local']);

        $this->get('/admin/bouncen')->assertForbidden();
    }

    private function queue(): BounceQueue
    {
        return app(BounceQueue::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function project(string $name, array $attributes = []): Project
    {
        File::ensureDirectoryExists($this->base.'/Musik/'.$name.'.logicx');

        return Project::create(['name' => $name, 'rel_path' => $name.'.logicx', 'folder' => '/', ...$attributes]);
    }

    /**
     * @param  list<string>  $notices
     */
    private function succeed(string $name, array $notices = []): void
    {
        File::put($this->base.'/Musik/Bounces/'.$name.'.m4a', 'ton');
        $this->report('fertig', notices: $notices);
    }

    /**
     * @param  list<string>  $notices
     */
    private function report(string $state, ?string $text = null, array $notices = [], ?string $reason = null): void
    {
        File::put($this->base.'/storage/app/bounce/stand.json', json_encode(['stand' => $state, 'text' => $text, 'pid' => 4711, 'hinweise' => $notices, 'grund' => $reason]));
    }

    /**
     * @return list<string>
     */
    private function notifications(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/notification'))
            ->map(fn (array $pair): string => $pair[0]['title'])->values()->all();
    }
}
