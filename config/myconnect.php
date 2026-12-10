<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default Business Timezone
    |--------------------------------------------------------------------------
    |
    | Fallback timezone used when computing daily/weekly/monthly workspace
    | boundaries if a user's branch does not specify one.
    |
    */
    'business_timezone' => env('APP_BUSINESS_TIMEZONE', 'Asia/Kolkata'),

    /*
    |--------------------------------------------------------------------------
    | Internal Web Demo Entry Point (B7)
    |--------------------------------------------------------------------------
    |
    | Strictly disabled in production regardless of env configuration. Enable
    | temporarily in local/testing to demonstrate cross-client 409 blocking.
    |
    */
    'web_demo_enabled' => filter_var(env('MYCONNECT_WEB_DEMO_ENABLED', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Secure Call Recordings & Private Storage (B11)
    |--------------------------------------------------------------------------
    |
    | Recordings stay disabled until PLIVO_RECORDING_ENABLED=true and explicit
    | organizational consent (PLIVO_RECORDING_CONSENT_CONFIRMED=true) are set.
    |
    */
    'recordings' => [
        'disk' => env('RECORDINGS_DISK', 's3'),
        'url_ttl_minutes' => max(1, min(15, (int) env('RECORDINGS_URL_TTL_MINUTES', 5))),
        'max_bytes' => max(1024, (int) env('RECORDINGS_MAX_BYTES', 52428800)),
        'download_connect_timeout' => (int) env('RECORDINGS_CONNECT_TIMEOUT', 5),
        'download_timeout' => (int) env('RECORDINGS_DOWNLOAD_TIMEOUT', 30),
        'allowed_hosts' => ($hosts = env('PLIVO_RECORDING_ALLOWED_HOSTS', 'media.plivo.com,recordings.plivo.com,s3.amazonaws.com')) !== null
            ? array_values(array_filter(array_map(static fn (string $h): string => strtolower(trim($h)), explode(',', (string) $hosts))))
            : [],
        'retention_days' => ($ret = env('RECORDINGS_RETENTION_DAYS')) !== null && is_numeric($ret) && (int) $ret > 0
            ? (int) $ret
            : null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Trusted Reverse Proxies
    |--------------------------------------------------------------------------
    |
    | Comma-separated proxy IPs or CIDRs trusted for forwarded protocol/host
    | headers. Leave null when behind an unknown edge to prevent spoofing.
    |
    */
    'trusted_proxies' => ($proxies = env('APP_TRUSTED_PROXIES')) !== null && trim((string) $proxies) !== ''
        ? array_values(array_filter(array_map('trim', explode(',', (string) $proxies))))
        : null,

    /*
    |--------------------------------------------------------------------------
    | Demo Seeder Phone Placeholders
    |--------------------------------------------------------------------------
    |
    | Registered phone numbers for seeded demo employees. Override in .env
    | with designated Plivo-verified test numbers when testing live calls.
    |
    */
    'demo_phones' => [
        'super_admin' => env('DEMO_SUPER_ADMIN_PHONE', '+919000000001'),
        'branch_admin_1' => env('DEMO_BRANCH_ADMIN_1_PHONE', '+919000000100'),
        'team_leader_1' => env('DEMO_TEAM_LEADER_1_PHONE', '+919000000110'),
        '101' => env('DEMO_EMPLOYEE_101_PHONE', '+919000000101'),
        '102' => env('DEMO_EMPLOYEE_102_PHONE', '+919000000102'),
        'branch_admin_2' => env('DEMO_BRANCH_ADMIN_2_PHONE', '+919000000200'),
        'team_leader_2' => env('DEMO_TEAM_LEADER_2_PHONE', '+919000000210'),
        '201' => env('DEMO_EMPLOYEE_201_PHONE', '+919000000201'),
        '202' => env('DEMO_EMPLOYEE_202_PHONE', '+919000000202'),
    ],
];
