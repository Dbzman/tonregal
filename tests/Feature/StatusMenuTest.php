<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Support\OpenInLogic;
use App\Support\StatusMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Native\Desktop\Events\Menu\MenuItemClicked;
use Native\Desktop\Events\Windows\WindowClosed;
use Tests\TestCase;

class StatusMenuTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $processes = '';

    private string $openFiles = '';

    private string $lastOpened = '';

    private bool $autostart = false;

    private bool $syncthing = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/tonregal-menue-'.bin2hex(random_bytes(4));
        config([
            'nativephp-internal.running' => true,
            'nativephp-internal.secret' => 'erster-start',
            'archive.root' => $this->root,
        ]);

        foreach (['Lied', 'Größe [alt]'] as $name) {
            File::ensureDirectoryExists($this->root.'/'.$name.'.logicx/Alternatives/000');
            Project::create(['rel_path' => $name.'.logicx', 'name' => $name, 'folder' => '/']);
        }

        Process::fake([
            '*ps*' => fn () => Process::result($this->processes),
            '*lsof*' => fn () => Process::result($this->openFiles),
            '*xattr*' => fn () => Process::result($this->lastOpened),
        ]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), ':8384')) {
                return $this->syncthing ? Http::response(['status' => 'OK']) : Http::failedConnection();
            }

            if (str_ends_with($request->url(), 'app/open-at-login')) {
                return Http::response(['open' => $this->autostart]);
            }

            return Http::response();
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_without_logic_nothing_is_open(): void
    {
        $this->autosave('Lied');

        $this->assertSame([], app(OpenInLogic::class)->projects());
    }

    public function test_open_audio_files_give_a_project_away(): void
    {
        $this->startLogic();
        $this->openFiles = "p42\nn{$this->root}/Größe [alt].logicx/Media/a.wav\nn{$this->root}/Größe [alt].logicx/Media/b.wav\nn/woanders/Fremd.logicx/a.wav\n";

        $this->assertSame(['Größe [alt].logicx'], app(OpenInLogic::class)->projects());
    }

    public function test_an_autosave_gives_a_project_without_audio_away(): void
    {
        $this->startLogic();
        $this->autosave('Größe [alt]');

        $this->assertSame(['Größe [alt].logicx'], app(OpenInLogic::class)->projects());
    }

    public function test_leftovers_from_a_crash_do_not_count(): void
    {
        $this->startLogic();
        $this->autosave('Lied', time() - 7200);

        $this->assertSame([], app(OpenInLogic::class)->projects());
    }

    public function test_a_project_reopened_after_a_crash_counts(): void
    {
        $this->startLogic();
        $this->autosave('Lied', now()->subDay()->getTimestamp());

        $this->lastOpened = $this->openedAt(now()->subMinute()->getTimestamp());
        $this->assertSame(['Lied.logicx'], app(OpenInLogic::class)->projects());
    }

    public function test_a_leftover_from_a_crash_opened_before_logic_started_does_not_count(): void
    {
        $this->startLogic();
        $this->autosave('Lied', now()->subDay()->getTimestamp());

        $this->lastOpened = $this->openedAt(now()->subDay()->getTimestamp());
        $this->assertSame([], app(OpenInLogic::class)->projects());
    }

    public function test_a_saved_project_stays_open_until_logic_ends_or_another_appears(): void
    {
        $this->startLogic();
        $this->autosave('Lied');
        $this->assertSame(['Lied.logicx'], app(OpenInLogic::class)->projects());

        File::deleteDirectory($this->root.'/Lied.logicx/Alternatives/000/Autosave');
        $this->assertSame(['Lied.logicx'], app(OpenInLogic::class)->projects());

        $this->autosave('Größe [alt]');
        $this->assertSame(['Größe [alt].logicx'], app(OpenInLogic::class)->projects());

        File::deleteDirectory($this->root.'/Größe [alt].logicx/Alternatives/000/Autosave');
        $this->startLogic(pid: 43);
        $this->assertSame([], app(OpenInLogic::class)->projects());
    }

    public function test_opening_the_running_app_again_does_not_add_a_second_icon(): void
    {
        $this->boot();
        $this->boot();

        $this->assertCount(1, $this->sent('menu-bar/create'));
        $this->assertCount(2, $this->sent('window/open'));

        config(['nativephp-internal.secret' => 'zweiter-start']);
        $this->boot();
        $this->assertCount(2, $this->sent('menu-bar/create'));
    }

    public function test_the_window_has_no_title_bar(): void
    {
        $this->boot();

        $this->assertSame('hidden', $this->sent('window/open')[0]['titleBarStyle']);
        $this->get('/admin/einrichten')->assertSee('ac-native', false);

        config(['nativephp-internal.running' => false]);
        $this->get('/admin/login')->assertOk()->assertDontSee('ac-native', false);
    }

    public function test_the_menu_only_changes_when_something_changed(): void
    {
        $this->boot();
        $menu = app(StatusMenu::class);

        $menu->refresh();
        $this->assertCount(0, $this->sent('menu-bar/context-menu'));

        $this->startLogic();
        $this->autosave('Lied');
        $menu->refresh();
        $menu->refresh();

        $this->assertCount(1, $this->sent('menu-bar/context-menu'));
        $this->assertContains('   Lied', $this->labels());
    }

    public function test_syncthing_only_shows_up_where_it_exists(): void
    {
        $this->boot();
        $this->assertStringNotContainsString('Syncthing', implode(' ', array_column($this->sent('menu-bar/create')[0]['contextMenu'], 'label')));

        $this->syncthing = true;
        app(StatusMenu::class)->refresh();
        $this->assertContains('Syncthing läuft', $this->labels());

        $this->syncthing = false;
        app(StatusMenu::class)->refresh();
        $this->assertContains('Syncthing läuft nicht', $this->labels());
    }

    public function test_closing_the_window_leaves_only_the_menu_bar_and_the_menu_brings_it_back(): void
    {
        event(new WindowClosed('anderes'));
        $this->assertCount(0, $this->sent('dock/hide'));

        event(new WindowClosed('main'));
        $this->assertCount(1, $this->sent('dock/hide'));
        $this->assertCount(0, $this->sent('app/quit'));

        event(new MenuItemClicked(['id' => 'oeffnen']));
        $this->assertCount(1, $this->sent('dock/show'));
        $this->assertCount(1, $this->sent('window/open'));
    }

    public function test_autostart_shows_what_macos_really_did(): void
    {
        event(new MenuItemClicked(['id' => 'autostart', 'checked' => true]));

        $this->assertTrue($this->sent('app/open-at-login', 'POST')[0]['open']);
        $box = collect($this->sent('menu-bar/context-menu')[0]['contextMenu'])->firstWhere('id', 'autostart');
        $this->assertFalse($box['checked']);
    }

    /**
     * Wie xattr es ausgibt, in Zeilen zu sechzehn Byte.
     */
    private function openedAt(int $timestamp): string
    {
        return strtoupper(implode(' ', str_split(bin2hex(pack('PP', $timestamp, 5)), 2)))."\n";
    }

    private function boot(): void
    {
        app(config('nativephp.provider'))->boot();
    }

    private function startLogic(int $pid = 42): void
    {
        $since = now('UTC')->subHour()->format('D M j H:i:s Y');
        $this->processes = "    1 {$since}     /sbin/launchd\n   {$pid} {$since}     /Applications/Logic Pro.app/Contents/MacOS/Logic Pro\n";
    }

    private function autosave(string $name, ?int $at = null): void
    {
        $folder = $this->root.'/'.$name.'.logicx/Alternatives/000/Autosave';
        File::ensureDirectoryExists($folder);
        // Leer wie in Logic, solange nichts geändert wurde.
        touch($folder, $at ?? time());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sent(string $endpoint, string $method = 'POST'): array
    {
        return Http::recorded(fn (Request $request): bool => $request->method() === $method && str_ends_with($request->url(), $endpoint))
            ->map(fn (array $pair): array => $pair[0]->data())
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function labels(): array
    {
        return array_column(collect($this->sent('menu-bar/context-menu'))->last()['contextMenu'], 'label');
    }
}
