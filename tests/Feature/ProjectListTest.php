<?php

namespace Tests\Feature;

use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Widgets\ArchiveStatus;
use App\Models\Device;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectListTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_login_page_shows_name_and_logo(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('Tonregal')
            ->assertSee('logo.svg')
            ->assertDontSee('Logic-Archiv');
    }

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Timo']);
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function project(string $name, array $attributes = []): Project
    {
        return Project::create([
            'rel_path' => "Projekte/2024/{$name}.logicx",
            'name' => $name,
            'folder' => 'Projekte',
            'category' => 'skizze',
            ...$attributes,
        ]);
    }

    public function test_it_starts_with_the_current_projects(): void
    {
        $current = $this->project('Aktuelles', ['status' => 'aktuell']);
        $open = $this->project('Offenes');

        Livewire::test(ListProjects::class)
            ->assertCanSeeTableRecords([$current])
            ->assertCanNotSeeTableRecords([$open]);
    }

    public function test_an_empty_list_shows_what_arrives_later(): void
    {
        $list = Livewire::test(ListProjects::class)->assertDontSee('Vom Kumpel');
        Project::create(['name' => 'Vom Kumpel', 'rel_path' => 'Vom Kumpel.logicx', 'folder' => '/']);

        $list->dispatch('projects-check')->assertSee('Vom Kumpel');
    }

    public function test_each_state_has_its_tab(): void
    {
        $current = $this->project('Aktuelles', ['status' => 'aktuell']);
        $open = $this->project('Offenes');
        $material = $this->project('Material', ['status' => 'material']);
        $gone = $this->project('Weg', ['missing_since' => now()]);

        Livewire::test(ListProjects::class)
            ->set('activeTab', 'offen')
            ->assertCanSeeTableRecords([$open])
            ->assertCanNotSeeTableRecords([$current, $material, $gone])
            ->set('activeTab', 'material')
            ->assertCanSeeTableRecords([$material])
            ->assertCanNotSeeTableRecords([$current, $open])
            ->set('activeTab', 'verschwunden')
            ->assertCanSeeTableRecords([$gone])
            ->assertCanNotSeeTableRecords([$current])
            ->set('activeTab', 'alle')
            ->assertCanSeeTableRecords([$current, $open, $material, $gone]);
    }

    public function test_the_logic_link_carries_the_encoded_path(): void
    {
        $project = $this->project('Gitarre & Bass', ['status' => 'aktuell']);

        $this->assertSame(
            'logicarchive://open?path=Projekte%2F2024%2FGitarre%20%26%20Bass.logicx',
            $project->openUrl(),
        );

        Livewire::test(ListProjects::class)
            ->assertActionVisible(TestAction::make('open_in_logic')->table($project))
            ->assertActionHasUrl(TestAction::make('open_in_logic')->table($project), $project->openUrl());
    }

    public function test_a_missing_project_cannot_be_opened(): void
    {
        $gone = $this->project('Weg', ['missing_since' => now()]);

        Livewire::test(ListProjects::class)
            ->set('activeTab', 'verschwunden')
            ->assertActionHidden(TestAction::make('open_in_logic')->table($gone));
    }

    public function test_the_overview_offers_no_way_to_change_the_state(): void
    {
        $this->project('Aktuelles', ['status' => 'aktuell']);

        $page = Livewire::test(ListProjects::class)
            ->assertSee('Status: aktuell')
            ->assertDontSeeHtml('setStatus');

        $this->assertSame([], $page->instance()->getTable()->getFlatBulkActions());
        $this->assertFalse(method_exists(ListProjects::class, 'setStatus'));
    }

    public function test_the_details_survive_a_state_that_leaves_the_tab(): void
    {
        $project = $this->project('Aktuelles', ['status' => 'aktuell']);

        $page = Livewire::test(ListProjects::class)
            ->mountAction(TestAction::make('details')->table($project))
            ->set('mountedActions.0.data.status', 'bounce')
            ->assertDispatched('projects-changed');

        $html = $page->html();

        $page->fillForm(['note' => 'Bass fehlt noch'])
            ->assertHasNoErrors();

        $project->refresh();
        $this->assertSame('bounce', $project->status);
        $this->assertSame('Bass fehlt noch', $project->note);
        $this->assertSame($this->user->id, $project->activities()->first()->user_id);

        // Das gezeichnete HTML zählt: Die Reiter standen schon einmal einen Klick zurück.
        $text = preg_replace('/\s+/', ' ', strip_tags($html));
        $this->assertStringContainsString('Bouncen 1 ', $text);
        $this->assertStringNotContainsString('Aktuell 1 ', $text);
    }

    public function test_state_and_note_save_from_the_details(): void
    {
        $project = $this->project('Aktuelles', ['status' => 'aktuell', 'note' => 'alt']);

        Livewire::test(ListProjects::class)
            ->mountAction(TestAction::make('details')->table($project))
            ->assertSchemaStateSet(['status' => 'aktuell', 'note' => 'alt'])
            ->fillForm(['note' => 'Bass fehlt noch'])
            ->fillForm(['status' => 'offen'])
            ->assertHasNoErrors();

        $project->refresh();
        $this->assertNull($project->status);
        $this->assertSame('Bass fehlt noch', $project->note);
    }

    public function test_the_status_line_counts_devices_not_users(): void
    {
        Livewire::test(ArchiveStatus::class)->assertSee('Mac-App aus');

        $device = new Device;
        $device->forceFill([
            'user_id' => $this->user->id,
            'name' => 'Mac',
            'platform' => 'macos',
            'token_hash' => hash('sha256', 'x'),
            'last_seen_at' => now(),
        ])->save();

        Livewire::test(ArchiveStatus::class)->assertSee('Mac-App läuft');
    }

    public function test_the_page_renders_with_the_status_in_the_top_bar(): void
    {
        // Außerhalb von „local" lässt Filament nur Benutzer mit eigener Freigabe hinein.
        config(['app.env' => 'local']);
        $this->project('Aktuelles', ['status' => 'aktuell']);

        $this->get(ListProjects::getUrl())->assertOk()->assertSee('ac-lcd', false)->assertSee('Rechner verbinden');
    }

    public function test_every_state_has_a_colour(): void
    {
        $this->assertEqualsCanonicalizing(
            ['offen', ...array_keys(Project::STATES)],
            array_keys(Project::STATE_COLORS),
        );
    }
}
