<?php

use App\Http\Controllers\Webhooks\PlivoOutboundWebhookController;
use App\Http\Middleware\VerifyPlivoSignature;
use Illuminate\Support\Facades\Route;

Route::prefix('webhooks/plivo/outbound')
    ->middleware([VerifyPlivoSignature::class])
    ->group(function (): void {
        Route::match(['GET', 'POST'], '/answer', [PlivoOutboundWebhookController::class, 'answer'])
            ->name('webhooks.plivo.outbound.answer');
        Route::post('/ring', [PlivoOutboundWebhookController::class, 'ring'])
            ->name('webhooks.plivo.outbound.ring');
        Route::post('/hangup', [PlivoOutboundWebhookController::class, 'hangup'])
            ->name('webhooks.plivo.outbound.hangup');
        Route::post('/dial-callback', [PlivoOutboundWebhookController::class, 'dialCallback'])
            ->name('webhooks.plivo.outbound.dial_callback');
        Route::post('/dial-action', [PlivoOutboundWebhookController::class, 'dialAction'])
            ->name('webhooks.plivo.outbound.dial_action');
    });
