<?php

use App\Http\Controllers\Internal\WebDemoCallController;
use App\Http\Middleware\EnsureWebDemoEnabled;
use Illuminate\Support\Facades\Route;

Route::prefix('internal/web')
    ->middleware([EnsureWebDemoEnabled::class, 'auth:sanctum'])
    ->group(function (): void {
        Route::post('/calls', [WebDemoCallController::class, 'store'])
            ->middleware('throttle:calls')
            ->name('internal.web.calls.store');
    });
