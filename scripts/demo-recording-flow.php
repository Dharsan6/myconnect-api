<?php

declare(strict_types=1);

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\RecordingStatus;
use App\Enums\Role;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Recording;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Recordings\IngestCallRecording;
use App\Services\Recordings\RecordingUrlValidator;
use App\Services\Telephony\PlivoV3SignatureValidator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(HttpKernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

Storage::fake('s3');
Storage::disk('s3')->buildTemporaryUrlsUsing(function (string $path, DateTimeInterface $expiration): string {
    return 'https://s3.ap-south-1.amazonaws.com/myconnect-recordings-private/'.ltrim($path, '/').'?X-Amz-Expires=300';
});

$app->instance(RecordingUrlValidator::class, new RecordingUrlValidator(static fn (): array => ['54.172.60.1']));
config([
    'services.plivo.auth_token' => 'demo-recording-secret',
    'services.plivo.webhook_base_url' => 'https://demo.myconnect.local',
]);

$mp3Header = "ID3\x04\x00\x00\x00\x00\x00\x00".str_repeat("\xFF\xFB\x90\x00", 64);
Http::fake([
    'https://media.plivo.com/*' => Http::response($mp3Header, 200, ['Content-Type' => 'audio/mpeg']),
]);

$suffix = Str::lower(Str::random(8));
$branch = null;
$superAdmin = null;
$branchAdmin = null;
$employee = null;
$call = null;
$recordingId = null;
$exitCode = 0;

try {
    $branch = Branch::query()->create([
        'name' => 'Demo Recording Branch '.$suffix,
        'code' => 'DR'.strtoupper(substr($suffix, 0, 6)),
        'city' => 'Bengaluru',
        'timezone' => 'Asia/Kolkata',
        'is_active' => true,
    ]);

    $superAdmin = User::query()->create([
        'role' => Role::SuperAdmin,
        'branch_id' => null,
        'name' => 'Demo Super Admin '.$suffix,
        'email' => "demo.rec.sa.{$suffix}@myconnect.local",
        'employee_code' => 'DSA'.strtoupper(substr($suffix, 0, 5)),
        'password' => 'Pass@1234',
        'extension' => null,
        'registered_phone' => '+919090000001',
        'availability' => Availability::Available,
        'is_active' => true,
    ]);

    $branchAdmin = User::query()->create([
        'role' => Role::BranchAdmin,
        'branch_id' => $branch->id,
        'name' => 'Demo Branch Admin '.$suffix,
        'email' => "demo.rec.ba.{$suffix}@myconnect.local",
        'employee_code' => 'DBA'.strtoupper(substr($suffix, 0, 5)),
        'password' => 'Pass@1234',
        'extension' => null,
        'registered_phone' => '+919090000002',
        'availability' => Availability::Available,
        'is_active' => true,
    ]);

    $employee = User::query()->create([
        'role' => Role::Employee,
        'branch_id' => $branch->id,
        'name' => 'Demo Employee '.$suffix,
        'email' => "demo.rec.emp.{$suffix}@myconnect.local",
        'employee_code' => 'DEMP'.strtoupper(substr($suffix, 0, 4)),
        'password' => 'Pass@1234',
        'extension' => '9'.random_int(1000, 9999),
        'registered_phone' => '+919090000003',
        'availability' => Availability::Available,
        'is_active' => true,
    ]);

    $call = BranchScope::withoutBranchScope(fn () => Call::query()->create([
        'branch_id' => $branch->id,
        'employee_id' => $employee->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
        'client_request_id' => 'demo-rec-'.$suffix,
        'provider_request_uuid' => 'req-rec-'.$suffix,
        'employee_leg_uuid' => 'aleg-rec-'.$suffix,
        'counterparty_phone' => '+919800000099',
        'started_at' => CarbonImmutable::now('UTC')->subMinutes(2),
        'answered_at' => CarbonImmutable::now('UTC')->subMinutes(1),
        'ended_at' => CarbonImmutable::now('UTC')->subSeconds(10),
        'duration_seconds' => 50,
        'disposition_required' => false,
    ]));

    // 1. Trigger recording webhook (signed with Plivo V3 HMAC; zero live call dispatch)
    $recProviderId = 'rec-demo-'.$suffix;
    $webhookParams = [
        'CallUUID' => $call->employee_leg_uuid,
        'RecordingID' => $recProviderId,
        'RecordUrl' => "https://media.plivo.com/v1/Account/ACDEMO/Recording/{$recProviderId}.mp3",
        'RecordingDuration' => '50',
        'RecordingFormat' => 'mp3',
    ];
    $nonce = 'nonce-demo-'.$suffix;
    $sig = $app->make(PlivoV3SignatureValidator::class)->computeSignature(
        'POST',
        'https://demo.myconnect.local/webhooks/plivo/recording',
        $nonce,
        'demo-recording-secret',
        $webhookParams,
    );
    $webhookReq = Request::create('/webhooks/plivo/recording', 'POST', $webhookParams, [], [], [
        'HTTP_X_PLIVO_SIGNATURE_V3' => $sig,
        'HTTP_X_PLIVO_SIGNATURE_V3_NONCE' => $nonce,
        'HTTP_ACCEPT' => 'application/json',
    ]);
    $webhookRes = $kernel->handle($webhookReq);
    if ($webhookRes->getStatusCode() !== 202) {
        throw new RuntimeException('Expected 202 from recording webhook, got '.$webhookRes->getStatusCode());
    }

    $recording = BranchScope::withoutBranchScope(fn () => Recording::query()
        ->where('provider_recording_id', $recProviderId)
        ->firstOrFail());
    $recordingId = $recording->id;

    // 2. Run ingestion service synchronously against fake private S3 disk
    $app->make(IngestCallRecording::class)->ingest(
        $recording->id,
        "https://media.plivo.com/v1/Account/ACDEMO/Recording/{$recProviderId}.mp3",
    );

    $recording->refresh();
    $expectedKey = "recordings/{$branch->id}/{$call->id}.mp3";
    if ($recording->status !== RecordingStatus::Stored || $recording->storage_key !== $expectedKey) {
        throw new RuntimeException('Expected stored recording key '.$expectedKey);
    }
    Storage::disk('s3')->assertExists($expectedKey);
    echo "[OK]   Synthetic recording ingested to private S3 key {$expectedKey}.\n";

    // 3. Verify employee is DENIED (403) and cannot see storage keys in /api/v1/calls/{id}
    $empToken = $employee->createToken('demo-emp')->plainTextToken;
    $empCallRes = $kernel->handle(Request::create("/api/v1/calls/{$call->id}", 'GET', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.$empToken,
        'HTTP_ACCEPT' => 'application/json',
    ]));
    $empCallJson = $empCallRes->getContent();
    if (str_contains((string) $empCallJson, 'playback_url') || str_contains((string) $empCallJson, $expectedKey)) {
        throw new RuntimeException('Employee CallResource leaked recording data!');
    }

    $empRecRes = $kernel->handle(Request::create("/api/v1/admin/calls/{$call->id}/recording", 'GET', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.$empToken,
        'HTTP_ACCEPT' => 'application/json',
    ]));
    if ($empRecRes->getStatusCode() !== 403) {
        throw new RuntimeException('Expected 403 for employee admin recording access, got '.$empRecRes->getStatusCode());
    }
    echo "[OK]   Employee access rejected with HTTP 403; CallResource clean.\n";

    // Reset cached auth guard between same-process kernel dispatches
    $app->make('auth')->forgetGuards();

    // 4. Verify branch_admin receives 200 with 5-minute presigned URL
    $baToken = $branchAdmin->createToken('demo-ba')->plainTextToken;
    $baRecRes = $kernel->handle(Request::create("/api/v1/admin/calls/{$call->id}/recording", 'GET', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.$baToken,
        'HTTP_ACCEPT' => 'application/json',
    ]));
    if ($baRecRes->getStatusCode() !== 200) {
        throw new RuntimeException('Expected 200 for branch_admin recording access, got '.$baRecRes->getStatusCode());
    }
    $baData = json_decode((string) $baRecRes->getContent(), true);
    if (! isset($baData['recording']['playback_url']) || ! str_contains($baData['recording']['playback_url'], $expectedKey)) {
        throw new RuntimeException('Branch admin playback URL missing expected key.');
    }
    echo "[OK]   Branch Admin issued 5-minute presigned URL successfully.\n";
} catch (\Throwable $e) {
    fwrite(STDERR, '[ERR]  Demo recording flow failed: '.$e->getMessage()."\n");
    $exitCode = 1;
} finally {
    BranchScope::withoutBranchScope(function () use ($recordingId, $call, $employee, $branchAdmin, $superAdmin, $branch, $suffix): void {
        if ($recordingId !== null) {
            Recording::query()->whereKey($recordingId)->delete();
        }
        WebhookEvent::query()->where('unique_key', 'like', "plivo:recording:rec-demo-{$suffix}%")->delete();
        if ($call !== null) {
            Call::query()->whereKey($call->id)->delete();
        }
        foreach ([$employee, $branchAdmin, $superAdmin] as $user) {
            if ($user !== null) {
                $user->tokens()->delete();
                $user->delete();
            }
        }
        if ($branch !== null) {
            $branch->delete();
        }
    });
    echo "[OK]   Synthetic demo records cleaned up.\n";
}

exit($exitCode);
