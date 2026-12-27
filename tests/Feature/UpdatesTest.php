<?php

namespace Tests\Feature;

use App\Filament\Widgets\AppUpdate;
use App\Models\User;
use App\Support\AppProcess;
use App\Support\LocalSetup;
use App\Support\OpenInLogic;
use App\Support\StatusMenu;
use App\Support\Updates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class UpdatesTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    /** @var array<string, mixed>|null */
    private ?array $release = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/tonregal-update-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->base.'/Musik');
        File::ensureDirectoryExists($this->base.'/Programme');
        File::ensureDirectoryExists($this->base.'/storage/framework/views');
        $this->base = realpath($this->base);
        $this->app->useStoragePath($this->base.'/storage');
        config(['nativephp-internal.running' => true, 'nativephp.version' => '1.2.0', 'nativephp.app_id' => 'test.tonregal']);
        app(LocalSetup::class)->save('Timo', $this->base.'/Musik');

        Process::fake();
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => match (true) {
            ! str_contains($request->url(), 'api.github.com') => Http::response(['open' => false]),
            $this->release === null => Http::response(['message' => 'Not Found'], 404),
            default => Http::response($this->release),
        });

        $this->actingAs(User::factory()->create(['name' => 'Timo']));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    public function test_only_a_newer_version_is_offered(): void
    {
        foreach (['v1.1.9' => null, 'v1.2.0' => null, 'v1.10.0' => '1.10.0', 'v1.3.0-beta' => null, 'unsinn' => null] as $tag => $expected) {
            $this->publish($tag);
            $this->assertTrue(app(Updates::class)->check());
            $this->assertSame($expected, app(Updates::class)->available()['version'] ?? null, $tag);
        }
    }

    public function test_a_release_without_checksum_or_file_is_ignored(): void
    {
        $this->publish('v2.0.0');
        unset($this->release['assets'][0]['digest'], $this->release['assets'][1]['digest']);
        app(Updates::class)->check();
        $this->assertNull(app(Updates::class)->available());

        $this->publish('v2.0.0');
        $this->release['assets'] = [];
        app(Updates::class)->check();
        $this->assertNull(app(Updates::class)->available());
    }

    public function test_github_is_only_asked_now_and_then_and_learns_nothing_about_the_user(): void
    {
        $this->publish('v2.0.0');
        app(Updates::class)->checkIfDue();
        app(Updates::class)->checkIfDue();
        $requests = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'api.github.com'));
        $this->assertCount(1, $requests);
        $this->assertSame(['Tonregal'], $requests[0][0]->header('User-Agent'));
        $this->assertSame('', $requests[0][0]->body());

        $this->travel(7)->hours();
        app(Updates::class)->checkIfDue();
        $this->assertCount(2, Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'api.github.com')));
    }

    public function test_an_unreachable_repository_keeps_what_is_known(): void
    {
        $this->publish('v2.0.0');
        app(Updates::class)->check();
        $this->release = null;

        $this->assertFalse(app(Updates::class)->check());
        $this->assertSame('2.0.0', app(Updates::class)->available()['version']);
    }

    public function test_the_button_shows_what_is_new_and_starts_the_update_once(): void
    {
        Livewire::test(AppUpdate::class)->assertActionHidden('install')->assertDontSee('Update auf');

        $this->publish('v2.0.0', "Neu:\n\n- **Schneller**\n- <script>böse</script>");
        app(Updates::class)->check();
        $this->installedIn($this->base.'/Programme/Tonregal.app', starts: 1);

        Livewire::test(AppUpdate::class)
            ->assertActionVisible('install')
            ->assertSee('Update auf 2.0.0')
            ->mountAction('install')
            ->assertMountedActionModalSeeHtml('<strong>Schneller</strong>')
            ->assertMountedActionModalDontSeeHtml('<script>böse')
            ->callMountedAction()
            ->assertSee('Update wird geladen …');

        app(Updates::class)->install();
    }

    public function test_an_open_project_or_the_wrong_place_blocks_the_update(): void
    {
        $this->publish('v2.0.0');
        app(Updates::class)->check();

        $this->installedIn('/Volumes/Tonregal/Tonregal.app');
        $this->assertStringContainsString('Programme', app(Updates::class)->obstacle());
        app(Updates::class)->install();

        $this->installedIn($this->base.'/Programme/Tonregal.app');
        $this->assertNull(app(Updates::class)->obstacle());
        $this->mock(OpenInLogic::class, fn (MockInterface $mock) => $mock->shouldReceive('projects')->andReturn(['Lied.logicx']));
        $this->assertStringContainsString('Logic', app(Updates::class)->obstacle());
        app(Updates::class)->install();

        $this->assertFalse(app(Updates::class)->isLoading());
    }

    public function test_a_failure_is_shown_once(): void
    {
        File::put($this->base.'/storage/app/update-stand', "fehler: Das Update ließ sich nicht laden.\n");

        Livewire::test(AppUpdate::class)->assertNotified('Das Update hat nicht geklappt');
        $this->assertNull(app(Updates::class)->takeFailure());
    }

    public function test_a_stuck_download_can_be_started_again(): void
    {
        File::put($this->base.'/storage/app/update-stand', 'laedt');
        $this->assertTrue(app(Updates::class)->isLoading());

        $this->travel(2)->hours();
        $this->assertFalse(app(Updates::class)->isLoading());
    }

    public function test_the_menu_points_to_the_update(): void
    {
        $this->publish('v2.0.0');
        app(Updates::class)->check();
        app(StatusMenu::class)->refresh();

        $menu = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), 'menu-bar/context-menu'))->last()[0]['contextMenu'];
        $this->assertSame('Update auf 2.0.0 verfügbar …', collect($menu)->firstWhere('id', 'update')['label']);
    }

    public function test_on_the_server_there_are_no_updates(): void
    {
        config(['nativephp-internal.running' => false, 'app.env' => 'local']);

        $this->get('/admin/projects')->assertOk()->assertDontSee('Nach Updates suchen')->assertDontSee('ac-update');
    }

    public function test_the_window_offers_to_search_for_updates(): void
    {
        $this->get('/admin/projects')->assertOk()->assertSee('Nach Updates suchen')->assertSee('ac-update');
    }

    public function test_the_script_replaces_the_app_and_starts_it_again(): void
    {
        $this->needsMac();
        [$app, $zip, $running] = $this->appAndUpdate('2.0.0');

        $this->assertSame(0, $this->runScript($running, $app, $zip, hash_file('sha256', $zip), '2.0.0'));

        $this->assertSame('2.0.0', $this->versionOf($app));
        $this->assertFileDoesNotExist($this->base.'/stand');
        $this->assertSame(['.', '..', 'Tonregal.app'], scandir($this->base.'/Programme'), 'Keine Reste.');

        for ($i = 0; $i < 100 && ! is_file($this->base.'/gestartet'); $i++) {
            usleep(100_000);
        }
        $this->assertSame("2.0.0\n", File::get($this->base.'/gestartet'));
    }

    public function test_the_script_leaves_the_app_alone_when_the_download_is_wrong(): void
    {
        $this->needsMac();
        [$app, $zip, $running] = $this->appAndUpdate('2.0.0');

        foreach ([
            'laden' => [$this->base.'/fehlt.zip', hash_file('sha256', $zip), '2.0.0'],
            'beschädigt' => [$zip, str_repeat('0', 64), '2.0.0'],
            'passt nicht' => [$zip, hash_file('sha256', $zip), '3.0.0'],
        ] as $reason => [$file, $sum, $version]) {
            $this->assertSame(1, $this->runScript($running, $app, $file, $sum, $version));
            $this->assertStringContainsString($reason, File::get($this->base.'/stand'));
        }

        // Nach dem Signieren verändert.
        File::append($this->base.'/neu/Tonregal.app/Contents/MacOS/Tonregal', '# fremd');
        exec('/usr/bin/ditto -c -k --keepParent '.escapeshellarg($this->base.'/neu/Tonregal.app').' '.escapeshellarg($zip));
        $this->assertSame(1, $this->runScript($running, $app, $zip, hash_file('sha256', $zip), '2.0.0'));
        $this->assertStringContainsString('passt nicht', File::get($this->base.'/stand'));

        $this->assertTrue(proc_get_status($running)['running'], 'Das Programm läuft weiter.');
        $this->assertSame('1.2.0', $this->versionOf($app));
        $this->assertSame(['.', '..', 'Tonregal.app'], scandir($this->base.'/Programme'));
        proc_terminate($running);
        proc_close($running);
    }

    private function publish(string $tag, string $notes = ''): void
    {
        $this->release = ['tag_name' => $tag, 'body' => $notes, 'assets' => array_map(fn (string $arch): array => [
            'name' => 'Tonregal-'.$arch.'.zip',
            'browser_download_url' => 'https://github.com/test/'.$arch.'.zip',
            'digest' => 'sha256:'.str_repeat('a', 64),
        ], ['arm64', 'x64'])];
    }

    private function installedIn(string $path, int $starts = 0): void
    {
        $this->mock(AppProcess::class, function (MockInterface $mock) use ($path, $starts): void {
            $mock->shouldReceive('path')->andReturn($path);
            $mock->shouldReceive('id')->andReturn(4711);
            $mock->shouldReceive('detach')->times($starts);
        });
    }

    private function needsMac(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $this->markTestSkipped('Braucht codesign und ditto.');
        }
    }

    /**
     * @return array{string, string, resource}
     */
    private function appAndUpdate(string $version): array
    {
        $app = $this->bundle($this->base.'/Programme/Tonregal.app', '1.2.0');
        $new = $this->bundle($this->base.'/neu/Tonregal.app', $version);
        $zip = $this->base.'/neu.zip';
        exec('/usr/bin/ditto -c -k --keepParent '.escapeshellarg($new).' '.escapeshellarg($zip));

        return [$app, $zip, proc_open(['/bin/sleep', '60'], [], $pipes)];
    }

    /**
     * Ein winziges signiertes Programm, das beim Start seine Version notiert.
     */
    private function bundle(string $path, string $version): string
    {
        File::ensureDirectoryExists($path.'/Contents/MacOS');
        File::put($path.'/Contents/MacOS/Tonregal', "#!/bin/sh\necho {$version} > '{$this->base}/gestartet'\n");
        chmod($path.'/Contents/MacOS/Tonregal', 0755);
        File::put($path.'/Contents/Info.plist', '<?xml version="1.0" encoding="UTF-8"?><plist version="1.0"><dict>'
            .'<key>CFBundleExecutable</key><string>Tonregal</string><key>CFBundlePackageType</key><string>APPL</string><key>LSUIElement</key><true/>'
            .'<key>CFBundleIdentifier</key><string>test.tonregal</string><key>CFBundleShortVersionString</key><string>'.$version.'</string></dict></plist>');
        exec('/usr/bin/codesign --force --sign - '.escapeshellarg($path).' 2>&1');

        return $path;
    }

    /**
     * @param  resource  $running
     */
    private function runScript($running, string $app, string $zip, string $sum, string $version): int
    {
        $script = proc_open(['/bin/sh', resource_path('update-einspielen.sh'), (string) proc_get_status($running)['pid'], $app, 'file://'.$zip, $sum, $version, 'test.tonregal', $this->base.'/stand'], [], $pipes);

        // Wie im echten Leben holt jemand das beendete Programm ab.
        while (($status = proc_get_status($script))['running']) {
            proc_get_status($running);
            usleep(50_000);
        }

        return $status['exitcode'];
    }

    private function versionOf(string $app): string
    {
        return trim((string) shell_exec('/usr/libexec/PlistBuddy -c "Print :CFBundleShortVersionString" '.escapeshellarg($app.'/Contents/Info.plist')));
    }
}
