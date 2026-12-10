<?php

declare(strict_types=1);

/**
 * Idempotent Plivo Voice Application & DID validation/configuration helper for MY CONNECT.
 * Uses installed `plivo/plivo-php` inside the app container.
 *
 * Modes:
 *   --check-local-config   Validate local Plivo env/config completeness without network calls.
 *   --verify-only          Validate credentials against Plivo Account API & check DIDs read-only.
 *   --sync-voice-app       Idempotently create or update "MY CONNECT Inbound" Voice App and bind PLIVO_INBOUND_NUMBER.
 */

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Plivo\Exceptions\PlivoRestException;
use Plivo\RestClient;

$mode = $argv[1] ?? '--check-local-config';
$allowedModes = ['--check-local-config', '--verify-only', '--sync-voice-app'];
if (! in_array($mode, $allowedModes, true)) {
    fwrite(STDERR, "Usage: php scripts/configure-plivo-voice-app.php [--check-local-config | --verify-only | --sync-voice-app]\n");
    exit(1);
}

$maskPhone = static function (?string $phone): string {
    if ($phone === null || $phone === '') {
        return '<unset>';
    }
    $len = strlen($phone);
    if ($len < 6) {
        return '***';
    }

    return substr($phone, 0, 5).'***'.substr($phone, -3);
};

$isE164 = static fn (?string $phone): bool => $phone !== null && preg_match('/^\+[1-9][0-9]{7,14}$/', $phone) === 1;

$authId = trim((string) config('services.plivo.auth_id', ''));
$authToken = trim((string) config('services.plivo.auth_token', ''));
$inboundNumber = trim((string) config('services.plivo.inbound_number', ''));
$outboundNumber = trim((string) config('services.plivo.outbound_number', ''));
$webhookBaseUrl = rtrim(trim((string) config('services.plivo.webhook_base_url', '')), '/');
$liveEnabled = (bool) config('services.plivo.live_enabled', false);

$issues = [];
if ($authId === '') {
    $issues[] = 'PLIVO_AUTH_ID is empty';
}
if ($authToken === '') {
    $issues[] = 'PLIVO_AUTH_TOKEN is empty';
}
if (! $isE164($inboundNumber)) {
    $issues[] = 'PLIVO_INBOUND_NUMBER is missing or not valid E.164';
}
if (! $isE164($outboundNumber)) {
    $issues[] = 'PLIVO_OUTBOUND_NUMBER is missing or not valid E.164';
}
if ($webhookBaseUrl === '' || ! str_starts_with($webhookBaseUrl, 'https://')) {
    $issues[] = 'PLIVO_WEBHOOK_BASE_URL must be an https:// URL before live Plivo sync/calling';
}

echo "[INFO] Plivo local summary:\n";
echo '       PLIVO_LIVE_ENABLED='.($liveEnabled ? 'true' : 'false')."\n";
echo '       PLIVO_AUTH_ID='.($authId !== '' ? 'SET(len='.strlen($authId).')' : 'EMPTY')."\n";
echo '       PLIVO_AUTH_TOKEN='.($authToken !== '' ? 'SET(len='.strlen($authToken).')' : 'EMPTY')."\n";
echo '       PLIVO_INBOUND_NUMBER='.$maskPhone($inboundNumber)."\n";
echo '       PLIVO_OUTBOUND_NUMBER='.$maskPhone($outboundNumber)."\n";
echo '       PLIVO_WEBHOOK_BASE_URL='.($webhookBaseUrl !== '' ? $webhookBaseUrl : '<unset>')."\n";

if ($mode === '--check-local-config') {
    if ($issues !== []) {
        echo "[WARN] Pending Plivo configuration items:\n";
        foreach ($issues as $issue) {
            echo "       - {$issue}\n";
        }
        exit(2);
    }
    echo "[OK]   All required Plivo configuration placeholders are populated and valid.\n";
    exit(0);
}

if ($authId === '' || $authToken === '') {
    fwrite(STDERR, "[ERR]  Cannot verify Plivo API: PLIVO_AUTH_ID and PLIVO_AUTH_TOKEN must both be set.\n");
    exit(1);
}

