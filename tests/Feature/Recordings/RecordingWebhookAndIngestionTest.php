<?php

use App\Enums\Availability;
use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\RecordingStatus;
use App\Jobs\IngestCallRecordingJob;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Recording;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\Recordings\IngestCallRecording;
use App\Services\Recordings\RecordingUrlValidator;
use App\Services\Telephony\PlivoV3SignatureValidator;
use App\Services\Telephony\PlivoXmlBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function signRecordingWebhook(string $uri, array $params = []): array
{
    config([
        'services.plivo.auth_id' => 'MA_TEST_AUTH_ID',
        'services.plivo.auth_token' => 'test-plivo-auth-token',
        'services.plivo.webhook_base_url' => 'https://webhooks.myconnect.test',
    ]);

    $nonce = 'nonce-b11-12345';
    $signature = app(PlivoV3SignatureValidator::class)->computeSignature(
        'POST',
        'https://webhooks.myconnect.test'.$uri,
        $nonce,
        'test-plivo-auth-token',
        $params,
    );

    return [
        'X-Plivo-Signature-V3' => $signature,
        'X-Plivo-Signature-V3-Nonce' => $nonce,
    ];
}

function sampleMp3Bytes(): string
{
    return "ID3\x04\x00\x00\x00\x00\x00\x00".str_repeat("\xFF\xFB\x90\x00", 64);
}

function sampleWavBytes(): string
{
    return "RIFF\x24\x00\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00\x40\x1f\x00\x00\x80\x3e\x00\x00\x02\x00\x10\x00data\x00\x00\x00\x00";
}

it('gates Plivo Record XML behind both recording_enabled and recording_consent_confirmed', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Connecting,
    ]);

    $builder = app(PlivoXmlBuilder::class);

    // Default: both false -> no <Record> element
    config([
        'services.plivo.recording_enabled' => false,
        'services.plivo.recording_consent_confirmed' => false,
        'services.plivo.webhook_base_url' => 'https://webhooks.myconnect.test',
    ]);
    expect($builder->dialCustomer($call, '+918012345678', '+919876543210'))->not->toContain('<Record');
    expect($builder->inboundDialEmployee($call, '+918012345678', '+919000000101'))->not->toContain('<Record');

    // Recording enabled WITHOUT consent confirmed -> STILL no <Record>
    config(['services.plivo.recording_enabled' => true, 'services.plivo.recording_consent_confirmed' => false]);
    expect($builder->dialCustomer($call, '+918012345678', '+919876543210'))->not->toContain('<Record');
    expect($builder->inboundDialEmployee($call, '+918012345678', '+919000000101'))->not->toContain('<Record');

    // Both true -> emits <Record> with startOnDialAnswer, recordSession, fileFormat, and webhook URL
    config([
        'services.plivo.recording_enabled' => true,
        'services.plivo.recording_consent_confirmed' => true,
        'services.plivo.recording_format' => 'mp3',
    ]);

    $outboundXml = $builder->dialCustomer($call, '+918012345678', '+919876543210');
    $inboundXml = $builder->inboundDialEmployee($call, '+918012345678', '+919000000101');

    foreach ([$outboundXml, $inboundXml] as $xml) {
        expect($xml)
            ->toContain('<Record')
            ->toContain('recordSession="true"')
            ->toContain('startOnDialAnswer="true"')
            ->toContain('fileFormat="mp3"')
            ->toContain('/webhooks/plivo/recording?call_id='.$call->id)
            ->toContain('<Dial');
    }
});

it('rejects unsigned or invalid Plivo recording webhooks with 403', function () {
    Queue::fake();

    $response = $this->postJson('/webhooks/plivo/recording', [
        'RecordingID' => 'rec-unauth-1',
        'RecordUrl' => 'https://media.plivo.com/v1/Account/MA1/Recording/rec-unauth-1.mp3',
        'CallUUID' => 'aleg-1',
    ]);

    $response->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
    Queue::assertNothingPushed();
});

