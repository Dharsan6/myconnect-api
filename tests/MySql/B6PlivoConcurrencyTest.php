<?php

use App\Enums\CallDirection;
use App\Enums\CallInitiationState;
use App\Enums\CallStatus;
use App\Jobs\ProcessPlivoWebhookEvent;
use App\Models\Branch;
use App\Models\Call;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Telephony\PlivoV3SignatureValidator;
use App\Services\Telephony\ProcessPlivoCallWebhook;
use App\Services\Telephony\RecoverAmbiguousCall;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Spawn N synchronized parallel PHP processes against isolated MySQL 8 `myconnect_test`.
 *
 * @param  array<int, array<string, mixed>>  $tasks
 * @return array<int, array<string, mixed>>
 */
function runParallelMySqlTasks(string $workerScript, array $tasks): array
{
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
        'PLIVO_AUTH_TOKEN' => 'mysql_test_plivo_token',
        'PLIVO_OUTBOUND_NUMBER' => '+918012345678',
        'PLIVO_WEBHOOK_BASE_URL' => 'https://api.myconnect.test',
        'PATH' => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
    ];

    $processes = [];
    $pipesList = [];

    foreach ($tasks as $idx => $payload) {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open(['php', '-r', $workerScript, json_encode($payload)], $descriptors, $pipes, base_path(), $env);
        expect($proc)->not->toBeFalse();

        $ready = trim((string) fgets($pipes[1]));
        if ($ready !== 'READY') {
            $err = stream_get_contents($pipes[2]);
            expect($ready)->toBe('READY', "Worker {$idx} failed readiness: {$err}");
        }

        $processes[$idx] = $proc;
        $pipesList[$idx] = $pipes;
    }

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

        expect($exitCode)->toBe(0, "Worker {$idx} stderr: {$stderr}");
        $decoded = json_decode(trim((string) $stdout), true);
        expect($decoded)->toBeArray("Worker {$idx} stdout: {$stdout}");
        $results[] = $decoded;
    }

    return $results;
}

it('allows only 1 of 8 concurrent StartPlivoCall workers to initiate a call under MySQL 8 row locking', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'registered_phone' => '+919000000101',
    ]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Reserved,
        'counterparty_phone' => '+919876543210',
        'initiation_state' => CallInitiationState::Pending,
    ]);

    // Worker script binds an instrumented PlivoClient that asserts transactionLevel() === 0
    // and records every external provider invocation in a shared table/counter (`jobs` or temp).
    $workerScript = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$input = json_decode($argv[1], true);
$callId = (int) $input['call_id'];
$workerIndex = (int) $input['worker_index'];

Illuminate\Support\Facades\DB::connection()->getPdo();

$invoked = false;
$txDepth = null;

$fakeClient = new class($workerIndex, $invoked, $txDepth) implements App\Contracts\PlivoClient {
    public function __construct(
        private readonly int $idx,
        public bool &$invoked,
        public ?int &$txDepth,
    ) {}

    public function initiateOutboundCall(App\Models\Call $call, string $employeePhone, string $customerPhone): ?string
    {
        $this->invoked = true;
        $this->txDepth = Illuminate\Support\Facades\DB::transactionLevel();
        usleep(50000); // 50ms simulated network I/O outside locks
        return 'mysql-req-uuid-worker-' . $this->idx;
    }
};

echo "READY\n";
flush();
fread(STDIN, 16);

(new App\Jobs\StartPlivoCall($callId))->handle($fakeClient);

echo json_encode([
    'invoked' => $invoked,
    'tx_depth' => $txDepth,
]);
PHP;

    $tasks = [];
    for ($i = 0; $i < 8; $i++) {
        $tasks[] = ['call_id' => $call->id, 'worker_index' => $i];
    }

    $results = runParallelMySqlTasks($workerScript, $tasks);

    $invocations = array_values(array_filter($results, fn ($r) => $r['invoked'] === true));
    expect($invocations)->toHaveCount(1)
        ->and($invocations[0]['tx_depth'])->toBe(0);

    $fresh = $call->fresh();
    expect($fresh->initiation_state)->toBe(CallInitiationState::Initiated)
        ->and($fresh->initiation_attempts)->toBe(1)
        ->and($fresh->status)->toBe(CallStatus::Connecting)
        ->and($fresh->provider_request_uuid)->toStartWith('mysql-req-uuid-worker-');
});

