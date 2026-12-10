<?php

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class LoginEmployeeAction
{
    public function __construct(
        private readonly FindUserByIdentifier $findUserByIdentifier,
    ) {}

    /**
     * Authenticate an activated employee and issue a Sanctum personal access token.
     *
     * @return array{token: string, user: User}
     *
     * @throws AuthenticationException
     */
    public function execute(
        string $employeeIdentifier,
        string $password,
        ?string $deviceName = null,
    ): array {
        return DB::transaction(function () use ($employeeIdentifier, $password, $deviceName): array {
            // Locking serializes login with account deactivation, whose model hook revokes tokens.
            $user = $this->findUserByIdentifier->execute($employeeIdentifier, lockForUpdate: true);

            if ($user === null || ! $user->is_active || $user->password === null || ! Hash::check($password, $user->password)) {
                throw new AuthenticationException('Invalid credentials.');
            }

            $tokenName = trim((string) $deviceName) !== '' ? trim((string) $deviceName) : 'mobile';
            $token = $user->createToken($tokenName)->plainTextToken;

            return [
                'token' => $token,
                'user' => $user->load(['branch', 'team']),
            ];
        });
    }
}
