<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class AgentReportController extends Controller
{
    /**
     * Nimmt entgegen, welche Projekte Logic auf einem Rechner gerade offen
     * hat, und führt die Sperren nach.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $device = $this->authenticate($request);
        $user = $device->user;

        $data = $request->validate([
            'open' => ['present', 'array'],
            'open.*' => ['string'],
            'syncthing_device' => ['nullable', 'string', 'max:64'],
            'archive_root' => ['nullable', 'string', 'max:1024'],
        ]);

        $open = $this->resolve($data['open']);
        $erkannt = $open->pluck('rel_path')->all();

        $übernommen = $this->claim($user, $open);
        $freigegeben = $this->release($user, $open);

        $device->forceFill(array_filter([
            'last_seen_at' => now(),
            'syncthing_device' => $data['syncthing_device'] ?? null,
        ]))->save();

        $wurzel = rtrim((string) config('archive.root'), '/');
        $gemeldeteWurzel = isset($data['archive_root'])
            ? rtrim($data['archive_root'], '/')
            : null;

        return response()->json([
            // Fürs Melden selbst
            'übernommen' => $übernommen,
            'freigegeben' => $freigegeben,

            // Diagnose: genug, damit eine Menüleiste etwas Sinnvolles anzeigt,
            // ohne weitere Abfragen.
            'gemeldet' => count($data['open']),
            'erkannt' => count($erkannt),
            'offen' => $erkannt,
            'unbekannt' => collect($data['open'])
                ->reject(fn (string $pfad): bool => in_array(
                    trim(Str::startsWith($pfad, $wurzel) ? Str::after($pfad, $wurzel) : $pfad, '/'),
                    $erkannt,
                    true
                ))
                ->values()
                ->all(),
            'gerät' => $device->name,
            'benutzer' => $user->name,
            'syncthing_bekannt' => filled($device->syncthing_device),
            'wurzel_passt' => $gemeldeteWurzel === null
                ? null
                : basename($gemeldeteWurzel) === basename($wurzel),
            'wurzel_server' => $wurzel,
        ]);
    }

    private function authenticate(Request $request): Device
    {
        $token = $request->bearerToken();

        abort_if(blank($token), 401, 'Kein Token.');

        $device = Device::findByToken($token);

        abort_if($device === null, 401, 'Token unbekannt.');

        // Damit der Verlauf den richtigen Namen trägt statt „unbekannt“.
        Auth::setUser($device->user);

        return $device;
    }

    /**
     * Wandelt die gemeldeten Pfade in Projekte um. Der Agent darf relativ
     * zur Archivwurzel melden oder absolut.
     *
     * @param  array<int, string>  $paths
     * @return Collection<int, Project>
     */
    private function resolve(array $paths): Collection
    {
        $root = rtrim((string) config('archive.root'), '/');

        $relative = collect($paths)
            ->map(fn (string $path): string => trim(Str::startsWith($path, $root)
                ? Str::after($path, $root)
                : $path, '/'))
            ->filter()
            ->unique()
            ->all();

        return $relative === []
            ? new Collection
            : Project::whereIn('rel_path', $relative)->get();
    }

    /**
     * @param  Collection<int, Project>  $open
     */
    private function claim(User $user, Collection $open): int
    {
        $count = 0;

        foreach ($open as $project) {
            if ($project->working_user_id === null) {
                $project->update([
                    'working_user_id' => $user->id,
                    'working_since' => now(),
                    'working_source' => 'agent',
                ]);
                $count++;

                continue;
            }

            if ($project->working_user_id !== $user->id) {
                $this->noteConflict($project, $user);
            }
        }

        return $count;
    }

    /**
     * Gibt frei, was der Agent selbst gesperrt hatte und was Logic nicht
     * mehr offen hat. Handgesetzte Sperren bleiben unangetastet.
     *
     * @param  Collection<int, Project>  $open
     */
    private function release(User $user, Collection $open): int
    {
        $stale = Project::where('working_user_id', $user->id)
            ->where('working_source', 'agent')
            ->whereNotIn('id', $open->pluck('id'))
            ->get();

        foreach ($stale as $project) {
            $project->update([
                'working_user_id' => null,
                'working_since' => null,
                'working_source' => null,
            ]);
        }

        return $stale->count();
    }

    /**
     * Jemand hat ein Projekt offen, das ein anderer gesperrt hat. Höchstens
     * ein Hinweis pro Stunde, sonst füllt sich der Verlauf.
     */
    private function noteConflict(Project $project, User $user): void
    {
        $recent = $project->activities()
            ->where('kind', 'conflict')
            ->where('created_at', '>', now()->subHour())
            ->exists();

        if ($recent) {
            return;
        }

        $project->activities()->create([
            'user_id' => $user->id,
            'kind' => 'conflict',
            'source' => 'agent',
            'meta' => ['holder' => $project->workingUser?->name],
        ]);
    }
}