it('accepts signed recording webhook, dispatches ingestion job after commit, and handles duplicate deliveries idempotently', function () {
    Queue::fake();
    Storage::fake('s3');
    app()->instance(RecordingUrlValidator::class, new RecordingUrlValidator(static fn (): array => ['54.172.60.1']));

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'employee_leg_uuid' => 'aleg-b11-100',
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
    ]);

    $payload = [
        'CallUUID' => 'aleg-b11-100',
        'RecordingID' => 'rec-b11-100',
        'RecordUrl' => 'https://media.plivo.com/v1/Account/MA1/Recording/rec-b11-100.mp3?token=secret-query',
        'RecordingDuration' => '42',
        'RecordingFormat' => 'mp3',
    ];

    $headers = signRecordingWebhook('/webhooks/plivo/recording', $payload);

    $res1 = $this->withHeaders($headers)->post('/webhooks/plivo/recording', $payload);
    $res1->assertStatus(202)->assertJson(['status' => 'ok', 'recording_status' => 'pending']);

    Queue::assertPushed(IngestCallRecordingJob::class, 1);

    $recording = BranchScope::withoutBranchScope(fn () => Recording::query()->where('provider_recording_id', 'rec-b11-100')->first());
    expect($recording)->not->toBeNull()
        ->and($recording->branch_id)->toBe($branch->id)
        ->and($recording->call_id)->toBe($call->id)
        ->and($recording->duration)->toBe(42)
        ->and($recording->status)->toBe(RecordingStatus::Pending)
        ->and($recording->storage_key)->toBeNull();

    // Ensure RecordUrl query token was NOT saved in webhook_events.payload
    $event = \App\Models\WebhookEvent::query()->where('unique_key', 'plivo:recording:rec-b11-100:aleg-b11-100')->first();
    expect($event)->not->toBeNull()
        ->and(json_encode($event->payload))->not->toContain('secret-query');

    // Mark recording stored and resend duplicate webhook -> returns 200 without creating new row or re-dispatching
    $recording->forceFill([
        'status' => RecordingStatus::Stored,
        'storage_key' => "recordings/{$branch->id}/{$call->id}.mp3",
    ])->save();

    $res2 = $this->withHeaders($headers)->post('/webhooks/plivo/recording', $payload);
    $res2->assertStatus(200)->assertJson(['status' => 'ok', 'recording_status' => 'stored']);

    expect(BranchScope::withoutBranchScope(fn () => Recording::query()->count()))->toBe(1);
    Queue::assertPushed(IngestCallRecordingJob::class, 1);
});

it('rejects recording webhook associated with wrong call or missing call', function () {
    Queue::fake();
    app()->instance(RecordingUrlValidator::class, new RecordingUrlValidator(static fn (): array => ['54.172.60.1']));

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call1 = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'employee_leg_uuid' => 'aleg-mismatch-1',
    ]);
    $call2 = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'employee_leg_uuid' => 'aleg-mismatch-2',
    ]);

    Recording::query()->create([
        'branch_id' => $branch->id,
        'call_id' => $call1->id,
        'provider_recording_id' => 'rec-shared-id',
        'status' => RecordingStatus::Pending,
        'file_format' => 'mp3',
        'created_at' => CarbonImmutable::now('UTC'),
    ]);

    $payloadMismatch = [
        'CallUUID' => 'aleg-mismatch-2',
        'RecordingID' => 'rec-shared-id',
        'RecordUrl' => 'https://media.plivo.com/v1/Account/MA1/Recording/rec-shared-id.mp3',
    ];
    $this->withHeaders(signRecordingWebhook('/webhooks/plivo/recording', $payloadMismatch))
        ->post('/webhooks/plivo/recording', $payloadMismatch)
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    $payloadMissing = [
        'CallUUID' => 'aleg-does-not-exist',
        'RecordingID' => 'rec-missing-call',
        'RecordUrl' => 'https://media.plivo.com/v1/Account/MA1/Recording/rec-missing-call.mp3',
    ];
    $this->withHeaders(signRecordingWebhook('/webhooks/plivo/recording', $payloadMissing))
        ->post('/webhooks/plivo/recording', $payloadMissing)
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'NOT_FOUND');

    Queue::assertNothingPushed();
});

