<?php

declare(strict_types=1);

/**
 * Validates .env safety for B13 production/staging deployment without printing secret values.
 */
$envPath = $argv[1] ?? __DIR__.'/../.env';
if (! is_file($envPath)) {
    fwrite(STDERR, "[ERR] Environment file not found: {$envPath}\n");
    exit(1);
}

$vars = [];
foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $trimmed = trim($line);
    if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    $v = trim($v);
    if ((str_starts_with($v, '"') && str_ends_with($v, '"')) || (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
        $v = substr($v, 1, -1);
    }
    $vars[trim($k)] = $v;
}

$errors = [];
$warnings = [];

$appEnv = strtolower($vars['APP_ENV'] ?? 'local');
if ($appEnv !== 'production' && $appEnv !== 'staging') {
    $errors[] = "APP_ENV must be 'production' or 'staging' (found '{$appEnv}').";
}

$appDebug = strtolower($vars['APP_DEBUG'] ?? 'true');
if (! in_array($appDebug, ['false', '0', ''], true)) {
    $errors[] = 'APP_DEBUG must be false in staging/production.';
}

if (trim($vars['APP_KEY'] ?? '') === '') {
    $errors[] = 'APP_KEY must be generated cleanly.';
}

$appUrl = $vars['APP_URL'] ?? '';
if (! str_starts_with(strtolower($appUrl), 'https://')) {
    $errors[] = 'APP_URL must begin with https:// in staging/production.';
}

if (in_array(strtolower($vars['MYCONNECT_WEB_DEMO_ENABLED'] ?? 'false'), ['true', '1', 'yes'], true)) {
    $errors[] = 'MYCONNECT_WEB_DEMO_ENABLED must remain false in staging/production.';
}

$dbPass = $vars['DB_PASSWORD'] ?? '';
if ($dbPass === '' || $dbPass === 'secret' || str_starts_with($dbPass, 'CHANGE_ME')) {
    $errors[] = 'DB_PASSWORD must be replaced with a non-default strong secret.';
}

$dbRootPass = $vars['DB_ROOT_PASSWORD'] ?? '';
if ($dbRootPass === '' || $dbRootPass === 'secret' || str_starts_with($dbRootPass, 'CHANGE_ME')) {
    $errors[] = 'DB_ROOT_PASSWORD must be replaced with a non-default strong secret.';
}

$redisPass = $vars['REDIS_PASSWORD'] ?? '';
if ($redisPass === '' || strtolower($redisPass) === 'null' || $redisPass === 'secret' || str_starts_with($redisPass, 'CHANGE_ME')) {
    $errors[] = 'REDIS_PASSWORD must be replaced with a non-default strong secret.';
}

$reverbSecret = $vars['REVERB_APP_SECRET'] ?? '';
if ($reverbSecret === '' || str_contains($reverbSecret, 'local-') || str_starts_with($reverbSecret, 'CHANGE_ME')) {
    $errors[] = 'REVERB_APP_SECRET must be replaced with a unique production secret.';
}

if (($vars['AWS_DEFAULT_REGION'] ?? '') !== 'ap-south-1') {
    $warnings[] = 'AWS_DEFAULT_REGION is not ap-south-1 (Mumbai).';
}

if (strtolower($vars['PLIVO_LIVE_ENABLED'] ?? 'false') !== 'true') {
    $warnings[] = 'PLIVO_LIVE_ENABLED=false (live PSTN calling remains off until verified).';
}

if (strtolower($vars['FIREBASE_LIVE_ENABLED'] ?? 'false') !== 'true') {
    $warnings[] = 'FIREBASE_LIVE_ENABLED=false (live FCM push remains off until verified).';
}

foreach ($warnings as $w) {
    fwrite(STDOUT, "[WARN] {$w}\n");
}

if ($errors !== []) {
    foreach ($errors as $e) {
        fwrite(STDERR, "[ERR]  {$e}\n");
    }
    exit(1);
}

fwrite(STDOUT, "[OK]   Production environment safety validation passed.\n");
exit(0);
