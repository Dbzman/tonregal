<?php

namespace Tests\Feature;

use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class CommentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $friend;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Timo']);
        $this->friend = User::factory()->create(['name' => 'Anna']);
        $this->project = Project::create(['name' => 'Sommerwind', 'rel_path' => 'Sommerwind.logicx', 'folder' => '/', 'status' => 'aktuell']);
        $this->actingAs($this->user);
    }

    private function details(): Testable
    {
        return Livewire::test(ListProjects::class)->mountAction(TestAction::make('details')->table($this->project));
    }

    private function unread(User $user): int
    {
        return Activity::query()->unreadBy($user)->count();
    }

    public function test_a_comment_is_written_in_the_details(): void
    {
        $this->details()
            ->fillForm(['comment' => "  Refrain ist zu lang\nBass lauter  "])
            ->callAction(TestAction::make('addComment')->schemaComponent())
            ->assertHasNoErrors()
            ->assertSchemaStateSet(['comment' => null])
            ->assertSee('Refrain ist zu lang')
            ->assertActionMounted(TestAction::make('details')->table($this->project));

        $comment = $this->project->comments()->sole();
        $this->assertSame("Refrain ist zu lang\nBass lauter", $comment->body);
        $this->assertSame($this->user->id, $comment->user_id);
        $this->assertSame('aktuell', $this->project->refresh()->status);
    }

    public function test_an_empty_comment_is_not_saved(): void
    {
        $this->details()
            ->fillForm(['comment' => "  \n "])
            ->callAction(TestAction::make('addComment')->schemaComponent());

        $this->assertSame(0, $this->project->comments()->count());
    }

    public function test_a_comment_cannot_inject_html(): void
    {
        $this->project->comment('<script>alert(1)</script>', $this->friend);

        $this->details()->assertDontSeeHtml('<script>alert(1)</script>')->assertSee('<script>alert(1)</script>');
    }

    public function test_an_own_comment_can_be_edited(): void
    {
        $this->project->comment('Bas lauter', $this->user);
        $comment = $this->project->comments()->sole();

        $this->details()
            ->assertDontSee('bearbeitet')
            ->mountAction(TestAction::make('editComment')->schemaComponent('kommentare')->arguments(['comment' => $comment->id]))
            ->assertSchemaStateSet(['body' => 'Bas lauter'])
            ->fillForm(['body' => 'Bass lauter'])
            ->callMountedAction()
            ->assertHasNoErrors()
            ->assertSee('Bass lauter')
            ->assertSee('bearbeitet')
            ->assertActionMounted(TestAction::make('details')->table($this->project));

        $this->assertSame('Bass lauter', $this->project->comments()->sole()->body);
        $this->assertSame(1, $this->unread($this->friend));
    }

    public function test_an_own_comment_can_be_deleted(): void
    {
        $this->project->comment('Weg damit', $this->user);

        $this->details()
            ->callAction(TestAction::make('removeComment')->schemaComponent('kommentare')->arguments(['comment' => $this->project->comments()->sole()->id]))
            ->assertHasNoErrors()
            ->assertDontSee('Weg damit')
            ->assertActionMounted(TestAction::make('details')->table($this->project));

        $this->assertSame(0, $this->project->comments()->count());
    }

    public function test_comments_of_others_cannot_be_touched(): void
    {
        $this->project->comment('Von Anna', $this->friend);
        $arguments = ['comment' => $this->project->comments()->sole()->id];

        // Auch wer die Nummer von Hand einsetzt, kommt nicht weiter.
        $page = $this->details()->assertDontSee('Bearbeiten')->assertDontSee('Löschen');
        $page->callAction(TestAction::make('editComment')->schemaComponent('kommentare')->arguments($arguments), ['body' => 'Verfälscht']);
        $this->details()->callAction(TestAction::make('removeComment')->schemaComponent('kommentare')->arguments($arguments));

        $this->assertSame('Von Anna', $this->project->comments()->sole()->body);
        $this->assertNull($this->project->comments()->sole()->meta);
    }

    public function test_comments_stay_out_of_the_history(): void
    {
        $this->project->comment('Schöner Refrain', $this->friend);
        $this->project->update(['status' => 'bounce']);

        $this->assertSame(['status'], $this->project->activities()->changes()->pluck('kind')->all());
        $this->assertSame(1, substr_count($this->details()->html(), 'Schöner Refrain'));
    }

    public function test_an_incomplete_bounce_belongs_to_the_history(): void
    {
        $this->project->comment(Activity::BOUNCE_NOTICE."\nEin Plug-in fehlt.", $this->friend);

        $this->assertSame(0, $this->project->comments()->count());
        $this->assertSame(0, $this->unread($this->user));
        $this->assertSame('hat gebounct', $this->project->activities()->changes()->sole()->sentence());
    }

    public function test_only_what_others_wrote_is_new(): void
    {
        $this->project->comment('Von mir', $this->user);
        $this->assertSame(0, $this->unread($this->user));
        $this->assertSame(1, $this->unread($this->friend));

        // Aus der Projektdatei, von jemandem ohne eigenen Eintrag.
        $this->project->activities()->create(['kind' => 'comment', 'body' => 'Von Ben', 'meta' => ['by' => 'Ben']]);
        $this->assertSame(1, $this->unread($this->user));
    }

    public function test_opening_the_details_marks_comments_as_read(): void
    {
        $this->project->comment('Eins', $this->friend);
        $this->project->comment('Zwei', $this->friend);

        $page = Livewire::test(ListProjects::class)->assertSee('2 neue Kommentare');
        $page->mountAction(TestAction::make('details')->table($this->project))
            ->assertDontSee('2 neue Kommentare')
            ->assertDontSee('Neue Kommentare')
            ->assertSee('2 Kommentare');

        $this->assertSame(0, $this->unread($this->user));

        $this->project->comment('Drei', $this->friend);
        Livewire::test(ListProjects::class)->assertSee('1 neuer Kommentar');
    }

    public function test_reading_counts_for_one_person_only(): void
    {
        $ben = User::factory()->create(['name' => 'Ben']);
        $this->project->comment('Hallo', $this->friend);
        $this->project->markCommentsRead($this->user);

        $this->assertSame(0, $this->unread($this->user));
        $this->assertSame(1, $this->unread($ben));
    }

    public function test_a_late_comment_from_the_other_mac_is_still_new(): void
    {
        $this->travel(2)->hours();
        $this->project->markCommentsRead($this->user);
        $late = $this->project->activities()->make(['user_id' => $this->friend->id, 'kind' => 'comment', 'body' => 'War offline']);
        $late->created_at = now()->subHour();
        $late->save();

        $this->assertSame(1, $this->unread($this->user));
    }

    public function test_an_old_archive_does_not_start_with_everything_new(): void
    {
        $this->project->comment('Von früher', $this->friend);
        $this->travel(1)->days();
        $newcomer = User::factory()->create(['name' => 'Ben']);

        $this->assertSame(0, $this->unread($newcomer));

        $this->project->comment('Von heute', $this->friend);
        $this->assertSame(1, $this->unread($newcomer));
    }

    public function test_a_scan_that_brings_comments_shows_the_tab_at_once(): void
    {
        $page = Livewire::test(ListProjects::class)->assertDontSee('Neue Kommentare');

        // Steht für den Scan, der den Kommentar aus der Projektdatei holt.
        Artisan::shouldReceive('call')->once()->with('archive:scan')
            ->andReturnUsing(function (): int {
                $this->project->comment('Frisch abgeglichen', $this->friend);

                return 0;
            });

        $page->callAction(TestAction::make('scan')->table())
            ->assertSee('Neue Kommentare')
            ->assertDispatched('projects-changed');
    }

    public function test_new_comments_get_their_own_tab(): void
    {
        $quiet = Project::create(['name' => 'Nachtzug', 'rel_path' => 'Nachtzug.logicx', 'folder' => '/', 'status' => 'aktuell']);
        Livewire::test(ListProjects::class)->assertDontSee('Neue Kommentare');

        $this->project->comment('Hör mal rein', $this->friend);

        $page = Livewire::test(ListProjects::class)
            ->assertSee('Neue Kommentare')
            ->set('activeTab', 'kommentare')
            ->assertCanSeeTableRecords([$this->project])
            ->assertCanNotSeeTableRecords([$quiet]);

        // Gelesen fällt das Projekt aus dem Reiter, das Fenster bleibt benutzbar.
        $page->mountAction(TestAction::make('details')->table($this->project))
            ->fillForm(['comment' => 'Mach ich'])
            ->callAction(TestAction::make('addComment')->schemaComponent())
            ->assertHasNoErrors()
            ->assertSee('Mach ich');

        $this->assertSame(2, $this->project->comments()->count());
    }
}
