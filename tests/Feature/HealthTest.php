<?php

use Illuminate\Support\Facades\Artisan;

it('returns ok from the unauthenticated health endpoint', function () {
    $response = $this->getJson('/api/v1/health');

    $response->assertOk()
        ->assertExactJson([
            'status' => 'ok',
        ]);
});

it('validates the shared OpenAPI contract with Spectator', function () {
    $exitCode = Artisan::call('spectator:validate', [
        '--spec' => 'openapi.yaml',
    ]);

    expect($exitCode)->toBe(0);
});
