<?php

use App\Actions\FollowUp\UpdateFollowUpAction;
use App\Enums\FollowUpStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\User;
use App\Services\ActivityMetrics;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

it('prevents duplicate completion interactions under concurrent MySQL updates', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    $followUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $employee->id,
        'customer_id' => $customer->id,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => now()->subHour(),
    ]);

    $workerCount = 6;
    $processes = [];
    $pipesList = [];

    $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$followUpId = (int) $argv[1];
$userId = (int) $argv[2];
$idx = $argv[3];

$followUp = App\Models\FollowUp::withoutGlobalScopes()->findOrFail($followUpId);
$user = App\Models\User::findOrFail($userId);
$action = $app->make(App\Actions\FollowUp\UpdateFollowUpAction::class);

$result = $action->execute($followUp, $user, 'complete', null, 'Done worker '.$idx);
echo json_encode(['status' => $result->status->value, 'idx' => $idx]);
PHP;

    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => 'mysql',
        'DB_PORT' => '3306',
        'DB_DATABASE' => 'myconnect_test',
        'DB_USERNAME' => 'myconnect',
        'DB_PASSWORD' => 'secret',
        'CACHE_STORE' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'BROADCAST_CONNECTION' => 'null',
        'PATH' => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
    ];

    for ($i = 0; $i < $workerCount; $i++) {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $cmd = ['php', '-r', $script, (string) $followUp->id, (string) $employee->id, (string) $i];
        $proc = proc_open($cmd, $descriptors, $pipes, base_path(), $env);
        expect($proc)->not->toBeFalse();
        fclose($pipes[0]);
        $processes[$i] = $proc;
        $pipesList[$i] = $pipes;
    }

    for ($i = 0; $i < $workerCount; $i++) {
        $stdout = stream_get_contents($pipesList[$i][1]);
        $stderr = stream_get_contents($pipesList[$i][2]);
        fclose($pipesList[$i][1]);
        fclose($pipesList[$i][2]);
        $exitCode = proc_close($processes[$i]);

        expect($exitCode)->toBe(0, "Worker {$i} stderr: {$stderr}");
        $decoded = json_decode($stdout, true);
        expect($decoded)->toBeArray("Worker {$i} stdout: {$stdout}")
            ->and($decoded['status'])->toBe('completed');
    }

    expect(Interaction::withoutGlobalScopes()->where('follow_up_id', $followUp->id)->count())->toBe(1);

    $metrics = app(ActivityMetrics::class)->forEmployee($employee, ActivityMetrics::RANGE_TODAY);
    expect($metrics['counts']['completed_follow_ups'])->toBe(1);
});
