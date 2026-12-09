<?php

use App\Actions\Auth\ActivateEmployeeAction;
use App\Models\ActivationCode;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

it('allows only one concurrent activation across independent MySQL connections', function () {
    expect(DB::getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toBe('myconnect_test');

    Artisan::call('migrate:fresh', ['--force' => true]);

    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->unactivated()->create([
        'branch_id' => $branch->id,
        'email' => 'concurrent@myconnect.test',
        'employee_code' => 'EMP999',
        'extension' => '999',
    ]);

    $activationCode = ActivationCode::factory()->create([
        'user_id' => $employee->id,
        'code_hash' => Hash::make('CONCURRENT99'),
        'expires_at' => now()->addHours(72),
        'used_at' => null,
    ]);

    $workerCount = 8;
    $processes = [];
    $pipesList = [];

    $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$idx = $argv[1];
$action = $app->make(App\Actions\Auth\ActivateEmployeeAction::class);

try {
    $result = $action->execute('concurrent@myconnect.test', 'CONCURRENT99', 'WinnerPass'.$idx, 'Device-'.$idx);
    echo json_encode(['status' => 'ok', 'idx' => $idx, 'has_token' => $result['token'] !== '']);
} catch (Illuminate\Validation\ValidationException $e) {
    echo json_encode(['status' => 'rejected', 'idx' => $idx]);
} catch (Throwable $e) {
    echo json_encode(['status' => 'error', 'idx' => $idx, 'message' => $e->getMessage()]);
}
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

        $cmd = ['php', '-r', $script, (string) $i];
        $proc = proc_open($cmd, $descriptors, $pipes, base_path(), $env);
        expect($proc)->not->toBeFalse();
        fclose($pipes[0]);
        $processes[$i] = $proc;
        $pipesList[$i] = $pipes;
    }

    $results = [];
    for ($i = 0; $i < $workerCount; $i++) {
        $stdout = stream_get_contents($pipesList[$i][1]);
        $stderr = stream_get_contents($pipesList[$i][2]);
        fclose($pipesList[$i][1]);
        fclose($pipesList[$i][2]);
        $exitCode = proc_close($processes[$i]);

        expect($exitCode)->toBe(0, "Worker {$i} stderr: {$stderr}");
        $decoded = json_decode($stdout, true);
        expect($decoded)->toBeArray("Worker {$i} stdout: {$stdout}");
        $results[] = $decoded;
    }

    $successes = array_values(array_filter($results, fn (array $r) => $r['status'] === 'ok'));
    $rejections = array_values(array_filter($results, fn (array $r) => $r['status'] === 'rejected'));

    expect($successes)->toHaveCount(1)
        ->and($successes[0]['has_token'])->toBeTrue()
        ->and($rejections)->toHaveCount($workerCount - 1);

    $employee->refresh();
    $activationCode->refresh();

    expect($employee->tokens()->count())->toBe(1)
        ->and($activationCode->used_at)->not->toBeNull()
        ->and(Hash::check('WinnerPass'.$successes[0]['idx'], $employee->password))->toBeTrue();

    // Subsequent sequential attempt also fails
    expect(fn () => app(ActivateEmployeeAction::class)->execute('concurrent@myconnect.test', 'CONCURRENT99', 'LatePass123', 'Late'))
        ->toThrow(ValidationException::class);
});
