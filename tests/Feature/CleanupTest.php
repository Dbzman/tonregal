<?php

namespace Tests\Feature;

use App\Filament\Pages\Cleanup;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class CleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['name' => 'Timo']));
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

    public function test_it_walks_the_open_projects_newest_first(): void
    {
        $old = $this->project('Alt', ['saved_at' => '2019-01-01']);
        $new = $this->project('Neu', ['saved_at' => '2024-01-01']);
        $this->project('Entschieden', ['saved_at' => '2025-01-01', 'status' => 'aktuell']);
        $this->project('Verschwunden', ['saved_at' => '2025-01-01', 'missing_since' => now()]);

        Livewire::test(Cleanup::class)
            ->assertSet('currentId', $new->id)
            ->assertSee('noch 2 offen')
            ->call('decide', $new->id, 'material')
            ->assertDispatched('projects-changed')
            ->assertSet('currentId', $old->id)
            ->call('decide', $old->id, 'weg')
            ->assertSee('Alles entschieden');

        $this->assertSame('material', $new->refresh()->status);
        $this->assertSame('weg', $old->refresh()->status);
    }

    public function test_a_second_press_does_not_hit_the_next_project(): void
    {
        $first = $this->project('Erstes', ['saved_at' => '2024-01-01']);
        $second = $this->project('Zweites', ['saved_at' => '2023-01-01']);

        Livewire::test(Cleanup::class)
            ->call('decide', $first->id, 'weg')
            ->call('decide', $first->id, 'weg')
            ->assertSet('currentId', $second->id);

        $this->assertNull($second->refresh()->status);
    }

    public function test_it_does_not_overwrite_what_someone_else_decided(): void
    {
        $project = $this->project('Erstes');
        $page = Livewire::test(Cleanup::class);
        $project->update(['status' => 'aktuell']);

        $page->call('decide', $project->id, 'weg')->assertNotified();

        $this->assertSame('aktuell', $project->refresh()->status);
    }

    public function test_an_unknown_state_changes_nothing(): void
    {
        $project = $this->project('Erstes');

        Livewire::test(Cleanup::class)
            ->call('decide', $project->id, 'quatsch')
            ->assertSet('currentId', $project->id);

        $this->assertNull($project->refresh()->status);
    }

    public function test_undo_goes_back_over_decisions_and_skips(): void
    {
        $first = $this->project('Erstes', ['saved_at' => '2024-01-01']);
        $second = $this->project('Zweites', ['saved_at' => '2023-01-01']);

        $page = Livewire::test(Cleanup::class)
            ->call('decide', $first->id, 'weg')
            ->call('skip', $second->id)
            ->assertSee('Einmal durch')
            ->call('undo')
            ->assertSet('currentId', $second->id)
            ->call('undo')
            ->assertSet('currentId', $first->id);

        $this->assertNull($first->refresh()->status);
        $page->call('undo')->assertSet('currentId', $first->id);
    }

    public function test_undo_leaves_a_later_decision_alone(): void
    {
        $project = $this->project('Erstes');
        $page = Livewire::test(Cleanup::class)->call('decide', $project->id, 'weg');
        $project->refresh()->update(['status' => 'fertig']);

        $page->call('undo')->assertNotified();

        $this->assertSame('fertig', $project->refresh()->status);
    }

    public function test_the_note_lands_on_the_project_it_was_written_for(): void
    {
        $first = $this->project('Erstes', ['saved_at' => '2024-01-01']);
        $second = $this->project('Zweites', ['saved_at' => '2023-01-01', 'note' => 'schon da']);

        // Notiz und Entscheidung kommen im Browser oft in derselben Anfrage an.
        Livewire::test(Cleanup::class)
            ->update(calls: [['method' => 'decide', 'params' => [$first->id, 'fertig'], 'path' => '']], updates: ['note' => 'Bass fehlt'])
            ->assertSet('note', 'schon da');

        $this->assertSame('Bass fehlt', $first->refresh()->note);
        $this->assertSame('schon da', $second->refresh()->note);
    }

    public function test_the_biggest_group_with_something_open_comes_first(): void
    {
        $this->project('Klein A', ['family' => 'f1', 'size_bytes' => 10]);
        $this->project('Klein B', ['family' => 'f1', 'size_bytes' => 10]);
        $this->project('Groß A', ['family' => 'f2', 'size_bytes' => 100]);
        $this->project('Groß B', ['family' => 'f2', 'size_bytes' => 100]);
        $this->project('Fertig A', ['family' => 'f3', 'size_bytes' => 900, 'status' => 'fertig']);
        $this->project('Fertig B', ['family' => 'f3', 'size_bytes' => 900, 'status' => 'weg']);

        $page = Livewire::test(Cleanup::class)
            ->call('switchMode', 'gruppen')
            ->assertSee(['Groß A', 'Groß B', 'noch 2 Gruppen'])
            ->assertDontSee(['Klein A', 'Fertig A']);

        $page->call('nextGroup', $page->get('groupMemberId'))->assertSee('Klein A');
        $page->call('nextGroup', $page->get('groupMemberId'))->assertSee('Einmal durch')
            ->call('undo')->assertSee('Klein A');
    }

    public function test_the_rest_goes_only_once_something_stays(): void
    {
        $keep = $this->project('Behalten', ['family' => 'f1']);
        $decided = $this->project('Entschieden', ['family' => 'f1', 'status' => 'archiv']);
        $rest = $this->project('Rest', ['family' => 'f1']);
        $other = $this->project('Fremd');
        $decided->update(['status' => 'weg']);

        $page = Livewire::test(Cleanup::class)->call('switchMode', 'gruppen')->call('discardRest');
        $this->assertNull($rest->refresh()->status);

        $page->call('setStatus', $keep->id, 'aktuell')->call('discardRest');
        $this->assertSame('aktuell', $keep->refresh()->status);
        $this->assertSame('weg', $rest->refresh()->status);
        $this->assertNull($other->refresh()->status);

        $page->call('undo');
        $this->assertNull($rest->refresh()->status);
        $this->assertSame('aktuell', $keep->refresh()->status);
    }

    public function test_a_group_only_changes_its_own_members(): void
    {
        $this->project('A', ['family' => 'f1']);
        $this->project('B', ['family' => 'f1']);
        $other = $this->project('Fremd');

        Livewire::test(Cleanup::class)->call('switchMode', 'gruppen')->call('setStatus', $other->id, 'weg');

        $this->assertNull($other->refresh()->status);
    }

    public function test_times_are_shown_in_german_time(): void
    {
        // 23:30 UTC ist in Deutschland schon der nächste Tag.
        $this->project('Spät', ['saved_at' => Carbon::parse('2024-06-30 23:30', 'UTC')]);

        Livewire::test(Cleanup::class)->assertSee('01.07.2024');
    }
}
