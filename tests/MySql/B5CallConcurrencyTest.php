<?php

use App\Enums\CallStatus;
use App\Enums\InteractionType;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\User;
use App\Services\ActivityMetrics;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Spawn N parallel PHP processes that bootstrap the full Laravel HTTP Kernel against
 * the isolated MySQL 8 `myconnect_test` database, wait on a synchronized pipe barrier,
 * and fire simultaneous HTTP requests when released.
 *
 * @param  array<int, array{method: string, uri: string, body: array<string, mixed>, token: string}>  $requests
 * @return array<int, array{status: int, json: array<string, mixed>|null}>
 */
function runSynchronizedHttpProcesses(array $requests): array
{
    $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$payload = json_decode($argv[1], true);

// Pre-warm DB connection before the barrier
Illuminate\Support\Facades\DB::connection()->getPdo();

// Signal readiness to parent and block on stdin until GO byte is released
echo "READY\n";
flush();
fread(STDIN, 16);

$request = Illuminate\Http\Request::create(
    uri: $payload['uri'],
    method: $payload['method'],
    server: [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$payload['token'],
    ],
    content: json_encode($payload['body']),
);

$response = $kernel->handle($request);
$status = $response->getStatusCode();
$content = $response->getContent();
$kernel->terminate($request, $response);

echo json_encode([
    'status' => $status,
    'json' => json_decode($content, true),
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
        'PATH' => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
    ];

    $processes = [];
    $pipesList = [];

    foreach ($requests as $idx => $req) {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open(['php', '-r', $script, json_encode($req)], $descriptors, $pipes, base_path(), $env);
        expect($proc)->not->toBeFalse();

        $readyLine = fgets($pipes[1]);
        if (trim((string) $readyLine) !== 'READY') {
            $err = stream_get_contents($pipes[2]);
            expect(trim((string) $readyLine))->toBe('READY', "Process {$idx} failed readiness: {$err}");
        }

        $processes[$idx] = $proc;
        $pipesList[$idx] = $pipes;
    }

    // Release all processes simultaneously
    foreach ($pipesList as $pipes) {
        fwrite($pipes[0], "GO\n");
        fclose($pipes[0]);
    }

    $results = [];
    foreach ($processes as $idx => $proc) {
        $stdout = stream_get_contents($pipesList[$idx][1]);
        $stderr = stream_get_contents($pipesList[$idx][2]);
        fclose($pipesList[$idx][1]);
        fclose($pipesList[$idx][2]);
        $exitCode = proc_close($proc);

        expect($exitCode)->toBe(0, "Process {$idx} stderr: {$stderr}");
        $decoded = json_decode(trim((string) $stdout), true);
        expect($decoded)->toBeArray("Process {$idx} stdout: {$stdout}");
        $results[] = $decoded;
    }

    return $results;
}

it('Test A: handles 50 simultaneous POST /calls with unique IDs so exactly 1 succeeds (201) and 49 return 409', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'phone' => '+919876543210']);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'assigned_to' => $emp->id]);
    $token = $emp->createToken('concurrency-test')->plainTextToken;

    $requests = [];
    for ($i = 0; $i < 50; $i++) {
        $requests[] = [
            'method' => 'POST',
            'uri' => '/api/v1/calls',
            'token' => $token,
            'body' => [
                'lead_id' => (string) $lead->id,
                'client_request_id' => (string) Str::uuid(),
            ],
        ];
    }

    $results = runSynchronizedHttpProcesses($requests);

    $statuses = array_count_values(array_column($results, 'status'));
    expect($statuses[201] ?? 0)->toBe(1)
        ->and($statuses[409] ?? 0)->toBe(49)
        ->and($statuses[500] ?? 0)->toBe(0);

    foreach ($results as $res) {
        if ($res['status'] === 409) {
            expect($res['json']['error']['code'])->toBe('EMPLOYEE_BUSY');
        }
    }

    expect(Call::withoutGlobalScopes()->where('employee_id', $emp->id)->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('Test B: handles 10 simultaneous idempotent retries with the same client_request_id cleanly', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $token = $emp->createToken('retry-test')->plainTextToken;
    $sharedRequestId = (string) Str::uuid();

    $requests = [];
    for ($i = 0; $i < 10; $i++) {
        $requests[] = [
            'method' => 'POST',
            'uri' => '/api/v1/calls',
            'token' => $token,
            'body' => [
                'phone' => '+919876543210',
                'client_request_id' => $sharedRequestId,
            ],
        ];
    }

    $results = runSynchronizedHttpProcesses($requests);

    $statuses = array_count_values(array_column($results, 'status'));
    expect($statuses[201] ?? 0)->toBe(1)
        ->and($statuses[200] ?? 0)->toBe(9)
        ->and($statuses[500] ?? 0)->toBe(0);

    $returnedIds = array_unique(array_map(fn ($r) => $r['json']['id'], $results));
    expect($returnedIds)->toHaveCount(1);

    expect(Call::withoutGlobalScopes()->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('Test C: handles 8 simultaneous disposition submissions so exactly 1 succeeds without duplicate interactions or conversions', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    $lead = Lead::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'assigned_to' => $emp->id]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'lead_id' => $lead->id,
        'customer_id' => $customer->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);
    $token = $emp->createToken('disp-race')->plainTextToken;

    $requests = [];
    for ($i = 0; $i < 8; $i++) {
        $requests[] = [
            'method' => 'PUT',
            'uri' => "/api/v1/calls/{$call->id}/disposition",
            'token' => $token,
            'body' => [
                'disposition' => 'converted',
                'notes' => "Attempt {$i}",
            ],
        ];
    }

    $results = runSynchronizedHttpProcesses($requests);

    $statuses = array_count_values(array_column($results, 'status'));
    expect($statuses[200] ?? 0)->toBe(1)
        ->and($statuses[422] ?? 0)->toBe(7)
        ->and($statuses[500] ?? 0)->toBe(0);

    expect(Interaction::withoutGlobalScopes()->where('call_id', $call->id)->where('type', InteractionType::Call)->count())->toBe(1)
        ->and(app(ActivityMetrics::class)->forEmployee($emp, ActivityMetrics::RANGE_TODAY)['counts']['conversions'])->toBe(1);
});

