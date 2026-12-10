<?php

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\FollowUpReason;
use App\Jobs\ProcessPlivoWebhookEvent;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Telephony\PlivoV3SignatureValidator;
use App\Services\Telephony\ProcessPlivoCallWebhook;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * @param  array<int, array<string, mixed>>  $requests
 * @return array<int, array<string, mixed>>
 */
function runSynchronizedInboundHttpProcesses(array $requests): array
{
    $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$payload = json_decode($argv[1], true);
Illuminate\Support\Facades\DB::connection()->getPdo();

echo "READY\n";
flush();
fread(STDIN, 16);

$server = $payload['server'] ?? [];
$content = null;
$parameters = [];

if (($payload['json_body'] ?? false) === true) {
    $server['HTTP_ACCEPT'] = 'application/json';
    $server['CONTENT_TYPE'] = 'application/json';
    $content = json_encode($payload['body']);
} else {
    $parameters = $payload['body'] ?? [];
}

$request = Illuminate\Http\Request::create(
    uri: $payload['uri'],
    method: $payload['method'] ?? 'POST',
    parameters: $parameters,
    server: $server,
    content: $content,
);

$response = $kernel->handle($request);
$status = $response->getStatusCode();
$body = $response->getContent();
$kernel->terminate($request, $response);

echo json_encode([
    'tag' => $payload['tag'] ?? '',
    'status' => $status,
    'body' => $body,
    'json' => json_decode($body, true),
]);
PHP;

    $env = [
        'APP_ENV' => 'testing',
        'APP_KEY' => config('app.key'),
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => 'mysql',
        'DB_PORT' => '3306',
        'DB_DATABASE' => 'myconnect_test',
        'DB_USERNAME' => 'myconnect',
        'DB_PASSWORD' => 'secret',
        'CACHE_STORE' => 'array',
        'QUEUE_CONNECTION' => 'database',
        'BROADCAST_CONNECTION' => 'null',
        'PLIVO_LIVE_ENABLED' => 'false',
        'PLIVO_AUTH_TOKEN' => 'mysql_inbound_test_token',
        'PLIVO_INBOUND_NUMBER' => '+918099990000',
        'PLIVO_OUTBOUND_NUMBER' => '+918012345678',
        'PLIVO_WEBHOOK_BASE_URL' => 'https://api.myconnect.test',
        'PATH' => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
    ];

    $processes = [];
    $pipesList = [];

    foreach ($requests as $i => $req) {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['php', '-r', $script, json_encode($req)], $descriptors, $pipes, base_path(), $env);
        expect($proc)->not->toBeFalse();

        $ready = trim((string) fgets($pipes[1]));
        if ($ready !== 'READY') {
            $err = stream_get_contents($pipes[2]);
            expect($ready)->toBe('READY', "Process {$i} failed: {$err}");
        }

        $processes[$i] = $proc;
        $pipesList[$i] = $pipes;
    }

    foreach ($pipesList as $pipes) {
        fwrite($pipes[0], "GO\n");
        fclose($pipes[0]);
    }

    $results = [];
    foreach ($processes as $i => $proc) {
        $stdout = stream_get_contents($pipesList[$i][1]);
        $stderr = stream_get_contents($pipesList[$i][2]);
        fclose($pipesList[$i][1]);
        fclose($pipesList[$i][2]);
        $exit = proc_close($proc);

        expect($exit)->toBe(0, "Process {$i} stderr: {$stderr}");
        $results[] = json_decode(trim((string) $stdout), true);
    }

    return $results;
}

function buildSignedMysqlWebhookRequest(string $pathWithQuery, array $body, string $tag = ''): array
{
    $validator = app(PlivoV3SignatureValidator::class);
    $nonce = 'nonce-'.bin2hex(random_bytes(8));
    $fullUrl = "https://api.myconnect.test{$pathWithQuery}";
    $sig = $validator->computeSignature('POST', $fullUrl, $nonce, 'mysql_inbound_test_token', $body);

    return [
        'tag' => $tag,
        'method' => 'POST',
        'uri' => $pathWithQuery,
        'body' => $body,
        'server' => [
            'HTTP_X_PLIVO_SIGNATURE_V3' => $sig,
            'HTTP_X_PLIVO_SIGNATURE_V3_NONCE' => $nonce,
        ],
    ];
}

