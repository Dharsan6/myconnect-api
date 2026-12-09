<?php

use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

it('Scenario D: enforces atomic reservation across 24 synchronized mobile and web HTTP requests on MySQL 8', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'phone' => '+919876543210']);
    $lead = Lead::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'assigned_to' => $emp->id,
    ]);
    $token = $emp->createToken('cross-client-race')->plainTextToken;

    $workerScript = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$payload = json_decode($argv[1], true);
Illuminate\Support\Facades\DB::connection()->getPdo();

echo "READY\n";
flush();
fread(STDIN, 16);

$request = Illuminate\Http\Request::create(
    uri: $payload['uri'],
    method: 'POST',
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
    'uri' => $payload['uri'],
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
        'PLIVO_LIVE_ENABLED' => 'false',
        'MYCONNECT_WEB_DEMO_ENABLED' => 'true',
        'PATH' => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
    ];

    $processes = [];
    $pipesList = [];

    // 12 mobile requests + 12 internal web requests = 24 synchronized HTTP processes
    for ($i = 0; $i < 24; $i++) {
        $req = [
            'uri' => $i % 2 === 0 ? '/api/v1/calls' : '/internal/web/calls',
            'token' => $token,
            'body' => [
                'lead_id' => (string) $lead->id,
                'client_request_id' => (string) Str::uuid(),
            ],
        ];

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['php', '-r', $workerScript, json_encode($req)], $descriptors, $pipes, base_path(), $env);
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

    $statuses = array_count_values(array_column($results, 'status'));
    expect($statuses[201] ?? 0)->toBe(1)
        ->and($statuses[409] ?? 0)->toBe(23)
        ->and($statuses[500] ?? 0)->toBe(0);

    foreach ($results as $res) {
        if ($res['status'] === 409) {
            expect($res['json']['error']['code'])->toBe('EMPLOYEE_BUSY');
        }
    }

    expect(Call::withoutGlobalScopes()->where('employee_id', $emp->id)->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(1);
});
