<?php

use App\Enums\DevicePlatform;
use App\Models\Branch;
use App\Models\DeviceToken;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

it('logs in an activated employee by email or employee_code and returns AuthSession', function () {
    $branch = Branch::factory()->create();
    $team = Team::factory()->create(['branch_id' => $branch->id]);
    $employee = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'team_id' => $team->id,
        'email' => 'emp101@myconnect.test',
        'employee_code' => 'EMP101',
        'password' => Hash::make('SecretPass123'),
        'extension' => '101',
    ]);

    $emailLogin = $this->postJson('/api/v1/auth/login', [
        'employee_identifier' => 'EMP101@myconnect.test',
        'password' => 'SecretPass123',
        'device_name' => 'Moto G',
    ]);

    $emailLogin->assertValidRequest()
        ->assertValidResponse(200);

    expect($emailLogin->json('token'))->toBeString()->not->toBeEmpty()
        ->and($emailLogin->json('profile.id'))->toBe((string) $employee->id)
        ->and($emailLogin->json('profile.extension'))->toBe('101');

    $codeLogin = $this->postJson('/api/v1/auth/login', [
        'employee_identifier' => 'emp101',
        'password' => 'SecretPass123',
        'device_name' => 'OnePlus',
    ]);

    $codeLogin->assertValidRequest()
        ->assertValidResponse(200);

    expect($employee->tokens()->count())->toBe(2);
});

it('rejects incorrect credentials and unactivated accounts with the same generic 401 error', function () {
    $branch = Branch::factory()->create();
    User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'email' => 'active@myconnect.test',
        'password' => Hash::make('CorrectPass123'),
    ]);

    User::factory()->employee()->unactivated()->create([
        'branch_id' => $branch->id,
        'email' => 'unactivated@myconnect.test',
    ]);

    $wrongPass = $this->postJson('/api/v1/auth/login', [
        'employee_identifier' => 'active@myconnect.test',
        'password' => 'WrongPass123',
    ]);

    $unactivated = $this->postJson('/api/v1/auth/login', [
        'employee_identifier' => 'unactivated@myconnect.test',
        'password' => 'AnyPass123',
    ]);

    $unknown = $this->postJson('/api/v1/auth/login', [
        'employee_identifier' => 'missing@myconnect.test',
        'password' => 'AnyPass123',
    ]);

    $wrongPass->assertValidRequest()->assertValidResponse(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    $unactivated->assertValidRequest()->assertValidResponse(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    $unknown->assertValidRequest()->assertValidResponse(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');

    expect($wrongPass->json('error.message'))
        ->toBe($unactivated->json('error.message'))
        ->toBe($unknown->json('error.message'));
});

it('rejects a disabled employee login without issuing a new token', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'email' => 'disabled-login@myconnect.test',
        'password' => Hash::make('CorrectPass123'),
        'is_active' => false,
    ]);

    $this->postJson('/api/v1/auth/login', [
        'employee_identifier' => $employee->email,
        'password' => 'CorrectPass123',
    ])->assertValidResponse(401)
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    expect($employee->tokens()->count())->toBe(0);
});

it('rate limits login attempts after 5 tries per minute per IP and normalized identifier', function () {
    $branch = Branch::factory()->create();
    User::factory()->employee()->create([
        'branch_id' => $branch->id,
        'email' => 'ratelimit@myconnect.test',
        'password' => Hash::make('CorrectPass123'),
    ]);

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/auth/login', [
            'employee_identifier' => 'RateLimit@myconnect.test',
            'password' => 'WrongPass',
        ])->assertStatus(401);
    }

    $blocked = $this->postJson('/api/v1/auth/login', [
        'employee_identifier' => ' ratelimit@myconnect.test ',
        'password' => 'CorrectPass123',
    ]);

    $blocked->assertValidResponse(429)
        ->assertJsonPath('error.code', 'RATE_LIMITED');

    // A different identifier from the same IP is not rate-limited
    $this->postJson('/api/v1/auth/login', [
        'employee_identifier' => 'other@myconnect.test',
        'password' => 'WrongPass',
    ])->assertStatus(401);
});

it('revokes only the current token on logout, preserves other sessions, and removes only own device token', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $otherEmployee = User::factory()->employee()->create(['branch_id' => $branch->id]);

    $token1 = $employee->createToken('Phone 1')->plainTextToken;
    $token2 = $employee->createToken('Phone 2')->plainTextToken;

    DeviceToken::factory()->create([
        'user_id' => $employee->id,
        'fcm_token' => 'own-fcm-token',
        'platform' => DevicePlatform::Android,
    ]);

    DeviceToken::factory()->create([
        'user_id' => $otherEmployee->id,
        'fcm_token' => 'other-fcm-token',
        'platform' => DevicePlatform::Android,
    ]);

    // Logout with token1 and try supplying own token
    $this->withToken($token1)
        ->postJson('/api/v1/auth/logout', ['fcm_token' => 'own-fcm-token'])
        ->assertValidResponse(204);

    // Clear Sanctum guard cache between requests in the same test
    $this->app['auth']->forgetGuards();

    // Revoked token1 is rejected
    $this->withToken($token1)
        ->getJson('/api/v1/me')
        ->assertValidResponse(401)
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');

    $this->app['auth']->forgetGuards();

    // Other session token2 remains valid, and attempt to remove another user's fcm_token does not remove it
    $this->withToken($token2)
        ->getJson('/api/v1/me')
        ->assertValidResponse(200);

    $this->app['auth']->forgetGuards();

    $this->withToken($token2)
        ->postJson('/api/v1/auth/logout', ['fcm_token' => 'other-fcm-token'])
        ->assertValidResponse(204);

    expect(DeviceToken::where('fcm_token', 'own-fcm-token')->exists())->toBeFalse()
        ->and(DeviceToken::where('fcm_token', 'other-fcm-token')->exists())->toBeTrue();
});