it('Test A: handles 12 concurrent duplicate inbound answer webhooks with exactly 1 Call record', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $body = [
        'CallUUID' => 'mysql-inb-dup-1',
        'From' => '+919876543210',
        'To' => '+918099990000',
        'Direction' => 'inbound',
        'CallStatus' => 'ringing',
    ];

    $requests = [];
    for ($i = 0; $i < 12; $i++) {
        $requests[] = buildSignedMysqlWebhookRequest('/webhooks/plivo/inbound/answer', $body, "ans-{$i}");
    }

    $results = runSynchronizedInboundHttpProcesses($requests);
    $statuses = array_count_values(array_column($results, 'status'));

    expect($statuses[200] ?? 0)->toBe(12)
        ->and($statuses[500] ?? 0)->toBe(0)
        ->and(Call::withoutGlobalScopes()->where('provider_inbound_call_uuid', 'mysql-inb-dup-1')->count())->toBe(1);

    foreach ($results as $res) {
        expect($res['body'])->toContain('<GetInput');
    }
});

it('Test B: handles 10 concurrent duplicate inbound dial-result webhooks producing exactly 1 missed-call FollowUp', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id, 'extension' => '101']);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Connecting,
        'provider_inbound_call_uuid' => 'mysql-inb-res-1',
        'customer_leg_uuid' => 'mysql-inb-res-1',
        'dial_started_at' => now()->subSeconds(30),
    ]);

    $body = [
        'DialALegUUID' => 'mysql-inb-res-1',
        'DialStatus' => 'no-answer',
    ];

    $requests = [];
    for ($i = 0; $i < 10; $i++) {
        $requests[] = buildSignedMysqlWebhookRequest("/webhooks/plivo/inbound/dial-result?call_id={$call->id}", $body, "res-{$i}");
    }

    $results = runSynchronizedInboundHttpProcesses($requests);
    $statuses = array_count_values(array_column($results, 'status'));

    expect($statuses[200] ?? 0)->toBe(10)
        ->and(WebhookEvent::count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(1);

    $event = WebhookEvent::firstOrFail();
    (new ProcessPlivoWebhookEvent($event->id))->handle(app(ProcessPlivoCallWebhook::class));
    (new ProcessPlivoWebhookEvent($event->id))->handle(app(ProcessPlivoCallWebhook::class));

    expect(FollowUp::withoutGlobalScopes()->where('source_call_id', $call->id)->count())->toBe(1)
        ->and(Interaction::withoutGlobalScopes()->count())->toBe(0);
});

it('Test C: serializes two simultaneous inbound calls targeting the same employee so at most 1 dials and the other falls back cleanly', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '101',
        'availability' => Availability::Available,
        'registered_phone' => '+919000000101',
    ]);

    $call1 = Call::factory()->create([
        'branch_id' => null,
        'employee_id' => null,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Connecting,
        'provider_inbound_call_uuid' => 'inb-c1',
        'customer_leg_uuid' => 'inb-c1',
        'counterparty_phone' => '+919800000001',
    ]);
    $call2 = Call::factory()->create([
        'branch_id' => null,
        'employee_id' => null,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Connecting,
        'provider_inbound_call_uuid' => 'inb-c2',
        'customer_leg_uuid' => 'inb-c2',
        'counterparty_phone' => '+919800000002',
    ]);

    $results = runSynchronizedInboundHttpProcesses([
        buildSignedMysqlWebhookRequest("/webhooks/plivo/inbound/extension?call_id={$call1->id}", [
            'CallUUID' => 'inb-c1',
            'Digits' => '101',
        ], 'call-1'),
        buildSignedMysqlWebhookRequest("/webhooks/plivo/inbound/extension?call_id={$call2->id}", [
            'CallUUID' => 'inb-c2',
            'Digits' => '101',
        ], 'call-2'),
    ]);

    expect($results[0]['status'])->toBe(200)
        ->and($results[1]['status'])->toBe(200);

    $dialCount = count(array_filter($results, fn ($r) => str_contains($r['body'], '<Dial')));
    expect($dialCount)->toBe(1);

    $activeCount = Call::withoutGlobalScopes()
        ->where('employee_id', $emp->id)
        ->whereIn('status', [CallStatus::Reserved->value, CallStatus::Connecting->value, CallStatus::Answered->value])
        ->count();
    expect($activeCount)->toBe(1);

    // The losing inbound call fell back to Busy + 1 assigned missed-call FollowUp
    expect(Call::withoutGlobalScopes()->where('employee_id', $emp->id)->where('status', CallStatus::Busy)->count())->toBe(1)
        ->and(FollowUp::withoutGlobalScopes()->where('assigned_to', $emp->id)->where('reason', FollowUpReason::MissedCall)->count())->toBe(1);
});

