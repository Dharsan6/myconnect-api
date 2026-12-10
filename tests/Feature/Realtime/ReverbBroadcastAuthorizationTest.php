<?php

use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'local-reverb-key',
        'broadcasting.connections.reverb.secret' => 'local-reverb-secret',
        'broadcasting.connections.reverb.app_id' => 'myconnect',
    ]);

    app(\Illuminate\Broadcasting\BroadcastManager::class)->forgetDrivers();
    require base_path('routes/channels.php');
});

it('authorizes own private-employee.{id} channel with valid Sanctum token and valid Pusher HMAC auth response', function () {
    $branch = Branch::factory()->create();
    $employee = User::factory()->employee()->create(['branch_id' => $branch->id]);

    Sanctum::actingAs($employee);

    $res = $this->postJson('/broadcasting/auth', [
        'socket_id' => '12345.67890',
        'channel_name' => "private-employee.{$employee->id}",
    ]);

    $res->assertOk();
    $expectedSig = hash_hmac('sha256', "12345.67890:private-employee.{$employee->id}", 'local-reverb-secret');
    expect($res->json('auth'))->toBe("local-reverb-key:{$expectedSig}");
});

it('rejects subscribing to another same-branch employee, cross-branch employee, or bypassing via admin roles', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $teamA = Team::factory()->create(['branch_id' => $branchA->id]);

    $empA1 = User::factory()->employee()->create(['branch_id' => $branchA->id, 'team_id' => $teamA->id]);
    $empA2 = User::factory()->employee()->create(['branch_id' => $branchA->id, 'team_id' => $teamA->id]);
    $empB1 = User::factory()->employee()->create(['branch_id' => $branchB->id]);

    $teamLeader = User::factory()->teamLeader()->create(['branch_id' => $branchA->id, 'team_id' => $teamA->id]);
    $branchAdmin = User::factory()->branchAdmin()->create(['branch_id' => $branchA->id]);
    $superAdmin = User::factory()->superAdmin()->create();

    // Same-branch peer rejection
    Sanctum::actingAs($empA1);
    $this->postJson('/broadcasting/auth', [
        'socket_id' => '111.222',
        'channel_name' => "private-employee.{$empA2->id}",
    ])->assertStatus(403);

    // Cross-branch rejection
    $this->postJson('/broadcasting/auth', [
        'socket_id' => '111.222',
        'channel_name' => "private-employee.{$empB1->id}",
    ])->assertStatus(403);

    // Administrative roles must NOT bypass own-channel rule
    foreach ([$teamLeader, $branchAdmin, $superAdmin] as $adminUser) {
        Sanctum::actingAs($adminUser);
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '111.222',
            'channel_name' => "private-employee.{$empA1->id}",
        ])->assertStatus(403);

        // But each can subscribe to their own private-employee.{id}
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '111.222',
            'channel_name' => "private-employee.{$adminUser->id}",
        ])->assertOk();
    }
});

it('rejects unauthenticated, inactive, and revoked Sanctum tokens on /broadcasting/auth', function () {
    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);

    // Unauthenticated
    $this->postJson('/broadcasting/auth', [
        'socket_id' => '111.222',
        'channel_name' => "private-employee.{$emp->id}",
    ])->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');

    // Real bearer token authorized, then revoked after logout
    $plainToken = $emp->createToken('reverb-mobile')->plainTextToken;
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson('/broadcasting/auth', [
            'socket_id' => '111.222',
            'channel_name' => "private-employee.{$emp->id}",
        ])->assertOk();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson('/api/v1/auth/logout')
        ->assertNoContent();

    // Clear Sanctum cached guard state cleanly to simulate fresh HTTP request with revoked token
    app('auth')->forgetGuards();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson('/broadcasting/auth', [
            'socket_id' => '111.222',
            'channel_name' => "private-employee.{$emp->id}",
        ])->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');

    // Inactive employee rejected
    $emp->forceFill(['is_active' => false])->save();
    Sanctum::actingAs($emp->fresh());
    $this->postJson('/broadcasting/auth', [
        'socket_id' => '111.222',
        'channel_name' => "private-employee.{$emp->id}",
    ])->assertStatus(403);
});
