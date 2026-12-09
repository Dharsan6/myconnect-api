<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;

it('formats NOT_FOUND, FORBIDDEN, and SERVER_ERROR using the contract error envelope without leaking details', function () {
    // Unknown API endpoint -> 404 NOT_FOUND
    $this->getJson('/api/v1/non-existent-endpoint')
        ->assertStatus(404)
        ->assertExactJson([
            'error' => [
                'code' => 'NOT_FOUND',
                'message' => 'Resource not found.',
            ],
        ]);

    // Test-only ephemeral routes to exercise centralized 403 and 500 rendering
    Route::middleware('api')->prefix('api/v1')->group(function () {
        Route::get('/_test/forbidden', fn () => throw new AuthorizationException('Forbidden'));
        Route::get('/_test/server-error', fn () => throw new RuntimeException('Sensitive DB SQL password leak'));
    });

    $this->getJson('/api/v1/_test/forbidden')
        ->assertStatus(403)
        ->assertExactJson([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'This action is unauthorized.',
            ],
        ]);

    $serverError = $this->getJson('/api/v1/_test/server-error');
    $serverError->assertStatus(500)
        ->assertExactJson([
            'error' => [
                'code' => 'SERVER_ERROR',
                'message' => 'An unexpected server error occurred.',
            ],
        ]);

    expect($serverError->getContent())->not->toContain('Sensitive DB SQL password leak');
});
