<?php

$origins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost,http://127.0.0.1')),
)));

return [
    // The mobile bearer-token API does not need CORS. These paths are deliberately
    // limited to browser clients and Reverb's bearer-token channel authorizer.
    'paths' => ['api/*', 'broadcasting/auth'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    // Never default to a wildcard: browser origins must be selected per environment.
    'allowed_origins' => $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With', 'X-Request-Id'],

    'exposed_headers' => ['Retry-After', 'X-Request-Id'],

    'max_age' => 600,

    'supports_credentials' => false,
];