it('Test D: serializes concurrent disposition submission and new call reservations cleanly without deadlock or permanent lock', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $pendingCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'status' => CallStatus::Ended,
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);
    $token = $emp->createToken('race-test')->plainTextToken;

    $requests = [];
    // Mix 1 disposition submission and 7 concurrent reservation attempts
    $requests[] = [
        'method' => 'PUT',
        'uri' => "/api/v1/calls/{$pendingCall->id}/disposition",
        'token' => $token,
        'body' => [
            'disposition' => 'interested',
            'notes' => 'Racing disposition',
        ],
    ];
    for ($i = 0; $i < 7; $i++) {
        $requests[] = [
            'method' => 'POST',
            'uri' => '/api/v1/calls',
            'token' => $token,
            'body' => [
                'phone' => '+919876543210',
                'client_request_id' => (string) Str::uuid(),
            ],
        ];
    }

    $results = runSynchronizedHttpProcesses($requests);

    $dispositionResult = $results[0];
    $reservationResults = array_slice($results, 1);

    expect($dispositionResult['status'])->toBe(200);

    $createdCount = count(array_filter($reservationResults, fn ($r) => $r['status'] === 201));
    $conflictCount = count(array_filter($reservationResults, fn ($r) => $r['status'] === 409));
    $serverErrors = count(array_filter($reservationResults, fn ($r) => $r['status'] >= 500));

    expect($serverErrors)->toBe(0)
        ->and($createdCount)->toBeLessThanOrEqual(1)
        ->and($createdCount + $conflictCount)->toBe(7);

    // Every 409 must be either DISPOSITION_REQUIRED (before disposition committed) or EMPLOYEE_BUSY (after one reservation won)
    foreach ($reservationResults as $res) {
        if ($res['status'] === 409) {
            expect($res['json']['error']['code'])->toBeIn(['DISPOSITION_REQUIRED', 'EMPLOYEE_BUSY']);
        }
    }

    // Employee is NOT permanently blocked after disposition: if none won during the race, a new reservation succeeds now
    if ($createdCount === 0) {
        $postRace = runSynchronizedHttpProcesses([[
            'method' => 'POST',
            'uri' => '/api/v1/calls',
            'token' => $token,
            'body' => [
                'phone' => '+919876543210',
                'client_request_id' => (string) Str::uuid(),
            ],
        ]]);

        expect($postRace[0]['status'])->toBe(201);
    }
});
