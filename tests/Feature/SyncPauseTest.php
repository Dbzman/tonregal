<?php

namespace Tests\Feature;

use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Project;
use App\Models\User;
use App\Support\LocalSetup;
use App\Support\StatusMenu;
use App\Support\SyncPause;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Native\Desktop\Events\Menu\MenuItemClicked;
use Native\Desktop\Facades\Shell;
use Tests\TestCase;

class SyncPauseTest extends TestCase
{
    use RefreshDatabase;

    private const PROGRAM = '/opt/test/bin/syncthing';

    private string $base;

    /** @var array<string, array{path: string, paused: bool}> */
    private array $folders;

    private bool $running = true;

    private bool $refuses = false;

    private bool $appRuns = true;

    private int $appPid = 4711;

    /** @var list<string> */
    private array $changes = [];

    /** @var list<list<string>> */
    private array $guards = [];

    protected function setUp(): void
    {
        parent::setUp();

        $base = sys_get_temp_dir().'/tonregal-pause-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($base.'/Musik/Lied.logicx');
        File::ensureDirectoryExists($base.'/Musik Alt');
        File::ensureDirectoryExists($base.'/storage/framework/views');
        $this->base = realpath($base);
        $this->app->useStoragePath($this->base.'/storage');
        config(['nativephp-internal.running' => true]);
        app(LocalSetup::class)->save('Timo', $this->base.'/Musik');

        $this->folders = [
            'alt' => ['path' => $this->base.'/Musik Alt', 'paused' => false],
            'musik' => ['path' => $this->base.'/Musik/', 'paused' => false],
        ];

        Process::fake(fn (PendingProcess $process) => $this->answer((array) $process->command));
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => Http::response(str_contains($request->url(), ':8384') ? ['status' => 'OK'] : ['open' => false]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_only_the_folder_with_the_open_project_rests_and_continues_afterwards(): void
    {
        $this->open('Lied.logicx');
        $this->open('Lied.logicx');
        $this->assertSame(['musik true'], $this->changes);
        $this->assertSame('von-uns', $this->pause()->state());

        $this->open();
        $this->open();
        $this->assertSame(['musik true', 'musik false'], $this->changes);
        $this->assertSame('laeuft', $this->pause()->state());
    }

    public function test_an_archive_inside_a_bigger_synced_folder_counts_too(): void
    {
        $this->folders = ['alles' => ['path' => $this->base, 'paused' => false]];

        $this->open('Lied.logicx');

        $this->assertSame(['alles true'], $this->changes);
    }

    public function test_an_archive_outside_of_syncthing_changes_nothing(): void
    {
        unset($this->folders['musik']);

        $this->open('Lied.logicx');

        $this->assertSame([], $this->changes);
        $this->assertNull($this->pause()->state());
    }

    public function test_a_pause_set_by_hand_is_never_lifted(): void
    {
        $this->folders['musik']['paused'] = true;

        $this->open('Lied.logicx');
        $this->open();

        $this->assertSame([], $this->changes);
        $this->assertSame('von-hand', $this->pause()->state());
    }

    public function test_continuing_by_hand_counts_until_the_project_is_closed(): void
    {
        $this->open('Lied.logicx');
        $this->folders['musik']['paused'] = false;

        $this->open('Lied.logicx');
        $this->assertSame(['musik true'], $this->changes);

        $this->open();
        $this->open('Lied.logicx');
        $this->assertSame(['musik true', 'musik true'], $this->changes);
    }

    public function test_without_syncthing_the_pause_is_lifted_as_soon_as_it_is_back(): void
    {
        $this->open('Lied.logicx');
        $this->running = false;
        $this->open();
        $this->assertSame(['musik true'], $this->changes);

        $this->running = true;
        $this->open();
        $this->assertSame(['musik true', 'musik false'], $this->changes);
    }

    public function test_a_refused_pause_is_not_remembered_as_ours(): void
    {
        $this->refuses = true;
        $this->open('Lied.logicx');

        $this->refuses = false;
        $this->folders['musik']['paused'] = true;
        $this->open();

        $this->assertSame([], $this->changes);
    }

    public function test_a_guard_waits_for_the_app_itself(): void
    {
        $this->open('Lied.logicx');
        $this->open('Lied.logicx');

        $this->assertSame([['4711', self::PROGRAM, $this->base.'/storage/app/syncthing-angehalten']], array_map(fn (array $command): array => array_slice($command, -3), $this->guards));
        $this->assertFileExists($this->guards[0][4]);

        $this->appPid = 5000;
        $this->open('Lied.logicx');
        $this->open('Lied.logicx');
        $this->assertSame(['4711', '5000'], array_column($this->guards, 5), 'Nach einem Neustart wacht jemand über das neue Programm.');
        $this->assertSame(['musik true'], $this->changes);
    }

    public function test_nothing_rests_when_only_the_scheduler_survived_a_crash(): void
    {
        $this->appRuns = false;

        $this->open('Lied.logicx');

        $this->assertSame([], $this->changes);
    }

    public function test_the_folder_rests_before_logic_opens_the_project(): void
    {
        $song = Project::create(['uid' => 'lied-id', 'rel_path' => 'Lied.logicx', 'name' => 'Lied', 'folder' => '/']);
        $this->actingAs(User::factory()->create(['name' => 'Timo']));
        Shell::shouldReceive('openFile')->once()->andReturnUsing(function (): string {
            $this->assertSame(['musik true'], $this->changes);

            return '';
        });

        Livewire::test(ListProjects::class)->callAction(TestAction::make('open_in_logic')->table($song));

        // Logic braucht einen Moment, bis das Projekt als offen erkennbar ist.
        $this->artisan('schedule:test', ['--name' => 'livestatus']);
        $this->assertSame(['musik true'], $this->changes);
    }

    public function test_the_menu_shows_it_and_can_switch_it_off(): void
    {
        $this->open('Lied.logicx');
        app(StatusMenu::class)->refresh();
        $this->assertContains('Syncthing pausiert, solange das Projekt offen ist', array_column($this->menu(), 'label'));
        $this->assertTrue(collect($this->menu())->firstWhere('id', 'abgleich')['checked']);

        event(new MenuItemClicked(['id' => 'abgleich', 'checked' => false]));
        $this->assertSame(['musik true', 'musik false'], $this->changes);
        $this->assertContains('Syncthing läuft', array_column($this->menu(), 'label'));
        $this->assertFalse(collect($this->menu())->firstWhere('id', 'abgleich')['checked']);

        $this->open('Lied.logicx');
        $this->assertCount(2, $this->changes);

        app(LocalSetup::class)->save('Timo', $this->base.'/Musik');
        $this->assertFalse(app(LocalSetup::class)->pausesSync(), 'Das Ändern der Einrichtung lässt die Wahl stehen.');
    }

    public function test_the_guard_script_continues_once_the_app_is_gone(): void
    {
        $list = $this->base.'/liste';
        $log = $this->base.'/protokoll';
        $program = $this->base.'/syncthing';
        File::put($program, "#!/bin/sh\necho \"\$*\" >> '{$log}'\n");
        chmod($program, 0755);
        File::put($list, "musik\nzwei wörter\n");

        $app = proc_open(['/bin/sleep', '1'], [], $pipes);
        $guard = proc_open(['/bin/sh', resource_path('sync-fortsetzen.sh'), (string) proc_get_status($app)['pid'], $program, $list], [], $pipes);
        usleep(300_000);
        $this->assertFileDoesNotExist($log);

        proc_close($app);
        $this->assertSame(0, proc_close($guard));
        $this->assertSame("cli config folders musik paused set false\ncli config folders zwei wörter paused set false\n", File::get($log));
        $this->assertFileDoesNotExist($list);
    }

    public function test_the_guard_script_keeps_the_list_when_syncthing_does_not_answer(): void
    {
        $list = $this->base.'/liste';
        File::put($list, "musik\n");

        $guard = proc_open(['/bin/sh', resource_path('sync-fortsetzen.sh'), '999999', '/usr/bin/false', $list], [], $pipes);

        $this->assertSame(1, proc_close($guard));
        $this->assertFileExists($list);
    }

    private function open(string ...$paths): void
    {
        $this->pause()->apply(array_values($paths));
    }

    private function pause(): SyncPause
    {
        return app(SyncPause::class);
    }

    /**
     * Verhält sich wie ps und das Programm von Syncthing.
     *
     * @param  list<string>  $command
     */
    private function answer(array $command): mixed
    {
        if ($command[0] === '/bin/ps') {
            return Process::result(match (end($command)) {
                'comm=' => "/sbin/launchd\n".($this->running ? self::PROGRAM."\n" : ''),
                'pid=,ppid=,comm=' => "    1     0 /sbin/launchd\n {$this->appPid}     1 /Applications/Tonregal.app/Contents/MacOS/Tonregal\n 4712  {$this->appPid} /bin/sh\n ".getmypid().($this->appRuns ? '  4712' : '     1')." /Applications/Tonregal.app/Contents/Resources/php\n",
                default => '',
            });
        }

        if ($command[0] === '/bin/sh') {
            $this->guards[] = $command;

            return Process::result();
        }

        if ($command[0] !== self::PROGRAM) {
            return Process::result();
        }

        [$folder, $field, $verb, $value] = [...array_slice($command, 4), null, null, null];

        if ($folder === 'list') {
            return Process::result(implode("\n", array_keys($this->folders))."\n");
        }

        if ($verb === 'set') {
            if ($this->refuses) {
                return Process::result(exitCode: 1);
            }

            $this->folders[$folder]['paused'] = $value === 'true';
            $this->changes[] = $folder.' '.$value;

            return Process::result();
        }

        return Process::result(($field === 'path' ? $this->folders[$folder]['path'] : var_export($this->folders[$folder]['paused'], true))."\n");
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function menu(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), 'menu-bar/context-menu'))->last()[0]['contextMenu'];
    }
}
