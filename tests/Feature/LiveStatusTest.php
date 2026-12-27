<?php

namespace Tests\Feature;

use App\Filament\Pages\Cleanup;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Project;
use App\Models\User;
use App\Support\LiveStatus;
use App\Support\LocalSetup;
use App\Support\StatusMenu;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Native\Desktop\Facades\Shell;
use Tests\TestCase;

class LiveStatusTest extends TestCase
{
    use RefreshDatabase;

    private const FRIEND = 'aaaaaaaaaaaa';

    private string $base;

    private Project $song;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/tonregal-live-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->base.'/Musik/Lied.logicx');
        File::ensureDirectoryExists($this->base.'/Live');
        File::ensureDirectoryExists($this->base.'/storage/framework/views');
        $this->app->useStoragePath($this->base.'/storage');
        config(['nativephp-internal.running' => true]);
        app(LocalSetup::class)->save('Timo', $this->base.'/Musik', $this->base.'/Live');

        Http::preventStrayRequests();
        Http::fake(fn () => Http::response());
        Process::fake();

        $this->song = Project::create(['uid' => 'lied-id', 'rel_path' => 'Lied.logicx', 'name' => 'Lied', 'folder' => '/']);
        $this->actingAs(User::factory()->create(['name' => 'Timo']));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_an_open_project_is_shared_and_disappears_after_closing(): void
    {
        $this->live()->publish(['Lied.logicx']);
        $this->assertSame([['lied-id', 'Lied.logicx']], array_map(fn (array $e): array => [$e['id'], $e['path']], $this->mine()['open']));
        $this->assertSame(['Hier offen seit '.now()->timezone(config('app.display_timezone'))->format('H:i').'.'], $this->song->occupancy());

        $this->live()->publish([]);
        $this->assertSame([], $this->mine()['open']);
        $this->assertSame([], $this->song->occupancy());
    }

    public function test_nothing_is_written_without_a_reason(): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->live()->publish(['Lied.logicx']);
        $first = $this->mine();

        $this->travel(5)->minutes();
        $this->live()->publish(['Lied.logicx']);
        $this->assertSame($first, $this->mine());

        $this->travel(6)->minutes();
        $this->live()->publish(['Lied.logicx']);
        $this->assertNotSame($first['at'], $this->mine()['at']);
        $this->assertSame($first['open'], $this->mine()['open'], 'Der Beginn bleibt stehen.');

        $this->live()->publish([]);
        $idle = $this->mine();
        $this->travel(5)->hours();
        $this->live()->publish([]);
        $this->assertSame($idle, $this->mine());
    }

    public function test_the_friend_shows_up_on_the_card_and_in_its_own_tab(): void
    {
        $this->friend(open: ['lied-id' => 'Anderswo/Lied.logicx']);

        Livewire::test(ListProjects::class)
            ->assertSee('Gerade geöffnet')
            ->set('activeTab', 'arbeit')
            ->assertCanSeeTableRecords([$this->song])
            ->assertSee('offen bei Kumpel');
    }

    public function test_opening_asks_first_when_the_friend_has_it_open(): void
    {
        $shell = Shell::fake();
        $this->friend(open: ['lied-id' => 'Lied.logicx']);
        $open = TestAction::make('open_in_logic')->table($this->song);

        $page = Livewire::test(ListProjects::class)->mountAction($open)->assertMountedActionModalSee('Offen bei Kumpel');
        $this->assertSame([], $shell->openFileCalls);

        $page->callMountedAction();
        $this->assertCount(1, $shell->openFileCalls);
    }

    public function test_a_free_project_opens_at_once_and_is_shared_before_logic_is_up(): void
    {
        $shell = Shell::fake();

        Livewire::test(ListProjects::class)->mountAction(TestAction::make('open_in_logic')->table($this->song));
        $this->assertCount(1, $shell->openFileCalls);
        $this->assertCount(1, $this->mine()['open']);

        $this->live()->publish([]);
        $this->assertCount(1, $this->mine()['open'], 'Logic lädt noch.');

        $this->travel(3)->minutes();
        $this->live()->publish([]);
        $this->assertCount(0, $this->mine()['open']);
    }

    public function test_cleaning_up_asks_as_well(): void
    {
        $shell = Shell::fake();
        $this->friend(open: ['lied-id' => 'Lied.logicx']);

        Livewire::test(Cleanup::class)->mountAction('open')->assertMountedActionModalSee('Offen bei Kumpel')->callMountedAction();

        $this->assertCount(1, $shell->openFileCalls);
    }

    public function test_a_silent_machine_is_only_the_last_known_state(): void
    {
        $this->friend(open: ['lied-id' => 'Lied.logicx'], at: now()->subMinutes(40));
        $this->assertStringContainsString('meldet sich nicht mehr', $this->song->occupancy()[0]);

        $this->friend(open: ['lied-id' => 'Lied.logicx'], at: now()->subHours(20));
        $this->assertSame([], $this->song->occupancy());
    }

    public function test_reservations_are_shared_at_once(): void
    {
        $this->song->update(['working_user_id' => auth()->id(), 'working_since' => now(), 'working_source' => 'manual']);
        $this->assertCount(1, $this->mine()['reserved']);

        $this->song->update(['working_user_id' => null, 'working_since' => null, 'working_source' => null]);
        $this->assertCount(0, $this->mine()['reserved']);
    }

    public function test_the_same_project_on_two_machines_is_announced_once(): void
    {
        $this->friend(open: ['lied-id' => 'Lied.logicx']);
        $this->live()->publish(['Lied.logicx']);

        $this->live()->warnAboutCollisions();
        $this->live()->warnAboutCollisions();

        $sent = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), 'notification'));
        $this->assertCount(1, $sent);
        $this->assertSame('Lied ist auch bei Kumpel offen', $sent->first()[0]['title']);
        $this->assertCount(2, $this->song->occupancy());

        app(StatusMenu::class)->refresh();
        app(StatusMenu::class)->refresh();
        $this->assertSame([' Auch bei Kumpel offen'], $this->labels());

        $this->friend(open: []);
        app(StatusMenu::class)->refresh();
        $this->assertSame([' Auch bei Kumpel offen', ''], $this->labels());
    }

    public function test_foreign_and_broken_files_are_ignored(): void
    {
        File::put($this->base.'/Live/rechner-bbbbbbbbbbbb.json', '{"name": "abgeschn');
        File::put($this->base.'/Live/rechner-cccccccccccc.json', json_encode(['name' => 'X', 'at' => 'Quatsch', 'open' => 'nein']));
        File::put($this->base.'/Live/rechner-dddddddddddd.json', json_encode(['name' => 'X', 'at' => now()->toIso8601String(), 'open' => ['nein', ['path' => 3]]]));
        $this->friend(open: ['lied-id' => 'Lied.logicx'], file: 'rechner-aaaaaaaaaaaa.sync-conflict-20261227-170725-W7TNB4Q.json');

        $this->assertSame([], $this->song->occupancy());
        $this->assertSame([], $this->live()->occupiedIds());
    }

    public function test_a_missing_shared_folder_is_not_recreated(): void
    {
        File::deleteDirectory($this->base.'/Live');

        $this->live()->publish(['Lied.logicx']);

        $this->assertDirectoryDoesNotExist($this->base.'/Live');
        $this->assertTrue($this->live()->folderIsMissing());
        Livewire::test(ListProjects::class)->assertOk();
    }

    public function test_without_a_shared_folder_the_own_state_stays_here(): void
    {
        app(LocalSetup::class)->save('Timo', $this->base.'/Musik');

        $this->live()->publish(['Lied.logicx']);

        $this->assertCount(1, $this->song->occupancy());
        $this->assertSame([], File::files($this->base.'/Live'));
    }

    /**
     * Wie in einem neuen Aufruf, ohne schon Gelesenes.
     */
    private function live(): LiveStatus
    {
        $this->app->forgetScopedInstances();

        return app(LiveStatus::class);
    }

    /**
     * Was nacheinander neben dem Symbol in der Menüleiste stand.
     *
     * @return list<string>
     */
    private function labels(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), 'menu-bar/label'))
            ->map(fn (array $pair): string => $pair[0]['label'])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function mine(): array
    {
        return json_decode(File::get($this->base.'/Live/rechner-'.app(LocalSetup::class)->machine().'.json'), true);
    }

    /**
     * @param  array<string, string>  $open
     */
    private function friend(array $open, ?\DateTimeInterface $at = null, ?string $file = null): void
    {
        $at ??= now();

        File::put($this->base.'/Live/'.($file ?? 'rechner-'.self::FRIEND.'.json'), json_encode([
            'at' => $at->format(DATE_ATOM),
            'name' => 'Kumpel',
            'open' => array_map(fn (string $id, string $path): array => ['id' => $id, 'path' => $path, 'since' => $at->format(DATE_ATOM)], array_keys($open), $open),
            'reserved' => [],
        ]));
        $this->app->forgetScopedInstances();
    }
}
