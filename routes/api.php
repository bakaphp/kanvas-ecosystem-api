<?php

use App\Http\Controllers\HubSpotReceiverController;
use App\Http\Controllers\IndexController;
use App\Http\Controllers\MetaReceiverController;
use App\Http\Controllers\OAuthIntegrationController;
use App\Http\Controllers\ReceiverController;
use App\Http\Controllers\RequestedCallStatusController;
use Illuminate\Support\Facades\Route;
use Kanvas\Intelligence\Agents\RequestedCalls\CallStatusUrl;
use Spatie\Health\Http\Controllers\HealthCheckJsonResultsController;
use Spatie\Health\Http\Controllers\SimpleHealthCheckController;

Route::get('/', [IndexController::class, 'index']);
Route::post('/receiver/meta', [MetaReceiverController::class, 'storeMeta']);
Route::get('/receiver/meta', [MetaReceiverController::class, 'verifyMeta']);
Route::post('/receiver/hubspot', [HubSpotReceiverController::class, 'store']);
Route::post('/receiver/{uuid}', [ReceiverController::class, 'store']);
Route::get('/receiver/{uuid}', [ReceiverController::class, 'verify']);
Route::post('/voice/requested-calls/{people}/{ref}/status/{signature}', [RequestedCallStatusController::class, 'store'])
    ->whereNumber('people')
    // The runtime posts every status of every requested call (about five a call) from shared egress.
    ->middleware('throttle:600,1')
    ->name(CallStatusUrl::ROUTE);
Route::get('/oauth/callback', [OAuthIntegrationController::class, 'callbackByState']);
Route::get('/oauth/{uuid}', [OAuthIntegrationController::class, 'auth']);
Route::get('/oauth/{uuid}/callback', [OAuthIntegrationController::class, 'callback']);
Route::get('/status', SimpleHealthCheckController::class);
Route::middleware('auth')->get('/status/health', HealthCheckJsonResultsController::class);
