<?php

declare(strict_types=1);

use App\Enums\LeadStatus;
use App\Http\Middleware\VerifyPlivoSignature;
use App\Jobs\ProcessPlivoWebhookEvent;
use App\Jobs\StartPlivoCall;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\Scopes\BranchScope;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Telephony\PlivoV3SignatureValidator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$console = $app->make(ConsoleKernel::class);
$console->bootstrap();
$http = $app->make(HttpKernel::class);

$suffix = Str::lower(Str::random(6));
$branch = null;
$team = null;
$employee = null;
$customer = null;
$lead = null;
$webhookKeys = [];
$exitCode = 0;

$assertTrue = static function (bool $cond, string $message): void {
    if (! $cond) {
        throw new RuntimeException($message);
    }
};

$jsonRequest = static function (string $method, string $uri, array $body = [], ?string $token = null) use ($app, $http): array {
    $app->make('auth')->forgetGuards();
    $headers = [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
    ];
    if ($token !== null) {
        $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }
    $req = Request::create(
        $uri,
        $method,
        [],
        [],
        [],
        $headers,
        $body === [] ? null : json_encode($body, JSON_THROW_ON_ERROR),
    );
    $res = $http->handle($req);
    $http->terminate($req, $res);

    return [
        'status' => $res->getStatusCode(),
        'json' => json_decode((string) $res->getContent(), true) ?? [],
        'raw' => (string) $res->getContent(),
        'headers' => $res->headers,
    ];
};

$signedWebhook = static function (string $uri, array $params) use ($app, $http): array {
    $nonce = 'demo-all-'.Str::random(8);
    $sig = $app->make(PlivoV3SignatureValidator::class)->computeSignature(
        'POST',
        'https://demo.myconnect.local'.$uri,
        $nonce,
        'demo-all-plivo-secret',
        $params,
    );
    $req = Request::create($uri, 'POST', $params, [], [], [
        'HTTP_X_PLIVO_SIGNATURE_V3' => $sig,
        'HTTP_X_PLIVO_SIGNATURE_V3_NONCE' => $nonce,
        'HTTP_ACCEPT' => 'application/xml, application/json',
    ]);
    $res = $http->handle($req);
    $http->terminate($req, $res);

    return [
        'status' => $res->getStatusCode(),
        'body' => (string) $res->getContent(),
    ];
};

$drainWebhookQueue = static function (string $uniqueKeyPrefix) use (&$webhookKeys): void {
    $webhookKeys[] = $uniqueKeyPrefix;
    $events = WebhookEvent::query()
        ->where('unique_key', 'like', $uniqueKeyPrefix.'%')
        ->whereNull('processed_at')
        ->orderBy('id')
        ->get();

    foreach ($events as $event) {
        ProcessPlivoWebhookEvent::dispatchSync($event->id);
    }
};

