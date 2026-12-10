<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\RecordingStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Recording;
use App\Models\Scopes\BranchScope;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function fakeS3PresignedStorage(): void
{
    Storage::fake('s3');
    Storage::disk('s3')->buildTemporaryUrlsUsing(function (string $path, DateTimeInterface $expiration): string {
        return 'https://s3.ap-south-1.amazonaws.com/myconnect-recordings-private/'.ltrim($path, '/')
            .'?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Expires=300';
    });
}

it('issues 5-minute presigned URLs only to active super_admin and same-branch branch_admin while denying all other roles', function () {
    fakeS3PresignedStorage();
    Log::spy();

    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $teamA = Team::factory()->create(['branch_id' => $branchA->id]);

    $superAdmin = User::factory()->superAdmin()->create(['is_active' => true]);
    $branchAdminA = User::factory()->branchAdmin()->create(['branch_id' => $branchA->id, 'is_active' => true]);
    $branchAdminB = User::factory()->branchAdmin()->create(['branch_id' => $branchB->id, 'is_active' => true]);
    $teamLeaderA = User::factory()->teamLeader()->create(['branch_id' => $branchA->id, 'team_id' => $teamA->id, 'is_active' => true]);
    $employeeOwner = User::factory()->employee()->create(['branch_id' => $branchA->id, 'team_id' => $teamA->id, 'is_active' => true]);
    $inactiveAdmin = User::factory()->branchAdmin()->create(['branch_id' => $branchA->id, 'is_active' => false]);

    $callA = Call::factory()->create([
        'branch_id' => $branchA->id,
        'employee_id' => $employeeOwner->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
    ]);
    $keyA = "recordings/{$branchA->id}/{$callA->id}.mp3";
    Storage::disk('s3')->put($keyA, 'ID3-dummy');

    $recordingA = Recording::query()->create([
        'branch_id' => $branchA->id,
        'call_id' => $callA->id,
        'provider_recording_id' => 'rec-admin-a',
        'storage_key' => $keyA,
        'status' => RecordingStatus::Stored,
        'file_format' => 'mp3',
        'mime_type' => 'audio/mpeg',
        'size_bytes' => 1024,
        'duration' => 64,
        'stored_at' => CarbonImmutable::now('UTC'),
        'created_at' => CarbonImmutable::now('UTC'),
    ]);

    // Unmatched inbound recording (branch_id = null)
    $unmatchedCall = BranchScope::withoutBranchScope(fn () => Call::factory()->create([
        'branch_id' => null,
        'employee_id' => null,
        'direction' => CallDirection::Inbound,
        'status' => CallStatus::Unanswered,
    ]));
    $unmatchedKey = "recordings/unassigned/{$unmatchedCall->id}.mp3";
    Storage::disk('s3')->put($unmatchedKey, 'ID3-dummy');
    BranchScope::withoutBranchScope(fn () => Recording::query()->create([
        'branch_id' => null,
        'call_id' => $unmatchedCall->id,
        'provider_recording_id' => 'rec-unassigned-1',
        'storage_key' => $unmatchedKey,
        'status' => RecordingStatus::Stored,
        'file_format' => 'mp3',
        'mime_type' => 'audio/mpeg',
        'size_bytes' => 512,
        'duration' => 12,
        'stored_at' => CarbonImmutable::now('UTC'),
        'created_at' => CarbonImmutable::now('UTC'),
    ]));

    // 1. Unauthenticated -> 401
    $this->getJson("/api/v1/admin/calls/{$callA->id}/recording")->assertStatus(401);

    // 2. Call owner (employee) -> 403
    Sanctum::actingAs($employeeOwner);
    $this->getJson("/api/v1/admin/calls/{$callA->id}/recording")
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'FORBIDDEN');

    // 3. Same-branch team_leader -> 403
    Sanctum::actingAs($teamLeaderA);
    $this->getJson("/api/v1/admin/calls/{$callA->id}/recording")
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'FORBIDDEN');

    // 4. Cross-branch branch_admin -> 404 (BranchScope blocks call resolution)
    Sanctum::actingAs($branchAdminB);
    $this->getJson("/api/v1/admin/calls/{$callA->id}/recording")->assertStatus(404);

    // 5. Branch admin accessing unassigned inbound recording -> 404
    Sanctum::actingAs($branchAdminA);
    $this->getJson("/api/v1/admin/calls/{$unmatchedCall->id}/recording")->assertStatus(404);

    // 6. Inactive branch_admin -> 403
    Sanctum::actingAs($inactiveAdmin);
    $this->getJson("/api/v1/admin/calls/{$callA->id}/recording")->assertStatus(403);

    // 7. Same-branch active branch_admin -> 200 + 5-min presigned URL
    Sanctum::actingAs($branchAdminA);
    $baRes = $this->getJson("/api/v1/admin/calls/{$callA->id}/recording");
    $baRes->assertStatus(200)
        ->assertJsonPath('recording.id', $recordingA->id)
        ->assertJsonPath('recording.call_id', $callA->id)
        ->assertJsonPath('recording.duration_seconds', 64)
        ->assertJsonPath('recording.file_format', 'mp3');
    expect($baRes->json('recording.playback_url'))->toContain($keyA);
    $expiresAt = CarbonImmutable::parse($baRes->json('recording.expires_at'));
    expect(CarbonImmutable::now('UTC')->diffInSeconds($expiresAt))->toBeGreaterThan(250)->toBeLessThanOrEqual(305);

    // 8. Active super_admin -> 200 on both matched branch call & unassigned inbound call
    Sanctum::actingAs($superAdmin);
    $this->getJson("/api/v1/admin/calls/{$callA->id}/recording")->assertStatus(200);
    $saUnmatched = $this->getJson("/api/v1/admin/calls/{$unmatchedCall->id}/recording");
    $saUnmatched->assertStatus(200);
    expect($saUnmatched->json('recording.playback_url'))->toContain($unmatchedKey);

    // Audit log recorded WITHOUT leaking playback_url or storage_key
    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context) use ($keyA): bool {
        if ($message !== 'Authorized admin recording playback URL issued') {
            return false;
        }

        $serialized = json_encode($context);

        return is_string($serialized)
            && ! str_contains($serialized, 'X-Amz-Algorithm')
            && ! str_contains($serialized, $keyA);
    })->times(3);
});

