<?php

use App\Http\Controllers\HubSpotReceiverController;
use App\Http\Controllers\IndexController;
use App\Http\Controllers\MetaReceiverController;
use App\Http\Controllers\OAuthIntegrationController;
use App\Http\Controllers\ReceiverController;
use App\Http\Controllers\Runner\RunnerEnrollController;
use App\Http\Controllers\Runner\RunnerMachineController;
use App\Http\Middleware\AuthenticateRunnerMachine;
use Illuminate\Support\Facades\Route;
use Spatie\Health\Http\Controllers\HealthCheckJsonResultsController;
use Spatie\Health\Http\Controllers\SimpleHealthCheckController;

Route::get('/', [IndexController::class, 'index']);
Route::post('/receiver/meta', [MetaReceiverController::class, 'storeMeta']);
Route::get('/receiver/meta', [MetaReceiverController::class, 'verifyMeta']);
Route::post('/receiver/hubspot', [HubSpotReceiverController::class, 'store']);
Route::post('/receiver/{uuid}', [ReceiverController::class, 'store']);
Route::get('/receiver/{uuid}', [ReceiverController::class, 'verify']);
Route::post('/runner/enroll', RunnerEnrollController::class);
Route::middleware(AuthenticateRunnerMachine::class)->prefix('runner')->group(function () {
    Route::post('/hello', [RunnerMachineController::class, 'hello']);
    Route::post('/heartbeat', [RunnerMachineController::class, 'heartbeat']);
    Route::get('/commands', [RunnerMachineController::class, 'commands']);
    Route::get('/readiness', [RunnerMachineController::class, 'readiness']);
    Route::post('/results/{id}', [RunnerMachineController::class, 'result']);
    Route::post('/results/{id}/chunks', [RunnerMachineController::class, 'chunk']);
    Route::post('/subscriptions/{id}/events', [RunnerMachineController::class, 'subscriptionEvents']);
    Route::post('/broadcasting/auth', [RunnerMachineController::class, 'broadcastingAuth']);
});
Route::get('/oauth/callback', [OAuthIntegrationController::class, 'callbackByState']);
Route::get('/oauth/{uuid}', [OAuthIntegrationController::class, 'auth']);
Route::get('/oauth/{uuid}/callback', [OAuthIntegrationController::class, 'callback']);
Route::get('/status', SimpleHealthCheckController::class);
Route::middleware('auth')->get('/status/health', HealthCheckJsonResultsController::class);
