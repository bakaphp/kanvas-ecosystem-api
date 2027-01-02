<?php

use App\Http\Controllers\NotificationUnsubscribeController;
use Illuminate\Support\Facades\Route;

Route::get('/notifications/unsubscribe/{token}', [NotificationUnsubscribeController::class, 'show']);
Route::post('/notifications/unsubscribe/{token}', [NotificationUnsubscribeController::class, 'store']);
