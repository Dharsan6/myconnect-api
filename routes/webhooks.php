<?php

use App\Http\Controllers\Webhooks\PlivoInboundWebhookController;
use App\Http\Controllers\Webhooks\PlivoOutboundWebhookController;
use App\Http\Controllers\Webhooks\PlivoRecordingWebhookController;
use App\Http\Middleware\VerifyPlivoSignature;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/plivo/recording', PlivoRecordingWebhookController::class)
    ->middleware([VerifyPlivoSignature::class])
    ->name('webhooks.plivo.recording');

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

Route::prefix('webhooks/plivo/inbound')
    ->middleware([VerifyPlivoSignature::class])
    ->group(function (): void {
        Route::match(['GET', 'POST'], '/answer', [PlivoInboundWebhookController::class, 'answer'])
            ->name('webhooks.plivo.inbound.answer');
        Route::match(['GET', 'POST'], '/extension', [PlivoInboundWebhookController::class, 'extension'])
            ->name('webhooks.plivo.inbound.extension');
        Route::post('/dial-result', [PlivoInboundWebhookController::class, 'dialResult'])
            ->name('webhooks.plivo.inbound.dial_result');
        Route::post('/dial-callback', [PlivoInboundWebhookController::class, 'dialCallback'])
            ->name('webhooks.plivo.inbound.dial_callback');
        Route::post('/hangup', [PlivoInboundWebhookController::class, 'hangup'])
            ->name('webhooks.plivo.inbound.hangup');
    });
