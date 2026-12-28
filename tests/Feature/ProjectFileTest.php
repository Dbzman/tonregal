<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use App\Support\ProjectFile;
use App\Support\ProjectState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProjectFileTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private User $timo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/logic-file-test-'.bin2hex(random_bytes(4));
        config()->set('archive.root', $this->root);
        config()->set('archive.write_ids', true);
        config()->set('archive.missing_guard', 0);
        Storage::fake('public');

        $this->timo = User::factory()->create(['name' => 'Timo']);
        $this->actingAs($this->timo);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_an_undecided_project_keeps_the_bare_id(): void
    {
        $project = $this->scanned('Lied');

        $this->assertSame($project->uid, $this->raw('Lied'));
    }

    public function test_state_note_and_comment_go_into_the_project_at_once(): void
    {
        $project = $this->scanned('Lied');

        $project->update(['status' => 'aktuell']);
        $project->update(['note' => 'Bass fehlt noch']);
        $this->comment($project, 'Klingt gut');

        $data = $this->contents('Lied');
        $this->assertSame($project->uid, $data['id']);
        $this->assertSame('aktuell', $data['status']);
        $this->assertSame('Bass fehlt noch', $data['note']);
        $this->assertSame(['status', 'note', 'comment'], array_column($data['history'], 'kind'));
        $this->assertSame(['Timo', 'Timo', 'Timo'], array_column($data['history'], 'by'));
        $this->assertSame([], File::glob($this->root.'/Lied.logicx/Resources/.syncthing*'));
    }

    public function test_locks_stay_out_of_the_file(): void
    {
        $project = $this->scanned('Lied');

        $project->update(['working_user_id' => $this->timo->id, 'working_since' => now()]);

        $this->assertSame($project->uid, $this->raw('Lied'));
    }

    public function test_everything_comes_back_after_losing_the_database(): void
    {
        $project = $this->scanned('Lied');
        $project->update(['status' => 'bounce']);
        $project->update(['status' => 'fertig', 'note' => 'Umlaute: äöü „ja“']);
        $this->comment($project, 'Zweimal');
        $this->comment($project, 'Zweimal');
        $before = $this->raw('Lied');
        $history = $this->history();

        Activity::query()->delete();
        Project::query()->delete();
        $this->artisan('archive:scan')->assertSuccessful();

        $restored = Project::sole();
        $this->assertSame($project->uid, $restored->uid);
        $this->assertSame('fertig', $restored->status);
        $this->assertSame('Umlaute: äöü „ja“', $restored->note);
        $this->assertSame($history, $this->history());

        $this->artisan('archive:scan')->assertSuccessful();
        $this->assertSame($history, $this->history());
        $this->assertSame($before, $this->raw('Lied'));
    }

    public function test_a_name_without_a_user_is_kept(): void
    {
        $this->scanned('Lied')->update(['status' => 'aktuell']);
        $before = $this->raw('Lied');

        Activity::query()->delete();
        Project::query()->delete();
        $this->timo->update(['name' => 'Jemand anderes']);
        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame('Timo', Activity::sole()->actor());

        $this->artisan('archive:scan')->assertSuccessful();
        $this->assertSame(1, Activity::count());
        $this->assertSame($before, $this->raw('Lied'));
    }

    public function test_a_newer_file_wins_over_the_database(): void
    {
        $project = $this->scanned('Lied');
        $project->update(['status' => 'aktuell']);
        $this->replace('Lied', ['updated_at' => '2099-01-01T00:00:00.000Z', 'status' => 'archiv', 'note' => 'von anderswo'] + $this->contents('Lied'));

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame('archiv', $project->refresh()->status);
        $this->assertSame('von anderswo', $project->note);
        $this->assertSame(1, Activity::count(), 'Einlesen ist keine Entscheidung.');
    }

    public function test_an_older_file_is_brought_up_to_date(): void
    {
        $project = $this->scanned('Lied');
        $project->update(['status' => 'aktuell']);
        $old = $this->raw('Lied');
        $this->travel(1)->minutes();
        $project->update(['status' => 'fertig']);

        // Etwa weil Logic beim Sichern den alten Stand zurückgelegt hat.
        File::put($this->path('Lied'), $old);
        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame('fertig', $project->refresh()->status);
        $this->assertSame('fertig', $this->contents('Lied')['status']);
    }

    public function test_a_change_that_could_not_be_written_is_made_up_by_the_scan(): void
    {
        $project = $this->scanned('Lied');
        File::move($this->root.'/Lied.logicx', $this->root.'/Woanders.logicx');

        $project->update(['status' => 'aktuell']);
        $this->assertSame($project->uid, $this->raw('Woanders'));

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame('aktuell', $project->refresh()->status);
        $this->assertSame('aktuell', $this->contents('Woanders')['status']);
    }

    public function test_it_never_writes_into_a_different_project_at_the_same_path(): void
    {
        $project = $this->scanned('Lied');
        File::put($this->path('Lied'), 'eine-fremde-id');

        $project->update(['status' => 'weg']);

        $this->assertSame('eine-fremde-id', $this->raw('Lied'));
    }

    public function test_decisions_from_before_are_added_to_the_file(): void
    {
        $project = $this->scanned('Lied');
        Project::whereKey($project->id)->toBase()->update(['status' => 'material']);

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame('material', $this->contents('Lied')['status']);
        $this->assertSame('material', $project->refresh()->status);
    }

    public function test_a_copy_starts_undecided_and_leaves_the_original_alone(): void
    {
        $project = $this->scanned('Lied');
        $project->update(['status' => 'fertig']);
        File::copyDirectory($this->root.'/Lied.logicx', $this->root.'/Lied Kopie.logicx');

        $this->artisan('archive:scan')->assertSuccessful();

        $copy = Project::where('name', 'Lied Kopie')->sole();
        $this->assertNull($copy->status);
        $this->assertSame($copy->uid, $this->raw('Lied Kopie'));
        $this->assertSame('fertig', $this->contents('Lied')['status']);
    }

    public function test_a_broken_file_is_repaired_from_the_database(): void
    {
        $project = $this->scanned('Lied');
        $project->update(['status' => 'fertig']);
        File::put($this->path('Lied'), '{"id": "abgeschn');

        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame($project->uid, Project::sole()->uid);
        $this->assertSame('fertig', $this->contents('Lied')['status']);
    }

    public function test_a_removed_comment_leaves_no_text_in_the_project(): void
    {
        $project = $this->scanned('Lied');
        $this->comment($project, 'Peinlich');
        $this->comment($project, 'Bleibt');
        $before = $this->contents('Lied');

        app(ProjectFile::class)->removeComment($project->comments()->where('body', 'Peinlich')->sole());

        $this->assertStringNotContainsString('Peinlich', $this->raw('Lied'));
        $this->assertSame(['Bleibt'], $project->comments()->pluck('body')->all());

        // Der andere Rechner war offline und bringt den alten Stand mit.
        $this->replace('Lied', $before);
        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertStringNotContainsString('Peinlich', $this->raw('Lied'));
        $this->assertSame(['Bleibt'], $project->comments()->pluck('body')->all());
    }

    public function test_the_other_mac_removes_the_comment_too(): void
    {
        $project = $this->scanned('Lied');
        $this->comment($project, 'Peinlich');
        $entry = $this->contents('Lied')['history'][0];

        $this->replace('Lied', ['history' => [['at' => $entry['at'], 'by' => 'Timo', 'kind' => 'removed', 'ref' => ProjectState::fingerprint($entry)]]] + $this->contents('Lied'));
        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame(0, $project->comments()->count());
        $this->assertSame(0, $project->activities()->changes()->count(), 'Der Vermerk ist nichts für den Verlauf.');
        $this->assertStringNotContainsString('Peinlich', $this->raw('Lied'));
    }

    public function test_an_edited_comment_replaces_the_old_one_on_the_other_mac(): void
    {
        $anna = User::factory()->create(['name' => 'Anna']);
        $project = $this->scanned('Lied');
        $this->comment($project, 'Bas lauter');
        $id = $project->comments()->sole()->id;
        $before = $this->contents('Lied');
        $rows = Activity::all()->map->getRawOriginal()->all();
        $project->markCommentsRead($anna);

        app(ProjectFile::class)->editComment($project->comments()->sole(), 'Bass leiser');
        app(ProjectFile::class)->editComment($project->comments()->sole(), 'Bass lauter');
        $after = $this->contents('Lied');
        $this->assertCount(1, array_filter($after['history'], fn (array $entry): bool => $entry['kind'] === 'comment'));

        // Der andere Rechner: Datenbank von vorher, Datei von nachher.
        Activity::query()->delete();
        Activity::query()->insert($rows);
        $this->replace('Lied', $after);
        $this->artisan('archive:scan')->assertSuccessful();

        $comment = $project->comments()->sole();
        $this->assertSame('Bass lauter', $comment->body);
        $this->assertSame($id, $comment->id);
        $this->assertNotEmpty($comment->meta['edited']);
        $this->assertSame(0, Activity::query()->unreadBy($anna)->count());

        // Und der alte Stand macht daraus keine zwei.
        $this->replace('Lied', $before);
        $this->artisan('archive:scan')->assertSuccessful();
        $this->assertSame(['Bass lauter'], $project->comments()->pluck('body')->all());
    }

    public function test_edited_comments_survive_losing_the_database(): void
    {
        $project = $this->scanned('Lied');
        $this->comment($project, 'Alt');
        app(ProjectFile::class)->editComment($project->comments()->sole(), 'Neu');
        $file = $this->raw('Lied');

        Project::query()->delete();
        $this->artisan('archive:scan')->assertSuccessful();

        $comment = Project::sole()->comments()->sole();
        $this->assertSame('Neu', $comment->body);
        $this->assertNotEmpty($comment->meta['edited']);
        $this->assertSame($file, $this->raw('Lied'));
    }

    public function test_nothing_is_written_when_writing_is_off(): void
    {
        $project = $this->scanned('Lied');
        config()->set('archive.write_ids', false);

        $project->update(['status' => 'aktuell']);
        $this->artisan('archive:scan')->assertSuccessful();

        $this->assertSame($project->uid, $this->raw('Lied'));
        $this->assertSame('aktuell', $project->refresh()->status);
    }

    private function scanned(string $name): Project
    {
        $dir = $this->root.'/'.$name.'.logicx';
        File::ensureDirectoryExists($dir.'/Alternatives/000');
        File::ensureDirectoryExists($dir.'/Resources');
        File::put($dir.'/Alternatives/000/ProjectData', str_repeat('x', 900));
        $this->artisan('archive:scan')->assertSuccessful();

        return Project::where('name', $name)->sole();
    }

    private function comment(Project $project, string $body): void
    {
        $project->activities()->create([
            'user_id' => $this->timo->id, 'kind' => 'comment', 'source' => 'app', 'body' => $body,
        ]);
    }

    private function path(string $name): string
    {
        return $this->root.'/'.$name.'.logicx/'.ProjectFile::PATH;
    }

    private function raw(string $name): string
    {
        return File::get($this->path($name));
    }

    /**
     * @return array<string, mixed>
     */
    private function contents(string $name): array
    {
        return json_decode($this->raw($name), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function replace(string $name, array $data): void
    {
        File::put($this->path($name), json_encode($data));
    }

    /**
     * @return array<int, string>
     */
    private function history(): array
    {
        return Activity::with('user')->oldest('id')->get()
            ->map(fn (Activity $a): string => $a->created_at.' '.$a->actor().' '.$a->sentence().' '.$a->body)->all();
    }
}
