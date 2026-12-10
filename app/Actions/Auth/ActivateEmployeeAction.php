<?php

namespace App\Actions\Auth;

use App\Models\ActivationCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ActivateEmployeeAction
{
    public function __construct(
        private readonly FindUserByIdentifier $findUserByIdentifier,
    ) {}

    /**
     * Activate an employee account atomically using a one-time hashed activation code.
     *
     * @return array{token: string, user: User}
     *
     * @throws ValidationException
     */
    public function execute(
        string $employeeIdentifier,
        string $plainActivationCode,
        string $password,
        ?string $deviceName = null,
    ): array {
        return DB::transaction(function () use ($employeeIdentifier, $plainActivationCode, $password, $deviceName): array {
            $user = $this->findUserByIdentifier->execute($employeeIdentifier, lockForUpdate: true);

            if ($user === null) {
                $this->failActivation();
            }

            // Disabled accounts must never be reactivated with an old code.
            // Keep the generic activation-code response to avoid leaking account state.
            if (! $user->is_active) {
                $this->failActivation();
            }

            $candidateCodes = ActivationCode::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->orderByDesc('id')
                ->get();

            $matchedCode = $candidateCodes->first(
                fn (ActivationCode $code): bool => Hash::check($plainActivationCode, $code->code_hash)
            );

            if ($matchedCode === null) {
                $this->failActivation();
            }

            ActivationCode::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            $user->forceFill([
                'password' => $password,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();

            $tokenName = trim((string) $deviceName) !== '' ? trim((string) $deviceName) : 'mobile';
            $token = $user->createToken($tokenName)->plainTextToken;

            return [
                'token' => $token,
                'user' => $user->fresh(['branch', 'team']),
            ];
        });
    }

    /**
     * @throws ValidationException
     */
    private function failActivation(): never
    {
        throw ValidationException::withMessages([
            'activation_code' => ['The activation code is invalid or has expired.'],
        ]);
    }
}
