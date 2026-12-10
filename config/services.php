<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'plivo' => [
        'live_enabled' => filter_var(env('PLIVO_LIVE_ENABLED', false), FILTER_VALIDATE_BOOL),
        'auth_id' => env('PLIVO_AUTH_ID'),
        'auth_token' => env('PLIVO_AUTH_TOKEN'),
        'inbound_number' => env('PLIVO_INBOUND_NUMBER'),
        'outbound_number' => env('PLIVO_OUTBOUND_NUMBER'),
        'webhook_base_url' => env('PLIVO_WEBHOOK_BASE_URL'),
        'connect_timeout' => (int) env('PLIVO_CONNECT_TIMEOUT', 5),
        'request_timeout' => (int) env('PLIVO_REQUEST_TIMEOUT', 10),
        'ring_timeout' => (int) env('PLIVO_RING_TIMEOUT', 30),
        'dial_timeout' => (int) env('PLIVO_DIAL_TIMEOUT', 30),
        'dial_time_limit' => (int) env('PLIVO_DIAL_TIME_LIMIT', 3600),
        'inbound_ivr_max_retries' => (int) env('PLIVO_INBOUND_IVR_RETRIES', 2),
        'inbound_dial_timeout' => (int) env('PLIVO_INBOUND_DIAL_TIMEOUT', 25),
        'recording_enabled' => filter_var(env('PLIVO_RECORDING_ENABLED', false), FILTER_VALIDATE_BOOL),
        'recording_consent_confirmed' => filter_var(env('PLIVO_RECORDING_CONSENT_CONFIRMED', false), FILTER_VALIDATE_BOOL),
        'recording_format' => strtolower((string) env('PLIVO_RECORDING_FORMAT', 'mp3')) === 'wav' ? 'wav' : 'mp3',
    ],

    'firebase' => [
        'live_enabled' => filter_var(env('FIREBASE_LIVE_ENABLED', false), FILTER_VALIDATE_BOOL),
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

];