it('handles 8 simultaneous duplicate Plivo webhooks against MySQL 8 without duplicate WebhookEvent rows or duplicate jobs', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Connecting,
        'provider_request_uuid' => 'req-mysql-dup-1',
        'employee_leg_uuid' => 'a-leg-mysql-1',
        'counterparty_phone' => '+919876543210',
    ]);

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
    parameters: $payload['body'],
    server: [
        'HTTP_X_PLIVO_SIGNATURE_V3' => $payload['signature'],
        'HTTP_X_PLIVO_SIGNATURE_V3_NONCE' => $payload['nonce'],
    ],
);

$response = $kernel->handle($request);
$status = $response->getStatusCode();
$kernel->terminate($request, $response);

echo json_encode(['status' => $status]);
PHP;

    config([
        'services.plivo.auth_token' => 'mysql_test_plivo_token',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);

    $validator = app(PlivoV3SignatureValidator::class);
    $path = "/webhooks/plivo/outbound/dial-callback?call_id={$call->id}";
    $fullUrl = "https://api.myconnect.test{$path}";
    $body = [
        'DialAction' => 'answer',
        'DialALegUUID' => 'a-leg-mysql-1',
        'DialBLegUUID' => 'b-leg-mysql-1',
        'DialBLegStatus' => 'in-progress',
    ];

    $tasks = [];
    for ($i = 0; $i < 8; $i++) {
        $nonce = 'mysql-nonce-'.$i;
        $tasks[] = [
            'uri' => $path,
            'body' => $body,
            'nonce' => $nonce,
            'signature' => $validator->computeSignature('POST', $fullUrl, $nonce, 'mysql_test_plivo_token', $body),
        ];
    }

    $results = runParallelMySqlTasks($workerScript, $tasks);
    $statuses = array_count_values(array_column($results, 'status'));

    expect($statuses[200] ?? 0)->toBe(8)
        ->and(WebhookEvent::query()->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(1);

    // Run queued webhook job safely and confirm idempotent state transition
    $event = WebhookEvent::firstOrFail();
    (new ProcessPlivoWebhookEvent($event->id))->handle(app(ProcessPlivoCallWebhook::class));
    // Re-running same webhook job is a safe no-op
    (new ProcessPlivoWebhookEvent($event->id))->handle(app(ProcessPlivoCallWebhook::class));

    $fresh = $call->fresh();
    expect($fresh->status)->toBe(CallStatus::Answered)
        ->and($fresh->disposition_required)->toBeTrue()
        ->and($fresh->answered_at)->not->toBeNull()
        ->and($event->fresh()->processed_at)->not->toBeNull();
});

it('recovers failed webhook event processing and ambiguous calls safely on MySQL 8 without duplicate calls', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'status' => CallStatus::Connecting,
    ]);

    // 1. Failed webhook job leaves processed_at = null so retry recovers cleanly
    $event = WebhookEvent::query()->create([
        'provider' => 'plivo',
        'unique_key' => 'plivo:dial-callback:rec:b:answer:in-progress',
        'payload' => [
            'handler' => 'dial-callback',
            'call_id' => (string) $call->id,
            'DialAction' => 'answer',
            'DialALegUUID' => 'a-rec-1',
            'DialBLegUUID' => 'b-rec-1',
            'DialBLegStatus' => 'in-progress',
        ],
        'processed_at' => null,
    ]);

    Call::updating(function () {
        throw new RuntimeException('Simulated transient DB error');
    });

    try {
        expect(fn () => (new ProcessPlivoWebhookEvent($event->id))->handle(app(ProcessPlivoCallWebhook::class)))
            ->toThrow(RuntimeException::class);
    } finally {
        Call::flushEventListeners();
    }

    // Event was NOT lost and processed_at remains null so queue retry recovers!
    expect($event->fresh()->processed_at)->toBeNull()
        ->and($call->fresh()->status)->toBe(CallStatus::Connecting);

    (new ProcessPlivoWebhookEvent($event->id))->handle(app(ProcessPlivoCallWebhook::class));
    expect($event->fresh()->processed_at)->not->toBeNull()
        ->and($call->fresh()->status)->toBe(CallStatus::Answered)
        ->and($call->fresh()->disposition_required)->toBeTrue();

    // 2. Ambiguous recovery transitions stale Reserved+Ambiguous call to Failed cleanly
    $ambiguous = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'status' => CallStatus::Reserved,
        'initiation_state' => CallInitiationState::Ambiguous,
    ]);

    $recovered = app(RecoverAmbiguousCall::class)->recover(
        $ambiguous,
        operatorConfirmedNoActiveCall: true,
        reason: 'timeout_recovery',
    );
    expect($recovered->status)->toBe(CallStatus::Failed)
        ->and($recovered->initiation_state)->toBe(CallInitiationState::Failed);
});