it('ingests MP3 and WAV recordings privately, preserves unmatched unassigned inbound branch keys, and cleans temp files', function () {
    Storage::fake('s3');
    app()->instance(RecordingUrlValidator::class, new RecordingUrlValidator(static fn (): array => ['54.172.60.1']));

    Http::fake([
        'https://media.plivo.com/*.mp3' => Http::response(sampleMp3Bytes(), 200, ['Content-Type' => 'audio/mpeg']),
        'https://media.plivo.com/*.wav' => Http::response(sampleWavBytes(), 200, ['Content-Type' => 'audio/wav']),
    ]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $matchedCall = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
    ]);
    $unmatchedInbound = BranchScope::withoutBranchScope(fn () => Call::factory()->create([
        'branch_id' => null,
        'employee_id' => null,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Unanswered,
    ]));

    $recMp3 = Recording::query()->create([
        'branch_id' => $branch->id,
        'call_id' => $matchedCall->id,
        'provider_recording_id' => 'rec-mp3-1',
        'status' => RecordingStatus::Pending,
        'file_format' => 'mp3',
        'duration' => 31,
        'created_at' => CarbonImmutable::now('UTC'),
    ]);

    $recUnmatchedWav = BranchScope::withoutBranchScope(fn () => Recording::query()->create([
        'branch_id' => null,
        'call_id' => $unmatchedInbound->id,
        'provider_recording_id' => 'rec-wav-unassigned',
        'status' => RecordingStatus::Pending,
        'file_format' => 'wav',
        'duration' => 15,
        'created_at' => CarbonImmutable::now('UTC'),
    ]));

    $beforeTemps = glob(sys_get_temp_dir().'/myconnect-rec-*') ?: [];

    $ingester = app(IngestCallRecording::class);
    $ingester->ingest($recMp3->id, 'https://media.plivo.com/rec1.mp3');
    $ingester->ingest($recUnmatchedWav->id, 'https://media.plivo.com/rec2.wav');

    $afterTemps = glob(sys_get_temp_dir().'/myconnect-rec-*') ?: [];
    expect(count($afterTemps))->toBe(count($beforeTemps));

    $recMp3->refresh();
    $expectedMp3Key = "recordings/{$branch->id}/{$matchedCall->id}.mp3";
    expect($recMp3->status)->toBe(RecordingStatus::Stored)
        ->and($recMp3->storage_key)->toBe($expectedMp3Key)
        ->and($recMp3->mime_type)->toBe('audio/mpeg')
        ->and($recMp3->size_bytes)->toBe(strlen(sampleMp3Bytes()))
        ->and($recMp3->stored_at)->not->toBeNull();
    Storage::disk('s3')->assertExists($expectedMp3Key);

    $recUnmatchedWav = BranchScope::withoutBranchScope(fn () => $recUnmatchedWav->fresh());
    $expectedWavKey = "recordings/unassigned/{$unmatchedInbound->id}.wav";
    expect($recUnmatchedWav->branch_id)->toBeNull()
        ->and($recUnmatchedWav->status)->toBe(RecordingStatus::Stored)
        ->and($recUnmatchedWav->storage_key)->toBe($expectedWavKey)
        ->and($recUnmatchedWav->mime_type)->toBe('audio/wav');
    Storage::disk('s3')->assertExists($expectedWavKey);
});