it('Test D: enforces mutual exclusion between simultaneous inbound extension routing and outbound POST /calls reservation on MySQL 8', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '101',
        'availability' => Availability::Available,
        'registered_phone' => '+919000000101',
    ]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'phone' => '+919876543210']);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'assigned_to' => $emp->id]);
    $token = $emp->createToken('race-token')->plainTextToken;

    $inboundCall = Call::factory()->create([
        'branch_id' => null,
        'employee_id' => null,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Connecting,
        'provider_inbound_call_uuid' => 'inb-vs-out-1',
        'customer_leg_uuid' => 'inb-vs-out-1',
        'counterparty_phone' => '+919876500099',
    ]);

    $results = runSynchronizedInboundHttpProcesses([
        buildSignedMysqlWebhookRequest("/webhooks/plivo/inbound/extension?call_id={$inboundCall->id}", [
            'CallUUID' => 'inb-vs-out-1',
            'Digits' => '101',
        ], 'inbound'),
        [
            'tag' => 'outbound',
            'method' => 'POST',
            'uri' => '/api/v1/calls',
            'json_body' => true,
            'body' => [
                'lead_id' => (string) $lead->id,
                'client_request_id' => (string) Str::uuid(),
            ],
            'server' => [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            ],
        ],
    ]);

    $inboundRes = collect($results)->firstWhere('tag', 'inbound');
    $outboundRes = collect($results)->firstWhere('tag', 'outbound');

    $activeCount = Call::withoutGlobalScopes()
        ->where('employee_id', $emp->id)
        ->whereIn('status', [CallStatus::Reserved->value, CallStatus::Connecting->value, CallStatus::Answered->value])
        ->count();

    // At most 1 active reservation can ever exist for the employee!
    expect($activeCount)->toBe(1);

    if ($outboundRes['status'] === 201) {
        expect($inboundRes['body'])->not->toContain('<Dial')
            ->and($inboundCall->fresh()->status)->toBe(CallStatus::Busy);
    } else {
        expect($outboundRes['status'])->toBe(409)
            ->and($outboundRes['json']['error']['code'])->toBe('EMPLOYEE_BUSY')
            ->and($inboundRes['body'])->toContain('<Dial');
    }
});

it('Test E: reconciles delayed inbound answer and terminal dial-result race safely on MySQL 8 without orphan callbacks', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'extension' => '101',
        'availability' => Availability::Available,
        'registered_phone' => '+919000000101',
    ]);

    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Connecting,
        'provider_inbound_call_uuid' => 'inb-race-e',
        'customer_leg_uuid' => 'inb-race-e',
        'dial_started_at' => now()->subSeconds(10),
    ]);

    $results = runSynchronizedInboundHttpProcesses([
        buildSignedMysqlWebhookRequest("/webhooks/plivo/inbound/dial-result?call_id={$call->id}", [
            'DialALegUUID' => 'inb-race-e',
            'DialStatus' => 'no-answer',
        ], 'terminal-no-answer'),
        buildSignedMysqlWebhookRequest("/webhooks/plivo/inbound/dial-callback?call_id={$call->id}", [
            'DialAction' => 'answer',
            'DialALegUUID' => 'inb-race-e',
            'DialBLegUUID' => 'b-race-e',
            'DialBLegStatus' => 'in-progress',
        ], 'delayed-answer'),
    ]);

    expect($results[0]['status'])->toBe(200)
        ->and($results[1]['status'])->toBe(200)
        ->and(WebhookEvent::count())->toBe(2);

    // Process terminal-no-answer first, then delayed-answer (worst-case out-of-order!)
    $terminalEvent = WebhookEvent::where('payload->handler', 'inbound-dial-result')->firstOrFail();
    $answerEvent = WebhookEvent::where('payload->handler', 'inbound-dial-callback')->firstOrFail();

    (new ProcessPlivoWebhookEvent($terminalEvent->id))->handle(app(ProcessPlivoCallWebhook::class));
    (new ProcessPlivoWebhookEvent($answerEvent->id))->handle(app(ProcessPlivoCallWebhook::class));

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Ended)
        ->and($fresh->answered_at)->not->toBeNull()
        ->and($fresh->disposition_required)->toBeTrue()
        ->and(FollowUp::withoutGlobalScopes()->where('source_call_id', $call->id)->count())->toBe(0);
});
