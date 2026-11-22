<?php

use App\Models\Project;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::get('/bounce/{project}', function (Project $project) {
    abort_if($project->bounce === null, 404);

    $path = rtrim((string) config('archive.root'), '/')
        .'/'.trim((string) config('archive.bounces'), '/')
        .'/'.$project->bounce;

    abort_unless(is_file($path), 404);

    return response()->file($path);
})->middleware('auth')->name('bounce');
