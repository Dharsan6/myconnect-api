<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\FollowUpStatus;
use App\Jobs\SendPushNotificationJob;
use App\Models\Branch;
use App\Models\Call;
use App\Models\FollowUp;
use App\Models\User;
use App\Services\Push\SendScheduledPushReminders;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('migrate:fresh');
});

it('prevents duplicate follow_up_due and pending_outcome reminder jobs across 8 concurrent MySQL scheduler processes', function () {
    $now = CarbonImmutable::now('UTC');
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $followUp = FollowUp::factory()->create([
        'branch_id' => $branch->id,
        'assigned_to' => $emp->id,
        'queue' => null,
        'status' => FollowUpStatus::Scheduled,
        'due_at' => $now->addMinutes(3),
    ]);

    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'ended_at' => $now->subMinutes(20),
        'disposition_required' => true,
        'disposition_saved_at' => null,
    ]);

    $childScript = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['queue.default' => 'database']);
Illuminate\Support\Facades\DB::connection()->getPdo();

$now = Carbon\CarbonImmutable::parse($argv[1]);
echo "READY\n";
flush();
fread(STDIN, 16);

$counts = app(App\Services\Push\SendScheduledPushReminders::class)->execute($now);
echo json_encode($counts)."\n";
PHP;

    $workerCount = 8;
    $procs = [];
    $pipesList = [];

    for ($i = 0; $i < $workerCount; $i++) {
        $cmd = sprintf(
            'DB_CONNECTION=mysql DB_HOST=mysql DB_PORT=3306 DB_DATABASE=myconnect_test DB_USERNAME=myconnect DB_PASSWORD=secret QUEUE_CONNECTION=database FIREBASE_LIVE_ENABLED=false php -r %s %s',
            escapeshellarg($childScript),
            escapeshellarg($now->toIso8601String()),
        );
        $proc = proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, base_path());
        expect($proc)->not->toBeFalse();
        $procs[] = $proc;
        $pipesList[] = $pipes;
    }

    foreach ($pipesList as $pipes) {
        $line = fgets($pipes[1]);
        expect(trim((string) $line))->toBe('READY');
    }

    foreach ($pipesList as $pipes) {
        fwrite($pipes[0], "GO\n");
        fclose($pipes[0]);
    }

    $results = [];
    foreach ($procs as $idx => $proc) {
        $stdout = trim((string) stream_get_contents($pipesList[$idx][1]));
        $stderr = trim((string) stream_get_contents($pipesList[$idx][2]));
        fclose($pipesList[$idx][1]);
        fclose($pipesList[$idx][2]);
        $exit = proc_close($proc);

        expect($exit)->toBe(0, "Child {$idx} stderr: {$stderr}");
        $decoded = json_decode($stdout, true);
        expect($decoded)->toBeArray();
        $results[] = $decoded;
    }

    $totalFollowUp = array_sum(array_column($results, 'follow_up_reminders'));
    $totalPending = array_sum(array_column($results, 'pending_outcome_reminders'));

    expect($totalFollowUp)->toBe(1)
        ->and($totalPending)->toBe(1);

    $jobs = DB::table('jobs')->get();
    $pushJobs = $jobs->filter(function ($row): bool {
        $payload = json_decode((string) $row->payload, true);

        return ($payload['displayName'] ?? null) === SendPushNotificationJob::class;
    });
    expect($pushJobs->count())->toBe(2);

    expect($followUp->fresh()->due_reminder_sent_at)->not->toBeNull()
        ->and($call->fresh()->pending_reminder_count)->toBe(1);
});
