<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\SetUp;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use App\Support\LocalSetup;
use App\Support\ProjectFile;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Native\Desktop\Dialog;
use Native\Desktop\Facades\Shell;
use Tests\TestCase;

class StandaloneTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $root;

    private bool $autostart = false;

    private bool $macosRefuses = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/tonregal-test-'.bin2hex(random_bytes(4));
        $this->root = $this->base.'/Musik';
        File::ensureDirectoryExists($this->root.'/Lied.logicx/Alternatives/000');
        File::ensureDirectoryExists($this->root.'/Lied.logicx/Resources');
        File::put($this->root.'/Lied.logicx/Alternatives/000/ProjectData', str_repeat('x', 900));
        // Nur was NativePHP beim ersten Start anlegt; storage/app gehört nicht dazu.
        File::ensureDirectoryExists($this->base.'/storage/framework/views');
        $this->app->useStoragePath($this->base.'/storage');

        Storage::fake('public');
        config(['nativephp-internal.running' => true, 'app.env' => 'production']);

        Http::fake(function (Request $request) {
            if (! str_ends_with($request->url(), 'app/open-at-login')) {
                return Http::response();
            }

            if ($request->method() === 'POST' && ! $this->macosRefuses) {
                $this->autostart = $request['open'];
            }

            return Http::response(['open' => $this->autostart]);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_the_first_start_asks_for_name_and_folder(): void
    {
        $this->get('/admin/projects')->assertRedirect('/admin/einrichten');
        $this->get('/admin/einrichten')->assertOk()->assertSee('Wo liegt deine Musik?');
    }

    public function test_both_are_required(): void
    {
        Livewire::test(SetUp::class)->call('save')->assertHasErrors(['name', 'root']);
        Livewire::test(SetUp::class)->set('name', 'Timo')->set('root', '/gibt/es/nicht')->call('save')->assertHasErrors('root');

        $this->assertFalse(app(LocalSetup::class)->complete());
    }

    public function test_the_folder_comes_from_the_dialog_and_cancelling_keeps_it(): void
    {
        $this->mock(Dialog::class, function ($mock): void {
            $mock->shouldReceive('title', 'button', 'properties')->andReturnSelf();
            $mock->shouldReceive('open')->andReturn($this->root, null);
        });

        Livewire::test(SetUp::class)
            ->call('chooseFolder')->assertSet('root', $this->root)
            ->call('chooseFolder')->assertSet('root', $this->root);
    }

    public function test_after_setup_the_projects_are_there_and_nobody_signs_in(): void
    {
        $this->finishSetUp();

        $this->assertSame('Lied', Project::sole()->name);
        $this->get('/admin/projects')->assertOk()->assertSee('Lied')->assertDontSee('Mac-App');
        $this->assertSame('Timo', auth()->user()->name);
    }

    public function test_decisions_carry_the_chosen_name(): void
    {
        $this->finishSetUp();
        $this->get('/admin/projects')->assertOk();

        Project::sole()->update(['status' => 'aktuell']);

        $data = app(ProjectFile::class)->read($this->root.'/Lied.logicx');
        $this->assertSame('Timo', $data['history'][0]['by']);
    }

    public function test_a_new_name_does_not_rewrite_the_old_one(): void
    {
        $this->finishSetUp();
        $this->get('/admin/projects');
        app(LocalSetup::class)->save('Timo L.', $this->root);
        $this->get('/admin/projects')->assertOk();

        $this->assertSame('Timo L.', auth()->user()->name);
        $this->assertSame(2, User::count());
    }

    public function test_it_opens_the_project_directly(): void
    {
        $shell = Shell::fake();
        $this->finishSetUp();
        $project = Project::sole();

        $this->get('/admin/projects');
        $open = TestAction::make('open_in_logic')->table($project);
        Livewire::test(ListProjects::class)->callAction($open)->assertNotNotified();
        $this->assertSame([$this->root.'/Lied.logicx'], $shell->openFileCalls);

        File::moveDirectory($this->root.'/Lied.logicx', $this->root.'/Weg.logicx');
        Livewire::test(ListProjects::class)->callAction($open)->assertNotified('Logic konnte das Projekt nicht öffnen');
        $this->assertCount(1, $shell->openFileCalls);
    }

    public function test_it_shows_the_project_in_the_finder(): void
    {
        $shell = Shell::fake();
        $this->finishSetUp();
        $project = Project::sole();
        $this->get('/admin/projects');

        $fromCard = TestAction::make('show_in_finder')->table($project);
        Livewire::test(ListProjects::class)->callAction($fromCard)->assertNotNotified();
        Livewire::test(ListProjects::class)
            ->mountAction(TestAction::make('details')->table($project))
            ->callAction(TestAction::make('showInFinder')->schemaComponent())
            ->assertNotNotified();
        $this->assertSame(array_fill(0, 2, $this->root.'/Lied.logicx'), $shell->showInFolderCalls);
        $this->assertSame([], $shell->openFileCalls);

        File::moveDirectory($this->root.'/Lied.logicx', $this->root.'/Weg.logicx');
        Livewire::test(ListProjects::class)->callAction($fromCard)->assertNotified('Das Projekt liegt nicht mehr dort');
        $this->assertCount(2, $shell->showInFolderCalls);

        config(['nativephp-internal.running' => false]);
        $this->actingAs(User::sole());
        Livewire::test(ListProjects::class)->assertActionHidden($fromCard);
    }

    public function test_the_settings_explain_what_is_used_in_the_folder(): void
    {
        $page = Livewire::test(SetUp::class)->assertDontSee('entsteht beim ersten Bounce');
        $page->set('root', $this->root)->assertSee('entsteht beim ersten Bounce')->assertDontSee('Eine Ebene höher');

        File::ensureDirectoryExists($this->root.'/Bounces');
        File::put($this->root.'/Bounces/Lied.m4a', 'x');
        File::put($this->root.'/Bounces/Lied 2.WAV', 'x');
        File::put($this->root.'/Bounces/Notizen.txt', 'x');
        $page->set('root', $this->root)->assertSee('2 Dateien');
    }

    public function test_a_bounce_folder_next_to_the_chosen_one_is_pointed_out(): void
    {
        File::ensureDirectoryExists($this->base.'/Bounces');

        $page = Livewire::test(SetUp::class)->set('root', $this->root)->assertSee('Eine Ebene höher');
        $page->call('useParentFolder')->assertSet('root', $this->base)->assertDontSee('Eine Ebene höher')->assertSee('noch leer');

        // Ohne diesen Anlass wandert die Auswahl nicht weiter nach oben.
        $page->call('useParentFolder')->assertSet('root', $this->base);
    }

    public function test_missing_projects_can_be_taken_off_the_list_and_come_back(): void
    {
        $this->finishSetUp();
        $this->get('/admin/projects');
        $project = Project::sole();
        $project->update(['status' => 'aktuell', 'shot' => 'shots/a.jpg', 'shot_small' => 'thumbs/a.jpg']);
        $project->comment('Bleibt erhalten', auth()->user());
        Storage::disk('public')->put('shots/a.jpg', 'x');
        Storage::disk('public')->put('thumbs/a.jpg', 'x');
        $forget = TestAction::make('forget')->table($project);
        Livewire::test(ListProjects::class)->assertActionHidden($forget)->assertActionHidden(TestAction::make('forget_all')->table());

        File::moveDirectory($this->root.'/Lied.logicx', $this->base.'/Lied.logicx');
        $this->artisan('archive:scan');
        $this->assertTrue($project->refresh()->isMissing());

        Livewire::test(ListProjects::class)->set('activeTab', 'verschwunden')
            ->callAction($forget)
            ->assertSet('activeTab', 'offen')
            ->assertDontSee('Verschwunden');
        $this->assertSame(0, Project::count());
        $this->assertSame(0, Activity::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertDirectoryExists($this->base.'/Lied.logicx');

        File::moveDirectory($this->base.'/Lied.logicx', $this->root.'/Lied.logicx');
        $this->artisan('archive:scan');
        $this->assertSame('aktuell', Project::sole()->status);
        $this->assertSame('Bleibt erhalten', Project::sole()->comments()->sole()->body);
    }

    public function test_taking_all_off_the_list_spares_what_is_there(): void
    {
        $this->finishSetUp();
        $this->get('/admin/projects');
        foreach (['Eins', 'Zwei'] as $name) {
            Project::create(['name' => $name, 'rel_path' => $name.'.logicx', 'folder' => '/', 'missing_since' => now()]);
        }

        Livewire::test(ListProjects::class)->set('activeTab', 'verschwunden')
            ->callAction(TestAction::make('forget_all')->table())
            ->assertNotified('2 Projekte aus der Liste genommen');

        $this->assertSame(['Lied'], Project::pluck('name')->all());
    }

    public function test_the_shared_folder_must_exist_outside_the_archive(): void
    {
        File::ensureDirectoryExists($this->base.'/Live');
        File::ensureDirectoryExists($this->root.'/Live');
        $page = fn (string $live) => Livewire::test(SetUp::class)->set('name', 'Timo')->set('root', $this->root)->set('live', $live)->call('save');

        $page('/gibt/es/nicht')->assertHasErrors('live');
        $page($this->root.'/Live')->assertHasErrors('live');
        $page($this->root)->assertHasErrors('live');
        $page($this->base.'/Live')->assertHasNoErrors();
        $this->assertSame($this->base.'/Live', app(LocalSetup::class)->live());

        $machine = app(LocalSetup::class)->machine();
        Livewire::test(SetUp::class)->assertSet('live', $this->base.'/Live')->call('forgetLiveFolder')->call('save')->assertHasNoErrors();
        $this->assertNull(app(LocalSetup::class)->live());
        $this->assertSame($machine, app(LocalSetup::class)->machine());
    }

    public function test_the_first_start_offers_to_start_at_login(): void
    {
        Livewire::test(SetUp::class)
            ->assertSee('Beim Anmelden starten')->assertSee('Loslegen')->assertSet('autostart', false)
            ->set('name', 'Timo')->set('root', $this->root)->set('autostart', true)->call('save')
            ->assertHasNoErrors()->assertNotNotified();

        $this->assertTrue($this->autostart);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'menu-bar/context-menu')
            && collect($request['contextMenu'])->firstWhere('id', 'autostart')['checked'] === true);
    }

    public function test_the_settings_show_and_change_starting_at_login(): void
    {
        $this->autostart = true;
        $this->finishSetUp();
        $this->assertTrue($this->autostart);

        $this->get('/admin/projects')->assertSee('Einstellungen');
        Livewire::test(SetUp::class)
            ->assertSee('Einstellungen')->assertSee('Speichern')->assertDontSee('Loslegen')->assertSet('autostart', true)
            ->set('autostart', false)->call('save')->assertNotNotified();

        $this->assertFalse($this->autostart);
    }

    public function test_saving_leaves_the_login_item_alone_when_nothing_changed(): void
    {
        $this->finishSetUp();

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), 'app/open-at-login'));
    }

    public function test_it_says_so_when_macos_refuses_to_start_it_at_login(): void
    {
        $this->macosRefuses = true;

        Livewire::test(SetUp::class)->set('name', 'Timo')->set('root', $this->root)->set('autostart', true)->call('save')
            ->assertNotified('Tonregal startet noch nicht beim Anmelden');

        $this->assertTrue(app(LocalSetup::class)->complete());
    }

    public function test_previews_are_served_from_the_user_folder(): void
    {
        $this->finishSetUp();
        Storage::disk('public')->put('thumbs/1.jpg', 'bild');
        $this->get('/admin/projects');

        $this->assertSame(route('preview', 'thumbs/1.jpg'), Project::previewUrl('thumbs/1.jpg'));
        $this->get('/vorschau/thumbs/1.jpg')->assertOk();
        $this->get('/vorschau/thumbs/2.jpg')->assertNotFound();
        $this->get('/vorschau/../einrichtung.json')->assertNotFound();
    }

    public function test_the_shared_server_stays_as_it_was(): void
    {
        config(['nativephp-internal.running' => false]);
        $this->finishSetUpFile();
        $project = Project::create(['rel_path' => 'Lied.logicx', 'name' => 'Lied', 'folder' => '/']);

        $this->get('/admin/projects')->assertRedirect('/admin/login');
        $this->assertGuest();
        $this->assertStringStartsWith('logicarchive://', $project->openUrl());
        $this->actingAs(User::factory()->create());
        Livewire::test(ListProjects::class)
            ->set('activeTab', 'alle')
            ->assertActionHasUrl(TestAction::make('open_in_logic')->table($project), $project->openUrl());
        $this->get('/admin/einrichten')->assertNotFound();
    }

    private function finishSetUp(): void
    {
        Livewire::test(SetUp::class)->set('name', 'Timo')->set('root', $this->root)->call('save')->assertHasNoErrors();
    }

    private function finishSetUpFile(): void
    {
        File::ensureDirectoryExists($this->base.'/storage/app');
        File::put($this->base.'/storage/app/einrichtung.json', json_encode(['name' => 'Timo', 'root' => $this->root]));
    }
}
