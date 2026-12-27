<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use App\Support\ArchiveWatch;
use App\Support\ProjectFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ArchiveWatchTest extends TestCase
{
    use RefreshDatabase;

    private const CONFLICT = '.sync-conflict-20261227-170725-W7TNB4Q.archive-id';

    private string $root;

    private string $processes = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/waechter-test-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->root);
        config()->set('archive.root', $this->root);
        config()->set('archive.write_ids', true);
        config()->set('archive.missing_guard', 0);
        Storage::fake('public');
        Process::fake([
            '*ps*' => fn () => Process::result($this->processes),
            '*lsof*' => fn () => Process::result("p42\nn{$this->root}/Lied.logicx/Media/a.wav\n"),
        ]);

        $this->actingAs(User::factory()->create(['name' => 'Timo']));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_a_decision_from_the_other_machine_arrives_by_itself(): void
    {
        $project = $this->project('Lied');
        $this->watch();

        $this->place('Lied', '.archive-id', $this->fromFriend($project->uid, 'fertig'));
        $this->watch();

        $this->assertSame('fertig', $project->refresh()->status);
        $this->assertSame('Kumpel', Activity::sole()->actor());
    }

    public function test_a_conflict_is_merged_and_cleared_away(): void
    {
        $project = $this->project('Lied');
        $project->update(['note' => 'Bass fehlt']);
        $this->place('Lied', self::CONFLICT, $this->fromFriend($project->uid, 'fertig'));

        $this->watch();

        $this->assertSame('fertig', $project->refresh()->status);
        $this->assertSame('Bass fehlt', $project->note);
        $this->assertFileDoesNotExist($this->path('Lied', self::CONFLICT));
        $data = json_decode(File::get($this->path('Lied')), true);
        $this->assertSame(['fertig', 'Bass fehlt'], [$data['status'], $data['note']]);
        $this->assertCount(2, $data['history']);
    }

    public function test_two_machines_that_found_the_same_new_project_agree(): void
    {
        $project = $this->project('Lied');
        $project->update(['note' => 'Bass fehlt']);
        $this->place('Lied', self::CONFLICT, $this->fromFriend('andere-id', 'fertig'));

        $this->watch();

        $this->assertSame('fertig', $project->refresh()->status);
        $this->assertFileDoesNotExist($this->path('Lied', self::CONFLICT));
    }

    public function test_a_conflict_copied_along_from_another_project_changes_nothing(): void
    {
        $original = $this->project('Original');
        $project = $this->project('Lied');
        $this->place('Lied', self::CONFLICT, $this->fromFriend($original->uid, 'weg'));

        $this->watch();

        $this->assertNull($project->refresh()->status);
    }

    public function test_an_unreadable_conflict_stays_where_it_is(): void
    {
        $this->project('Lied');
        $this->place('Lied', self::CONFLICT, '{"id": "abgeschn');

        $this->watch();

        $this->assertFileExists($this->path('Lied', self::CONFLICT));
    }

    public function test_nothing_is_cleared_away_when_writing_is_off(): void
    {
        $project = $this->project('Lied');
        config()->set('archive.write_ids', false);
        $this->place('Lied', self::CONFLICT, $this->fromFriend($project->uid, 'fertig'));

        $this->watch();

        $this->assertSame('fertig', $project->refresh()->status);
        $this->assertFileExists($this->path('Lied', self::CONFLICT));
    }

    public function test_conflicts_of_other_files_are_left_alone(): void
    {
        $this->project('Lied');
        $this->place('Lied', 'ProjectInformation.sync-conflict-20261227-170725-W7TNB4Q.plist', 'x');

        $this->watch();

        $this->assertFileExists($this->path('Lied', 'ProjectInformation.sync-conflict-20261227-170725-W7TNB4Q.plist'));
    }

    public function test_an_open_project_waits_until_logic_is_done(): void
    {
        $project = $this->project('Lied');
        $this->place('Lied', self::CONFLICT, $this->fromFriend($project->uid, 'fertig'));
        $this->processes = "   42 Sun Dec 27 10:00:00 2026     /Applications/Logic Pro.app/Contents/MacOS/Logic Pro\n";

        $this->watch();
        $this->assertNull($project->refresh()->status);
        $this->assertFileExists($this->path('Lied', self::CONFLICT));

        $this->processes = '';
        $this->watch();
        $this->assertSame('fertig', $project->refresh()->status);
    }

    public function test_a_new_project_appears_once_the_folder_has_settled(): void
    {
        $this->project('Lied');
        $this->watch();
        $this->watch();
        $this->package('Neu');

        $this->watch();
        $this->assertFalse(Project::where('name', 'Neu')->exists());
        $this->assertFileDoesNotExist($this->path('Neu'));

        $this->watch();
        $this->assertTrue(Project::where('name', 'Neu')->exists());
    }

    public function test_an_unchanged_archive_is_not_scanned_again(): void
    {
        $this->project('Lied');
        $this->watch();
        $this->watch();
        $scanned = Project::sole()->scanned_at;

        $this->travel(5)->minutes();
        $this->watch();
        $this->watch();

        $this->assertEquals($scanned, Project::sole()->scanned_at);
    }

    public function test_a_decision_made_after_a_machine_with_a_fast_clock_still_wins(): void
    {
        $project = $this->project('Lied');
        $this->place('Lied', '.archive-id', $this->fromFriend($project->uid, 'fertig', now()->addMinutes(20)->format('Y-m-d\TH:i:s\Z')));
        $this->watch();

        $project->refresh()->update(['status' => 'weg']);
        $this->watch();

        $this->assertSame('weg', $project->refresh()->status);
        $this->assertSame('weg', json_decode(File::get($this->path('Lied')), true)['status']);
        $this->assertSame('weg', $project->activities()->first()->meta['to']);
    }

    public function test_a_missing_folder_is_not_mistaken_for_an_empty_one(): void
    {
        $project = $this->project('Lied');
        config()->set('archive.root', $this->root.'/gibt-es-nicht');

        $this->watch();
        $this->watch();

        $this->assertNull($project->refresh()->missing_since);
    }

    private function watch(): void
    {
        app(ArchiveWatch::class)->run();
    }

    private function package(string $name): void
    {
        $dir = $this->root.'/'.$name.'.logicx';
        File::ensureDirectoryExists($dir.'/Alternatives/000');
        File::ensureDirectoryExists($dir.'/Resources');
        File::put($dir.'/Alternatives/000/ProjectData', str_repeat($name, 300));
    }

    private function project(string $name): Project
    {
        $this->package($name);
        $this->artisan('archive:scan')->assertSuccessful();

        return Project::where('name', $name)->sole();
    }

    private function path(string $name, ?string $file = null): string
    {
        return $this->root.'/'.$name.'.logicx/'.($file === null ? ProjectFile::PATH : 'Resources/'.$file);
    }

    private function place(string $name, string $file, string $content): void
    {
        File::put($this->path($name, $file), $content);
    }

    private function fromFriend(string $id, string $status, ?string $at = null): string
    {
        $at ??= now()->subMinute()->format('Y-m-d\TH:i:s\Z');

        return (string) json_encode([
            'id' => $id,
            'updated_at' => substr($at, 0, -1).'.000Z',
            'status' => $status,
            'note' => null,
            'history' => [['at' => $at, 'by' => 'Kumpel', 'kind' => 'status', 'to' => $status]],
        ]);
    }
}
