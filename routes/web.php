<?php

use App\Models\Project;
use App\Support\LocalSetup;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::redirect('/', '/admin');

Route::get('/bounce/{project}', function (Project $project) {
    abort_if($project->bounce === null, 404);

    $path = rtrim((string) config('archive.root'), '/')
        .'/'.trim((string) config('archive.bounces'), '/')
        .'/'.$project->bounce;

    abort_unless(is_file($path), 404);

    return response()->file($path);
})->middleware('auth')->name('bounce');

/*
| Das eigenständige Programm legt Vorschaubilder im Benutzerordner ab, wohin
| public/storage nicht zeigt. Auf dem Server liefert der Webserver sie aus.
*/
Route::get('/vorschau/{path}', function (string $path) {
    abort_unless(LocalSetup::active() && ! str_contains($path, '..') && Storage::disk('public')->exists($path), 404);

    return Storage::disk('public')->response($path);
})->where('path', '.*')->middleware('auth')->name('preview');
