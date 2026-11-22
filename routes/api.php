<?php

use App\Http\Controllers\Api\AgentReportController;
use App\Http\Controllers\Api\PairingController;
use Illuminate\Support\Facades\Route;

Route::post('/agent/report', AgentReportController::class)->name('agent.report');

Route::post('/pair/start', [PairingController::class, 'start'])->name('pair.start');
Route::post('/pair/poll', [PairingController::class, 'poll'])->name('pair.poll');