it('blocks SSRF URLs, private DNS targets, HTTP redirects, invalid payloads, and upload failures without marking stored', function () {
    Storage::fake('s3');
    Log::spy();

    // 1. Direct URL validation blocks HTTP, embedded creds, unapproved host, and private/metadata IPs
    $validator = new RecordingUrlValidator(static fn (string $host): array => match ($host) {
        'localhost.plivo.com' => ['127.0.0.1'],
        'metadata.plivo.com' => ['169.254.169.254'],
        'intranet.plivo.com' => ['10.20.0.5'],
        'cgnat.plivo.com' => ['100.64.1.2'],
        'v6loopback.plivo.com' => ['::1'],
        default => ['54.172.60.1'],
    });

    foreach ([
        'http://media.plivo.com/rec.mp3',
        'https://user:pass@media.plivo.com/rec.mp3',
        'https://media.plivo.com:8443/rec.mp3',
        'https://evil.example.com/rec.mp3',
        'https://localhost.plivo.com/rec.mp3',
        'https://metadata.plivo.com/latest/meta-data',
        'https://intranet.plivo.com/secret',
        'https://cgnat.plivo.com/rec.mp3',
        'https://v6loopback.plivo.com/rec.mp3',
    ] as $unsafeUrl) {
        expect(fn () => $validator->validate($unsafeUrl))->toThrow(InvalidArgumentException::class);
    }

    expect($validator->validate('https://media.plivo.com/v1/Account/A1/Recording/r1.mp3'))
        ->toBe('https://media.plivo.com/v1/Account/A1/Recording/r1.mp3');

    // 2. Ingestion rejects redirects (302) & fake HTML MIME payloads safely
    app()->instance(RecordingUrlValidator::class, $validator);

    Http::fake([
        'https://media.plivo.com/redirect.mp3' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']),
        'https://media.plivo.com/fake-html.mp3' => Http::response('<html><body>not audio</body></html>', 200, ['Content-Type' => 'audio/mpeg']),
    ]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create(['branch_id' => $branch->id, 'employee_id' => $emp->id]);

    $recRedirect = Recording::query()->create([
        'branch_id' => $branch->id,
        'call_id' => $call->id,
        'provider_recording_id' => 'rec-redirect',
        'status' => RecordingStatus::Pending,
        'created_at' => CarbonImmutable::now('UTC'),
    ]);
    app(IngestCallRecording::class)->ingest($recRedirect->id, 'https://media.plivo.com/redirect.mp3');
    expect($recRedirect->fresh()->status)->toBe(RecordingStatus::Failed)
        ->and($recRedirect->fresh()->failure_reason)->toBe('unexpected_redirect')
        ->and($recRedirect->fresh()->storage_key)->toBeNull();

    $recFakeAudio = Recording::query()->create([
        'branch_id' => $branch->id,
        'call_id' => $call->id,
        'provider_recording_id' => 'rec-fake-audio',
        'status' => RecordingStatus::Pending,
        'created_at' => CarbonImmutable::now('UTC'),
    ]);
    app(IngestCallRecording::class)->ingest($recFakeAudio->id, 'https://media.plivo.com/fake-html.mp3');
    expect($recFakeAudio->fresh()->status)->toBe(RecordingStatus::Failed)
        ->and($recFakeAudio->fresh()->failure_reason)->toBe('invalid_audio_format')
        ->and($recFakeAudio->fresh()->storage_key)->toBeNull();

    // 3. Failed S3 upload must throw for retry without setting status=stored
    Http::fake([
        'https://media.plivo.com/valid-fail-s3.mp3' => Http::response(sampleMp3Bytes(), 200, ['Content-Type' => 'audio/mpeg']),
    ]);
    $failingDisk = Mockery::mock();
    $failingDisk->shouldReceive('put')->once()->andReturn(false);
    Storage::shouldReceive('disk')->with('s3')->andReturn($failingDisk);

    $recS3Fail = Recording::query()->create([
        'branch_id' => $branch->id,
        'call_id' => $call->id,
        'provider_recording_id' => 'rec-s3-fail',
        'status' => RecordingStatus::Pending,
        'created_at' => CarbonImmutable::now('UTC'),
    ]);

    expect(fn () => app(IngestCallRecording::class)->ingest($recS3Fail->id, 'https://media.plivo.com/valid-fail-s3.mp3'))
        ->toThrow(RuntimeException::class);

    expect($recS3Fail->fresh()->status)->toBe(RecordingStatus::Pending)
        ->and($recS3Fail->fresh()->storage_key)->toBeNull();
});

it('supports configurable recording retention purge without hardcoded retention assumptions', function () {
    Storage::fake('s3');
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $callOld = Call::factory()->create(['branch_id' => $branch->id, 'employee_id' => $emp->id]);
    $callRecent = Call::factory()->create(['branch_id' => $branch->id, 'employee_id' => $emp->id]);

    $oldKey = "recordings/{$branch->id}/{$callOld->id}.mp3";
    $recentKey = "recordings/{$branch->id}/{$callRecent->id}.mp3";
    Storage::disk('s3')->put($oldKey, sampleMp3Bytes());
    Storage::disk('s3')->put($recentKey, sampleMp3Bytes());

    Recording::query()->create([
        'branch_id' => $branch->id,
        'call_id' => $callOld->id,
        'provider_recording_id' => 'rec-old',
        'storage_key' => $oldKey,
        'status' => RecordingStatus::Stored,
        'stored_at' => CarbonImmutable::now('UTC')->subDays(45),
        'created_at' => CarbonImmutable::now('UTC')->subDays(45),
    ]);
    Recording::query()->create([
        'branch_id' => $branch->id,
        'call_id' => $callRecent->id,
        'provider_recording_id' => 'rec-recent',
        'storage_key' => $recentKey,
        'status' => RecordingStatus::Stored,
        'stored_at' => CarbonImmutable::now('UTC')->subDays(5),
        'created_at' => CarbonImmutable::now('UTC')->subDays(5),
    ]);

    // Without retention configured -> skips safely
    config(['myconnect.recordings.retention_days' => null]);
    $this->artisan('recordings:purge-expired')->assertExitCode(0);
    Storage::disk('s3')->assertExists($oldKey);

    // Dry run -> keeps both
    $this->artisan('recordings:purge-expired --days=30 --dry-run')->assertExitCode(0);
    Storage::disk('s3')->assertExists($oldKey);

    // Real purge -> deletes old from S3 and DB, preserves recent
    $this->artisan('recordings:purge-expired --days=30')->assertExitCode(0);
    Storage::disk('s3')->assertMissing($oldKey);
    Storage::disk('s3')->assertExists($recentKey);
    expect(Recording::query()->count())->toBe(1);
});