try {
    $client = new RestClient($authId, $authToken, [
        'timeout' => max(5, (int) config('services.plivo.request_timeout', 10)),
        'connect_timeout' => max(2, (int) config('services.plivo.connect_timeout', 5)),
    ]);

    $account = $client->account->get();
    $accountType = (string) ($account->properties['accountType'] ?? 'unknown');
    echo "[OK]   Verified Plivo API credentials (account_type={$accountType}).\n";

    $digitsInbound = ltrim($inboundNumber, '+');
    $digitsOutbound = ltrim($outboundNumber, '+');

    if ($digitsInbound !== '') {
        try {
            $numObj = $client->number->get($digitsInbound);
            echo '[OK]   Inbound number verified on Plivo account ('.$maskPhone($inboundNumber).', voice_enabled='.json_encode($numObj->voiceEnabled ?? null).").\n";
        } catch (PlivoRestException $e) {
            echo '[WARN] Inbound number '.$maskPhone($inboundNumber).' lookup returned: '.$e->getMessage()." (never purchases numbers automatically).\n";
        }
    }

    if ($digitsOutbound !== '' && $digitsOutbound !== $digitsInbound) {
        try {
            $outObj = $client->number->get($digitsOutbound);
            echo '[OK]   Outbound number verified on Plivo account ('.$maskPhone($outboundNumber).', voice_enabled='.json_encode($outObj->voiceEnabled ?? null).").\n";
        } catch (PlivoRestException $e) {
            echo '[WARN] Outbound number '.$maskPhone($outboundNumber).' lookup returned: '.$e->getMessage()." (if using a trial Verified Caller ID, verify in Plivo Console Sandbox).\n";
        }
    }

    $appName = 'MY CONNECT Inbound';
    $answerUrl = $webhookBaseUrl.'/webhooks/plivo/inbound/answer';
    $hangupUrl = $webhookBaseUrl.'/webhooks/plivo/inbound/hangup';

    if ($mode === '--verify-only') {
        $apps = $client->application->getList(['limit' => 20, 'offset' => 0]);
        $matched = null;
        foreach ($apps->get() as $existingApp) {
            if (($existingApp->appName ?? '') === $appName) {
                $matched = $existingApp;
                break;
            }
        }
        if ($matched === null) {
            echo "[INFO] Voice Application '{$appName}' does not exist yet on this Plivo account.\n";
        } else {
            echo "[OK]   Found Voice Application '{$appName}' (app_id={$matched->appId}, answer_url={$matched->answerUrl}, hangup_url={$matched->hangupUrl}).\n";
        }
        exit(0);
    }

    // --sync-voice-app mode
    if ($webhookBaseUrl === '' || ! str_starts_with($webhookBaseUrl, 'https://')) {
        fwrite(STDERR, "[ERR]  Cannot configure Plivo Voice Application without an https:// PLIVO_WEBHOOK_BASE_URL.\n");
        exit(1);
    }

    $matchedApp = null;
    $offset = 0;
    do {
        $list = $client->application->getList(['limit' => 20, 'offset' => $offset]);
        $items = $list->get();
        foreach ($items as $existingApp) {
            if (($existingApp->appName ?? '') === $appName) {
                $matchedApp = $existingApp;
                break 2;
            }
        }
        $offset += 20;
    } while (count($items) === 20);

    if ($matchedApp === null) {
        $created = $client->application->create($appName, [
            'answer_url' => $answerUrl,
            'answer_method' => 'POST',
            'hangup_url' => $hangupUrl,
            'hangup_method' => 'POST',
        ]);
        $appId = (string) $created->getAppId();
        echo "[OK]   Created Plivo Voice Application '{$appName}' (app_id={$appId}).\n";
    } else {
        $appId = (string) $matchedApp->appId;
        if (
            ($matchedApp->answerUrl ?? '') === $answerUrl
            && strtoupper((string) ($matchedApp->answerMethod ?? '')) === 'POST'
            && ($matchedApp->hangupUrl ?? '') === $hangupUrl
            && strtoupper((string) ($matchedApp->hangupMethod ?? '')) === 'POST'
        ) {
            echo "[OK]   Plivo Voice Application '{$appName}' (app_id={$appId}) already matches target webhooks (idempotent no-op).\n";
        } else {
            $client->application->update($appId, [
                'answer_url' => $answerUrl,
                'answer_method' => 'POST',
                'hangup_url' => $hangupUrl,
                'hangup_method' => 'POST',
            ]);
            echo "[OK]   Updated Plivo Voice Application '{$appName}' (app_id={$appId}) with current HTTPS webhooks.\n";
        }
    }

    if ($digitsInbound !== '') {
        $numberDetails = $client->number->get($digitsInbound);
        $expectedAppFragment = "/Application/{$appId}/";
        $currentBinding = (string) ($numberDetails->application ?? '');
        if ($currentBinding !== '' && str_contains($currentBinding, $expectedAppFragment)) {
            echo '[OK]   Inbound DID '.$maskPhone($inboundNumber)." is already attached to app_id={$appId}.\n";
        } else {
            $client->number->update($digitsInbound, ['app_id' => $appId]);
            echo '[OK]   Attached Inbound DID '.$maskPhone($inboundNumber)." to Voice Application app_id={$appId}.\n";
        }
    } else {
        echo "[WARN] Skipped DID binding because PLIVO_INBOUND_NUMBER is empty.\n";
    }
} catch (PlivoRestException $e) {
    fwrite(STDERR, "[ERR]  Plivo API request failed (HTTP status/error from Plivo): {$e->getMessage()}\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, "[ERR]  Unexpected error communicating with Plivo: {$e->getMessage()}\n");
    exit(1);
}
