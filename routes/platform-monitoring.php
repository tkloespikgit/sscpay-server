<?php

use App\Http\Controllers\PlatformMonitorWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/platform-monitoring/hetrixtools/events', [PlatformMonitorWebhookController::class, 'hetrixTools'])
    ->middleware('throttle:60,1')->name('platform-monitoring.hetrixtools');

Route::post('/platform-monitoring/{monitor}', PlatformMonitorWebhookController::class)
    ->where('monitor', '[a-z:-]+')->middleware('throttle:60,1')->name('platform-monitoring.external');