it('never leaks recording keys, provider IDs, or playback URLs in employee CallResource endpoints', function () {
    fakeS3PresignedStorage();

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Ended,
    ]);

    Recording::query()->create([
        'branch_id' => $branch->id,
        'call_id' => $call->id,
        'provider_recording_id' => 'rec-secret-provider-999',
        'storage_key' => "recordings/{$branch->id}/{$call->id}.mp3",
        'status' => RecordingStatus::Stored,
        'created_at' => CarbonImmutable::now('UTC'),
    ]);

    Sanctum::actingAs($emp);
    $detail = $this->getJson("/api/v1/calls/{$call->id}")->assertStatus(200)->getContent();
    $list = $this->getJson('/api/v1/calls')->assertStatus(200)->getContent();

    foreach ([$detail, $list] as $body) {
        expect((string) $body)
            ->not->toContain('storage_key')
            ->not->toContain('playback_url')
            ->not->toContain('rec-secret-provider-999')
            ->not->toContain("recordings/{$branch->id}");
    }
});

it('returns 404 for pending or failed recordings without issuing presigned URLs', function () {
    fakeS3PresignedStorage();

    $branch = Branch::factory()->create();
    $admin = User::factory()->branchAdmin()->create(['branch_id' => $branch->id]);
    $call = Call::factory()->create(['branch_id' => $branch->id]);

    Recording::query()->create([
        'branch_id' => $branch->id,
        'call_id' => $call->id,
        'provider_recording_id' => 'rec-pending-404',
        'storage_key' => null,
        'status' => RecordingStatus::Pending,
        'created_at' => CarbonImmutable::now('UTC'),
    ]);

    Sanctum::actingAs($admin);
    $this->getJson("/api/v1/admin/calls/{$call->id}/recording")->assertStatus(404);
});
