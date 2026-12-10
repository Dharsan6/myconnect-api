<?php

use App\Http\Controllers\Api\V1\ActivityController;
use App\Http\Controllers\Api\V1\Admin\RecordingController as AdminRecordingController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CallController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerInteractionController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\FollowUpController;
use App\Http\Controllers\Api\V1\LeadController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\TodayController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', function () {
        return response()->json([
            'status' => 'ok',
        ]);
    });

    Route::prefix('auth')->group(function (): void {
        Route::post('/activate', [AuthController::class, 'activate'])
            ->middleware('throttle:auth');
        Route::post('/login', [AuthController::class, 'login'])
            ->middleware('throttle:auth');
        Route::post('/logout', [AuthController::class, 'logout'])
            ->middleware('auth:sanctum');
    });

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [ProfileController::class, 'show']);
        Route::patch('/me/availability', [ProfileController::class, 'updateAvailability']);
        Route::get('/me/today', [TodayController::class, 'show']);
        Route::get('/me/activity', [ActivityController::class, 'show']);

        Route::post('/me/devices', [DeviceTokenController::class, 'store']);
        Route::delete('/me/devices', [DeviceTokenController::class, 'destroy']);

        Route::get('/leads', [LeadController::class, 'index']);
        Route::get('/leads/{lead}', [LeadController::class, 'show'])->whereNumber('lead');

        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->whereNumber('customer');
        Route::get('/customers/{customer}/interactions', [CustomerInteractionController::class, 'index'])->whereNumber('customer');

        Route::get('/follow-ups', [FollowUpController::class, 'index']);
        Route::patch('/follow-ups/{followUp}', [FollowUpController::class, 'update'])->whereNumber('followUp');

        Route::post('/calls', [CallController::class, 'store'])
            ->middleware('throttle:calls');
        Route::get('/calls', [CallController::class, 'index']);
        Route::get('/calls/{call}', [CallController::class, 'show'])->whereNumber('call');
        Route::put('/calls/{call}/disposition', [CallController::class, 'saveDisposition'])->whereNumber('call');

        Route::get('/admin/calls/{call}/recording', [AdminRecordingController::class, 'show'])
            ->whereNumber('call');
    });
});
