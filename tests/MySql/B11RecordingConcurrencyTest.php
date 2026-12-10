<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\RecordingStatus;
use App\Http\Middleware\VerifyPlivoSignature;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Recording;
use App\Models\User;
use App\Services\Recordings\RecordingUrlValidator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Spawn N parallel PHP processes against isolated MySQL 8 `myconnect_test`.
 *
 * @param  array<int, array<string, mixed>>  $tasks
 * @return array<int, array<string, mixed>>
 */
function runParallelRecordingTasks(string $workerScript, array $tasks): array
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
        'PLIVO_WEBHOOK_BASE_URL' => 'https://api.myconnect.test',
        'PLIVO_RECORDING_ENABLED' => 'false',
        'PLIVO_RECORDING_ALLOWED_HOSTS' => 'media.plivo.com',
        'PATH' => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
    ];

    $processes = [];
    $pipesList = [];

    foreach ($tasks as $idx => $payload) {
        $proc = proc_open(
            ['php', '-r', $workerScript, json_encode($payload)],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            $env,
        );
        expect($proc)->not->toBeFalse();

        $ready = trim((string) fgets($pipes[1]));
        if ($ready !== 'READY') {
            $err = stream_get_contents($pipes[2]);
            expect($ready)->toBe('READY', "Worker {$idx} failed: {$err}");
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

beforeEach(function (): void {
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.database' => 'myconnect_test',
    ]);
    DB::purge('mysql');
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('creates strictly one Recording row when 4 concurrent Plivo recording webhooks arrive for the same RecordingID under MySQL 8', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'employee_leg_uuid' => 'aleg-mysql-rec-1',
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
    ]);

    $worker = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app->instance(App\Services\Recordings\RecordingUrlValidator::class, new App\Services\Recordings\RecordingUrlValidator(static fn () => ['54.172.60.1']));

$payload = json_decode($argv[1], true);
$params = [
    'CallUUID' => $payload['call_uuid'],
    'RecordingID' => $payload['recording_id'],
    'RecordUrl' => $payload['record_url'],
    'RecordingDuration' => '45',
    'RecordingFormat' => 'mp3',
];
$nonce = 'nonce-mysql-'.$payload['worker_id'];
$sig = $app->make(App\Services\Telephony\PlivoV3SignatureValidator::class)->computeSignature(
    'POST',
    'https://api.myconnect.test/webhooks/plivo/recording',
    $nonce,
    'mysql_test_plivo_token',
    $params,
);

echo "READY\n";
fflush(STDOUT);
fgets(STDIN);

$request = Illuminate\Http\Request::create('/webhooks/plivo/recording', 'POST', $params, [], [], [
    'HTTP_X_PLIVO_SIGNATURE_V3' => $sig,
    'HTTP_X_PLIVO_SIGNATURE_V3_NONCE' => $nonce,
    'HTTP_ACCEPT' => 'application/json',
]);
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode()])."\n";
PHP;

    $tasks = [];
    for ($i = 0; $i < 4; $i++) {
        $tasks[] = [
            'worker_id' => $i,
            'call_uuid' => 'aleg-mysql-rec-1',
            'recording_id' => 'rec-mysql-race-1',
            'record_url' => 'https://media.plivo.com/v1/Account/MA1/Recording/rec-mysql-race-1.mp3',
        ];
    }

    $results = runParallelRecordingTasks($worker, $tasks);

    foreach ($results as $res) {
        expect($res['status'])->toBeIn([200, 202]);
    }

    expect(Recording::query()->where('provider_recording_id', 'rec-mysql-race-1')->count())->toBe(1);
    expect(DB::table('jobs')->count())->toBeGreaterThanOrEqual(1);
});
