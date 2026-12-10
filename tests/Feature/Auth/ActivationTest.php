<?php

use App\Actions\Auth\ActivateEmployeeAction;
use App\Models\ActivationCode;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Spectator\Spectator;

uses(RefreshDatabase::class);

beforeEach(function () {
    Spectator::using('openapi.yaml');
});

it('activates an employee account, hashes password, marks code used, and issues a Sanctum token', function () {
    $branch = Branch::factory()->create();
    $team = Team::factory()->create(['branch_id' => $branch->id]);
    $employee = User::factory()->employee()->unactivated()->create([
        'branch_id' => $branch->id,
        'team_id' => $team->id,
        'email' => 'emp101@myconnect.test',
        'employee_code' => 'EMP101',
        'extension' => '101',
    ]);

    $activationCode = ActivationCode::factory()->create([
        'user_id' => $employee->id,
        'code_hash' => Hash::make('ACTIVATE99'),
        'expires_at' => now()->addHours(72),
        'used_at' => null,
    ]);

    $response = $this->postJson('/api/v1/auth/activate', [
        'employee_identifier' => 'emp101',
        'activation_code' => 'ACTIVATE99',
        'password' => 'StrongPass123',
        'device_name' => 'Pixel 8 Pro',
    ]);

    $response->assertValidRequest()
        ->assertValidResponse(200);

    $token = $response->json('token');
    expect($token)->toBeString()->not->toBeEmpty()
        ->and($response->json('profile.id'))->toBe((string) $employee->id)
        ->and($response->json('profile.branch.id'))->toBe((string) $branch->id)
        ->and($response->json('profile.team.id'))->toBe((string) $team->id);

    $employee->refresh();
    $activationCode->refresh();

    expect($employee->password)->not->toBe('StrongPass123')
        ->and(Hash::check('StrongPass123', $employee->password))->toBeTrue()
        ->and($activationCode->used_at)->not->toBeNull()
        ->and($employee->tokens()->where('name', 'Pixel 8 Pro')->exists())->toBeTrue();

    // Issued token authenticates protected endpoints
    $this->withToken($token)
        ->getJson('/api/v1/me')
        ->assertValidResponse(200);
});

it('rejects an incorrect activation code with 422 VALIDATION_FAILED', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->unactivated()->create([
        'branch_id' => $branch->id,
        'email' => 'emp102@myconnect.test',
    ]);

    ActivationCode::factory()->create([
        'user_id' => $employee->id,
        'code_hash' => Hash::make('CORRECT12'),
        'expires_at' => now()->addHours(72),
    ]);

    $response = $this->postJson('/api/v1/auth/activate', [
        'employee_identifier' => 'emp102@myconnect.test',
        'activation_code' => 'WRONG999',
        'password' => 'StrongPass123',
        'device_name' => 'Android',
    ]);

    $response->assertValidRequest()
        ->assertValidResponse(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['error' => ['code', 'message', 'details' => ['fields' => ['activation_code']]]]);
});

it('rejects an expired activation code', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->unactivated()->create([
        'branch_id' => $branch->id,
        'email' => 'expired@myconnect.test',
    ]);

    ActivationCode::factory()->create([
        'user_id' => $employee->id,
        'code_hash' => Hash::make('EXPIRED1'),
        'expires_at' => now()->subMinute(),
    ]);

    $response = $this->postJson('/api/v1/auth/activate', [
        'employee_identifier' => 'expired@myconnect.test',
        'activation_code' => 'EXPIRED1',
        'password' => 'StrongPass123',
    ]);

    $response->assertValidRequest()
        ->assertValidResponse(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('does not activate a disabled employee or consume its one-time code', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->unactivated()->create([
        'branch_id' => $branch->id,
        'email' => 'disabled-activate@myconnect.test',
        'is_active' => false,
    ]);
    $code = ActivationCode::factory()->create([
        'user_id' => $employee->id,
        'code_hash' => Hash::make('DISABLED1'),
        'expires_at' => now()->addHours(72),
    ]);

    $this->postJson('/api/v1/auth/activate', [
        'employee_identifier' => $employee->email,
        'activation_code' => 'DISABLED1',
        'password' => 'StrongPass123',
    ])->assertValidResponse(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    expect($employee->fresh()->password)->toBeNull()
        ->and($code->fresh()->used_at)->toBeNull()
        ->and($employee->tokens()->count())->toBe(0);
});

it('rejects a reused activation code and prevents concurrent reuse', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->unactivated()->create([
        'branch_id' => $branch->id,
        'email' => 'reuse@myconnect.test',
    ]);

    ActivationCode::factory()->create([
        'user_id' => $employee->id,
        'code_hash' => Hash::make('ONETIME1'),
        'expires_at' => now()->addHours(72),
    ]);

    $this->postJson('/api/v1/auth/activate', [
        'employee_identifier' => 'reuse@myconnect.test',
        'activation_code' => 'ONETIME1',
        'password' => 'FirstPass123',
        'device_name' => 'Device 1',
    ])->assertValidResponse(200);

    // Second HTTP attempt must fail
    $this->postJson('/api/v1/auth/activate', [
        'employee_identifier' => 'reuse@myconnect.test',
        'activation_code' => 'ONETIME1',
        'password' => 'SecondPass123',
        'device_name' => 'Device 2',
    ])->assertValidResponse(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    // Direct concurrent-style second action invocation must also throw ValidationException
    $action = app(ActivateEmployeeAction::class);
    expect(fn () => $action->execute('reuse@myconnect.test', 'ONETIME1', 'ThirdPass123', 'Device 3'))
        ->toThrow(ValidationException::class);

    expect($employee->tokens()->count())->toBe(1);
});

it('rejects an invalid password shorter than 8 characters', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->unactivated()->create([
        'branch_id' => $branch->id,
        'email' => 'shortpass@myconnect.test',
    ]);

    ActivationCode::factory()->create([
        'user_id' => $employee->id,
        'code_hash' => Hash::make('VALID123'),
    ]);

    $response = $this->postJson('/api/v1/auth/activate', [
        'employee_identifier' => 'shortpass@myconnect.test',
        'activation_code' => 'VALID123',
        'password' => 'short',
    ]);

    $response->assertValidResponse(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['error' => ['details' => ['fields' => ['password']]]]);
});

it('rate limits repeated activation attempts to 5 per minute per IP and normalized identifier', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/auth/activate', [
            'employee_identifier' => 'ThrottleAct@myconnect.test',
            'activation_code' => 'WRONG000',
            'password' => 'StrongPass123',
        ])->assertStatus(422);
    }

    // Normalized identifier (lowercase + surrounding whitespace) hits the same limiter bucket
    $this->postJson('/api/v1/auth/activate', [
        'employee_identifier' => '  throttleact@myconnect.test ',
        'activation_code' => 'WRONG000',
        'password' => 'StrongPass123',
    ])->assertValidResponse(429)
        ->assertJsonPath('error.code', 'RATE_LIMITED');
});