try {
    config([
        'services.plivo.live_enabled' => false,
        'services.plivo.auth_token' => 'demo-all-plivo-secret',
        'services.plivo.inbound_number' => '+918099900010',
        'services.plivo.outbound_number' => '+918099900020',
        'services.plivo.webhook_base_url' => 'https://demo.myconnect.local',
        'services.firebase.live_enabled' => false,
        'myconnect.web_demo_enabled' => true,
        'broadcasting.default' => 'null',
        'queue.default' => 'sync',
    ]);
    // Clear rate limit cache keys cleanly inside process if needed; only synthetic user runs once.

    $branch = Branch::query()->create([
        'name' => 'Demo All Branch '.$suffix,
        'code' => 'DA'.strtoupper(substr($suffix, 0, 5)),
        'city' => 'Bengaluru',
        'timezone' => 'Asia/Kolkata',
        'is_active' => true,
    ]);
    $team = Team::query()->create([
        'branch_id' => $branch->id,
        'name' => 'Demo All Team '.$suffix,
    ]);

    // 1. Create employee via B12 demo:create-employee & extract activation code
    $empEmail = "demo.all.{$suffix}@myconnect.test";
    $empPhone = '+919700'.random_int(100000, 999999);
    $exit = Artisan::call('demo:create-employee', [
        'branchId' => $branch->id,
        'name' => 'Demo All Telecaller',
        'phone' => $empPhone,
        '--team' => $team->id,
        '--email' => $empEmail,
    ]);
    $assertTrue($exit === 0, 'demo:create-employee failed');
    $tableOut = Artisan::output();
    if (! preg_match('/\|\s*([A-Z0-9]{8})\s*\|/', $tableOut, $m)) {
        throw new RuntimeException('Could not parse activation code from demo:create-employee');
    }
    $activationCode = $m[1];
    $employee = User::query()->where('email', $empEmail)->firstOrFail();

    $password = 'DemoPass@'.Str::random(6);
    $actRes = $jsonRequest('POST', '/api/v1/auth/activate', [
        'employee_identifier' => $employee->employee_code,
        'activation_code' => $activationCode,
        'password' => $password,
        'password_confirmation' => $password,
        'device_name' => 'Demo-Pixel-8',
    ]);
    $assertTrue($actRes['status'] === 200 && isset($actRes['json']['token']), 'Activation failed: '.$actRes['raw']);

    $loginRes = $jsonRequest('POST', '/api/v1/auth/login', [
        'employee_identifier' => $employee->email,
        'password' => $password,
        'device_name' => 'Demo-Pixel-8-Login',
    ]);
    $assertTrue($loginRes['status'] === 200 && isset($loginRes['json']['token']), 'Login failed: '.$loginRes['raw']);
    $token = (string) $loginRes['json']['token'];
    echo "[1/12] Activation + Login passed (extension={$employee->extension}).\n";

    // 2. Profile, availability & FCM device registration
    $meRes = $jsonRequest('GET', '/api/v1/me', [], $token);
    $assertTrue($meRes['status'] === 200 && $meRes['json']['extension'] === $employee->extension, 'GET /me failed');
    $availRes = $jsonRequest('PATCH', '/api/v1/me/availability', ['availability' => 'available'], $token);
    $assertTrue($availRes['status'] === 200 && $availRes['json']['availability'] === 'available', 'PATCH availability failed');
    $devRes = $jsonRequest('POST', '/api/v1/me/devices', [
        'fcm_token' => 'demo-all-fcm-token-'.$suffix,
        'platform' => 'android',
    ], $token);
    $assertTrue(in_array($devRes['status'], [200, 201, 204], true), 'Device registration failed ('.$devRes['status'].'): '.$devRes['raw']);
    echo "[2/12] Profile, availability & FCM device token registration passed.\n";

    // 3. Lead assignment via B12 demo:assign-lead & GET /leads + GET /me/today
    $customerPhone = '+919800'.random_int(100000, 999999);
    $customer = BranchScope::withoutBranchScope(fn () => Customer::query()->create([
        'branch_id' => $branch->id,
        'name' => 'Demo Prospect '.$suffix,
        'phone' => $customerPhone,
        'email' => "prospect.{$suffix}@example.invalid",
        'city' => 'Bengaluru',
    ]));
    $lead = BranchScope::withoutBranchScope(fn () => Lead::query()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'assigned_to' => null,
        'status' => LeadStatus::New,
        'next_action' => 'Demo call outreach',
        'next_action_at' => CarbonImmutable::now('UTC')->addHour(),
    ]));

    $assertTrue(Artisan::call('demo:assign-lead', ['leadId' => $lead->id, 'userId' => $employee->id]) === 0, 'demo:assign-lead failed');
    $leadsRes = $jsonRequest('GET', '/api/v1/leads', [], $token);
    $assertTrue($leadsRes['status'] === 200 && count($leadsRes['json']['data'] ?? []) === 1, 'GET /leads failed');
    $todayRes = $jsonRequest('GET', '/api/v1/me/today', [], $token);
    $assertTrue($todayRes['status'] === 200 && count($todayRes['json']['assigned_leads'] ?? []) === 1, 'GET /me/today failed');
    echo "[3/12] B12 demo:assign-lead, GET /leads & GET /me/today passed.\n";

    // 4. Outbound call reservation (mobile) + idempotent retry
    $clientReqId = (string) Str::uuid();
    $callRes = $jsonRequest('POST', '/api/v1/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => $clientReqId,
    ], $token);
    $assertTrue($callRes['status'] === 201 && isset($callRes['json']['id']), 'POST /calls failed: '.$callRes['raw']);
    $outboundCallId = (int) $callRes['json']['id'];

    $retryRes = $jsonRequest('POST', '/api/v1/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => $clientReqId,
    ], $token);
    $assertTrue($retryRes['status'] === 200 && (int) ($retryRes['json']['id'] ?? 0) === $outboundCallId, 'Idempotent retry failed');

    StartPlivoCall::dispatchSync($outboundCallId);
    $callModel = BranchScope::withoutBranchScope(fn () => Call::query()->whereKey($outboundCallId)->firstOrFail());
    $aLeg = 'demo-aleg-'.$suffix;
    $bLeg = 'demo-bleg-'.$suffix;
    $callModel->forceFill(['employee_leg_uuid' => $aLeg])->save();
    echo "[4/12] Outbound call reservation, idempotent retry & NullPlivoClient initiation passed.\n";

    // 5. Outbound signed Plivo webhooks -> Dial XML -> Connected -> Pending Disposition
    $ansRes = $signedWebhook('/webhooks/plivo/outbound/answer', [
        'call_id' => (string) $outboundCallId,
        'CallUUID' => $aLeg,
        'RequestUUID' => (string) $callModel->provider_request_uuid,
    ]);
    $assertTrue($ansRes['status'] === 200 && str_contains($ansRes['body'], '<Dial'), 'Outbound answer XML failed');

    $dcRes = $signedWebhook('/webhooks/plivo/outbound/dial-callback', [
        'call_id' => (string) $outboundCallId,
        'DialALegUUID' => $aLeg,
        'DialBLegUUID' => $bLeg,
        'DialAction' => 'answer',
        'DialBLegStatus' => 'in-progress',
    ]);
    $assertTrue($dcRes['status'] === 200, 'Outbound dial-callback failed');
    $drainWebhookQueue("plivo:dial-callback:{$aLeg}:{$bLeg}");

    $daRes = $signedWebhook('/webhooks/plivo/outbound/dial-action', [
        'call_id' => (string) $outboundCallId,
        'DialALegUUID' => $aLeg,
        'DialBLegUUID' => $bLeg,
        'DialStatus' => 'completed',
        'DialBLegDuration' => '48',
    ]);
    $assertTrue($daRes['status'] === 200, 'Outbound dial-action failed');
    $drainWebhookQueue("plivo:dial-action:{$aLeg}:{$bLeg}");

    $mePending = $jsonRequest('GET', '/api/v1/me', [], $token);
    $assertTrue((string) ($mePending['json']['pending_call_id'] ?? '') === (string) $outboundCallId, 'Pending call ID mismatch in GET /me');
    echo "[5/12] Outbound Plivo webhooks & mandatory pending outcome verified.\n";

    // 6. Cross-client blocking (mobile + web return 409 DISPOSITION_REQUIRED)
    $mobBlock = $jsonRequest('POST', '/api/v1/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => (string) Str::uuid(),
    ], $token);
    $webBlock = $jsonRequest('POST', '/internal/web/calls', [
        'lead_id' => (string) $lead->id,
        'client_request_id' => (string) Str::uuid(),
    ], $token);
    $assertTrue(
        $mobBlock['status'] === 409
        && $webBlock['status'] === 409
        && ($mobBlock['json']['error']['code'] ?? '') === 'DISPOSITION_REQUIRED'
        && ($webBlock['json']['error']['code'] ?? '') === 'DISPOSITION_REQUIRED',
        'Cross-client 409 blocking failed',
    );
    echo "[6/12] Cross-client mobile + web 409 DISPOSITION_REQUIRED blocking verified.\n";

    // 7. Save disposition + Callback creation + Activity metrics
    $callbackAt = CarbonImmutable::now('UTC')->addHours(2)->toIso8601String();
    $dispRes = $jsonRequest('PUT', "/api/v1/calls/{$outboundCallId}/disposition", [
        'disposition' => 'callback_requested',
        'callback_at' => $callbackAt,
        'notes' => 'B15 demo requested evening callback',
    ], $token);
    $assertTrue(
        $dispRes['status'] === 200
        && ($dispRes['json']['disposition'] ?? '') === 'callback_requested'
        && ($dispRes['json']['disposition_required'] ?? true) === false,
        'Disposition save failed: '.$dispRes['raw'],
    );

    $fuRes = $jsonRequest('GET', '/api/v1/follow-ups', [], $token);
    $actStats = $jsonRequest('GET', '/api/v1/me/activity?range=today', [], $token);
    $assertTrue(
        $fuRes['status'] === 200
        && count($fuRes['json']['data'] ?? []) >= 1
        && $actStats['status'] === 200
        && (int) ($actStats['json']['counts']['answered_calls'] ?? 0) >= 1,
        'Follow-ups or Activity metrics verification failed: fu='.$fuRes['raw'].' act='.$actStats['raw'],
    );
    echo "[7/12] Disposition saved, follow-up created, and /me/activity metrics verified.\n";

    // 8. Inbound IVR -> Extension Routing -> Missed Call Callback + Replay Deduplication
    $inUuid = 'demo-inbound-'.$suffix;
    $inAns = $signedWebhook('/webhooks/plivo/inbound/answer', [
        'CallUUID' => $inUuid,
        'From' => $customerPhone,
        'To' => '+918099900010',
    ]);
    $assertTrue($inAns['status'] === 200 && str_contains($inAns['body'], '<GetInput'), 'Inbound answer XML failed: '.$inAns['body']);
    $inboundCall = BranchScope::withoutBranchScope(fn () => Call::query()->where('provider_inbound_call_uuid', $inUuid)->firstOrFail());

    $inExt = $signedWebhook('/webhooks/plivo/inbound/extension', [
        'call_id' => (string) $inboundCall->id,
        'CallUUID' => $inUuid,
        'Digits' => (string) $employee->extension,
    ]);
    $assertTrue($inExt['status'] === 200 && str_contains($inExt['body'], '<Dial') && str_contains($inExt['body'], $empPhone), 'Inbound extension routing failed');

    $missedPayload = [
        'call_id' => (string) $inboundCall->id,
        'DialALegUUID' => $inUuid,
        'DialBLegUUID' => 'demo-in-bleg-'.$suffix,
        'DialStatus' => 'no-answer',
    ];
    $assertTrue($signedWebhook('/webhooks/plivo/inbound/dial-result', $missedPayload)['status'] === 200, 'Inbound missed dial-result failed');
    $drainWebhookQueue("plivo:inbound:dial-result:{$inUuid}");
    // Replay duplicate webhook -> still strictly 1 missed call follow-up
    $assertTrue($signedWebhook('/webhooks/plivo/inbound/dial-result', $missedPayload)['status'] === 200, 'Inbound replay failed');
    $drainWebhookQueue("plivo:inbound:dial-result:{$inUuid}");

    $missedCount = BranchScope::withoutBranchScope(fn () => FollowUp::query()->where('source_call_id', $inboundCall->id)->count());
    $assertTrue($missedCount === 1, "Expected 1 missed-call follow-up, found {$missedCount}");
    echo "[8/12] Inbound IVR routing, missed-call callback & replay deduplication verified.\n";

    // 9. Firebase push simulation
    $pushExit = Artisan::call('push:test', [
        'userId' => $employee->id,
        'type' => 'lead_assigned',
        'id' => $lead->id,
    ]);
    $assertTrue($pushExit === 0, 'push:test failed');
    echo "[9/12] Simulated Firebase push notification (push:test) verified.\n";
} catch (Throwable $e) {
    fwrite(STDERR, '[ERR]  B15 end-to-end demo failed: '.$e->getMessage()."\n");
    $exitCode = 1;
} finally {
    BranchScope::withoutBranchScope(function () use ($employee, $customer, $lead, $team, $branch, $webhookKeys): void {
        if ($employee !== null) {
            $callIds = Call::query()->where('employee_id', $employee->id)->pluck('id');
            Interaction::query()->where('employee_id', $employee->id)->delete();
            FollowUp::query()->whereIn('source_call_id', $callIds)->orWhere('assigned_to', $employee->id)->delete();
            Call::query()->whereIn('id', $callIds)->delete();
            $employee->deviceTokens()->delete();
            $employee->activationCodes()->delete();
            $employee->tokens()->delete();
            $employee->delete();
        }
        if ($lead !== null) {
            Lead::query()->whereKey($lead->id)->delete();
        }
        if ($customer !== null) {
            Customer::query()->whereKey($customer->id)->delete();
        }
        foreach ($webhookKeys as $prefix) {
            WebhookEvent::query()->where('unique_key', 'like', $prefix.'%')->delete();
        }
        WebhookEvent::query()->where('unique_key', 'like', 'plivo:inbound:answer:demo-inbound-%')->delete();
        WebhookEvent::query()->where('unique_key', 'like', 'plivo:inbound:extension:demo-inbound-%')->delete();
        WebhookEvent::query()->where('unique_key', 'like', 'plivo:answer:demo-aleg-%')->delete();
        if ($team !== null) {
            Team::query()->whereKey($team->id)->delete();
        }
        if ($branch !== null) {
            Branch::query()->whereKey($branch->id)->delete();
        }
    });
    echo "[CLEAN] Synthetic B15 API/telephony demo records removed cleanly.\n";
}

exit($exitCode);
