<?php

use App\Enums\DevicePlatform;
use App\Models\Branch;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

it('registers, upserts, and removes own FCM device tokens without duplicates', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->create(['branch_id' => $branch->id]);

    Sanctum::actingAs($employee);

    $this->postJson('/api/v1/me/devices', [
        'fcm_token' => 'device-token-1',
        'platform' => 'android',
    ])->assertValidRequest()->assertValidResponse(204);

    // Upsert same token with updated platform prevents duplicate rows
    $this->postJson('/api/v1/me/devices', [
        'fcm_token' => 'device-token-1',
        'platform' => 'ios',
    ])->assertValidRequest()->assertValidResponse(204);

    expect(DeviceToken::where('fcm_token', 'device-token-1')->count())->toBe(1)
        ->and(DeviceToken::where('fcm_token', 'device-token-1')->first()->platform)->toBe(DevicePlatform::Ios);

    $this->deleteJson('/api/v1/me/devices?fcm_token=device-token-1')
        ->assertValidRequest()
        ->assertValidResponse(204);

    expect(DeviceToken::where('fcm_token', 'device-token-1')->exists())->toBeFalse();
});

it('transfers device ownership safely on upsert and prevents removing another users device token', function () {
    $branch = Branch::factory()->create();
    $employeeA = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $employeeB = User::factory()->employee()->create(['branch_id' => $branch->id]);

    DeviceToken::factory()->create([
        'user_id' => $employeeA->id,
        'fcm_token' => 'shared-device-token',
        'platform' => DevicePlatform::Android,
    ]);

    DeviceToken::factory()->create([
        'user_id' => $employeeA->id,
        'fcm_token' => 'emp-a-private-token',
        'platform' => DevicePlatform::Android,
    ]);

    Sanctum::actingAs($employeeB);

    // Employee B cannot delete Employee A's token
    $this->deleteJson('/api/v1/me/devices?fcm_token=emp-a-private-token')
        ->assertValidRequest()
        ->assertValidResponse(204);

    expect(DeviceToken::where('fcm_token', 'emp-a-private-token')->exists())->toBeTrue();

    // Employee B registering shared-device-token transfers ownership without creating duplicates
    $this->postJson('/api/v1/me/devices', [
        'fcm_token' => 'shared-device-token',
        'platform' => 'android',
    ])->assertValidRequest()->assertValidResponse(204);

    expect(DeviceToken::where('fcm_token', 'shared-device-token')->count())->toBe(1)
        ->and(DeviceToken::where('fcm_token', 'shared-device-token')->first()->user_id)->toBe($employeeB->id);
});

it('validates platform enum and requires authentication for device routes', function () {
    $this->postJson('/api/v1/me/devices', [
        'fcm_token' => 'token-unauth',
        'platform' => 'android',
    ])->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $this->deleteJson('/api/v1/me/devices?fcm_token=token-unauth')
        ->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $employee = User::factory()->employee()->create();
    Sanctum::actingAs($employee);

    $this->postJson('/api/v1/me/devices', [
        'fcm_token' => 'token-invalid-platform',
        'platform' => 'windows_phone',
    ])->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['error' => ['details' => ['fields' => ['platform']]]]);
});
