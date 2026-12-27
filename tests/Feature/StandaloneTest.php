<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\SetUp;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Project;
use App\Models\User;
use App\Support\LocalSetup;
use App\Support\ProjectFile;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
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
