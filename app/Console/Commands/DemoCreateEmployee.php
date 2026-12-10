<?php

namespace App\Console\Commands;

use App\Enums\Availability;
use App\Enums\Role;
use App\Models\ActivationCode;
use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use App\Support\PhoneNormalizer;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates a synthetic demo employee in the specified branch with a unique numeric extension
 * and a 72-hour single-use hashed activation code.
 */
class DemoCreateEmployee extends Command
{
    protected $signature = 'demo:create-employee
        {branchId : Target branch ID}
        {name : Employee full name}
        {phone : Registered phone number in E.164 format (e.g. +919000000199)}
        {--extension= : Optional 3-6 digit unique extension (auto-generated if omitted)}
        {--team= : Optional team ID belonging to the branch}
        {--email= : Optional unique employee email}
        {--role=employee : Role (employee or team_leader)}';

    protected $description = 'Create a demo employee with a unique extension and single-use 72h activation code';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('demo:create-employee is disabled in production.');

            return self::FAILURE;
        }

        $branchId = (int) $this->argument('branchId');
        $name = trim((string) $this->argument('name'));
        $rawPhone = (string) $this->argument('phone');

        $branch = Branch::query()->whereKey($branchId)->first();
        if ($branch === null) {
            $this->error("Branch #{$branchId} not found.");

            return self::FAILURE;
        }

        if ($name === '') {
            $this->error('Employee name cannot be empty.');

            return self::FAILURE;
        }

        $phone = PhoneNormalizer::normalize($rawPhone);
        if ($phone === null) {
            $this->error('Phone number must be valid E.164 format (e.g. +919000000199).');

            return self::FAILURE;
        }

        $roleInput = strtolower(trim((string) $this->option('role')));
        $role = match ($roleInput) {
            Role::Employee->value => Role::Employee,
            Role::TeamLeader->value => Role::TeamLeader,
            default => null,
        };
        if ($role === null) {
            $this->error('Role must be employee or team_leader.');

            return self::FAILURE;
        }

        $teamId = $this->resolveTeamId($branch->id, $this->option('team'));
        if ($teamId === false) {
            return self::FAILURE;
        }

        $requestedExtension = $this->option('extension');
        if ($requestedExtension !== null) {
            $requestedExtension = trim((string) $requestedExtension);
            if (preg_match('/^\d{3,6}$/', $requestedExtension) !== 1) {
                $this->error('Extension must be 3 to 6 digits.');

                return self::FAILURE;
            }
            if (User::query()->where('extension', $requestedExtension)->exists()) {
                $this->error("Extension {$requestedExtension} is already in use.");

                return self::FAILURE;
            }
        }

        $requestedEmail = $this->option('email') !== null ? strtolower(trim((string) $this->option('email'))) : null;
        if ($requestedEmail !== null && User::query()->where('email', $requestedEmail)->exists()) {
            $this->error("Email {$requestedEmail} is already in use.");

            return self::FAILURE;
        }

        $plainCode = Str::upper(Str::random(8));

        for ($attempt = 0; $attempt < 10; $attempt++) {
            try {
                $user = DB::transaction(function () use (
                    $branch,
                    $teamId,
                    $role,
                    $name,
                    $phone,
                    $requestedExtension,
                    $requestedEmail,
                    $plainCode,
                ): User {
                    $extension = $requestedExtension ?? $this->nextAvailableExtension($branch->id);
                    $employeeCode = 'EMP'.$extension;
                    while (User::query()->where('employee_code', $employeeCode)->exists()) {
                        $employeeCode = 'EMP'.$extension.Str::upper(Str::random(2));
                    }

                    $email = $requestedEmail ?? sprintf('emp%s.%s@myconnect.test', $extension, Str::lower(Str::random(4)));
                    if ($requestedEmail === null) {
                        $baseEmail = "emp{$extension}@myconnect.test";
                        $email = User::query()->where('email', $baseEmail)->exists() ? $email : $baseEmail;
                    }

                    $user = User::query()->create([
                        'role' => $role,
                        'branch_id' => $branch->id,
                        'team_id' => $teamId,
                        'name' => $name,
                        'email' => $email,
                        'employee_code' => $employeeCode,
                        'password' => null,
                        'extension' => $extension,
                        'registered_phone' => $phone,
                        'availability' => Availability::Unavailable,
                        'is_active' => true,
                    ]);

                    ActivationCode::query()->create([
                        'user_id' => $user->id,
                        'code_hash' => Hash::make($plainCode),
                        'expires_at' => now('UTC')->addHours(72),
                        'used_at' => null,
                    ]);

                    return $user;
                });

                $this->table(
                    ['User ID', 'Branch', 'Code', 'Email', 'Extension', 'Activation Code (72h)'],
                    [[
                        $user->id,
                        $branch->code,
                        $user->employee_code,
                        $user->email,
                        $user->extension,
                        $plainCode,
                    ]],
                );

                return self::SUCCESS;
            } catch (UniqueConstraintViolationException $e) {
                if ($requestedExtension !== null || $attempt === 9) {
                    $this->error('Extension or employee identity conflict: '.$e->getMessage());

                    return self::FAILURE;
                }
            } catch (QueryException $e) {
                if ((string) ($e->errorInfo[0] ?? '') !== '23000' || $requestedExtension !== null || $attempt === 9) {
                    $this->error('Database error creating employee: '.$e->getMessage());

                    return self::FAILURE;
                }
            }
        }

        return self::FAILURE;
    }

    private function resolveTeamId(int $branchId, mixed $teamOption): int|null|false
    {
        if ($teamOption !== null && trim((string) $teamOption) !== '') {
            $team = Team::query()->whereKey((int) $teamOption)->first();
            if ($team === null || $team->branch_id !== $branchId) {
                $this->error("Team #{$teamOption} does not belong to Branch #{$branchId}.");

                return false;
            }

            return $team->id;
        }

        return Team::query()->where('branch_id', $branchId)->orderBy('id')->value('id');
    }

    private function nextAvailableExtension(int $branchId): string
    {
        $used = User::query()
            ->whereNotNull('extension')
            ->pluck('extension')
            ->flip();

        $start = max(100, $branchId * 100);
        for ($candidate = $start; $candidate <= 9999; $candidate++) {
            $ext = (string) $candidate;
            if (! $used->has($ext)) {
                return $ext;
            }
        }

        throw new \RuntimeException('No free numeric extension remaining.');
    }
}
